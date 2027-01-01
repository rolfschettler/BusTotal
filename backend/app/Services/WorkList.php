<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\Customer;
use App\Models\TripOrder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Die EINE Arbeitsliste der Startseite: Fahrten (TripAttention) und Belege (ProcessAttention) zusammen, je Aufgabe eine Zeile.
 * Vorgabe des Nutzers (2026-12-26): Punkt für Punkt abarbeiten, und ob etwas ansteht, hängt vom Datum ab.
 *
 *  - Fahrten: im gewählten Zeitraum voraus (RANGES) (auch „Beim Fahrer“, damit jede baldige Fahrt sichtbar ist), alles Vergangene, das noch
 *    offen ist, und Fahrten ohne Datum. Spätere Fahrten werden nur gezählt.
 *  - Reisen und Belege: geplante Reisen ohne Angebot, Entwürfe, Angebote, fehlende Rechnungen, offene Zahlungen.
 * Reihenfolge: zuerst alles zu kommenden Fahrten und Reisen nach Termin, dann Liegengebliebenes, das Älteste zuerst, dann ohne
 * Datum, zuletzt gestellte Rechnungen, die noch nicht fällig sind.
 *
 * Vollständigkeit ist die wichtigste Eigenschaft (Vorgabe des Nutzers): Jeder laufende Vorgang und jede laufende Fahrt steht in der
 * Liste oder in einem der Zähler `later` und `later_processes`. Ausnahme: gefahren, berechnet und ganz bezahlt, dort ist nichts mehr zu tun. Der Test „lueckenlos“ prüft das; neue Fälle dort ergänzen.
 */
class WorkList
{
    /** Wie weit voraus: eine Woche, ein Monat, drei Monate. Liegengebliebenes und Belege stehen immer da. */
    public const RANGES = ['woche', 'monat', 'quartal'];

    private const PER_PAGE = 15;

    public function __construct(private readonly TripAttention $trips, private readonly ProcessList $processes) {}

    /** @return array{data: list<array<string, mixed>>, current_page: int, last_page: int, total: int, later: int, later_replan: int, later_processes: int, until: string} */
    public function page(Role $role, int $page, string $range = 'woche'): array
    {
        $today = Carbon::today('Europe/Berlin');
        $limit = (match ($range) {
            'woche' => $today->copy()->addWeek(),
            'monat' => $today->copy()->addMonthNoOverflow(),
            'quartal' => $today->copy()->addMonthsNoOverflow(3),
        })->toDateString();

        // Was die Rechnung betrifft, kommt vom Vorgang, sonst stünde es doppelt da
        $steps = array_values(array_diff(TripAttention::STEPS, ['berechnen', 'zahlung']));
        $query = TripOrder::query()->select(['trip_orders.id', 'trip_orders.date_from', 'trip_orders.date_to']);
        $this->trips->select($query);
        $this->trips->filter($query, $steps);
        $later = $query->clone()->where('trip_orders.date_from', '>', $limit)->count();
        // Was später umzuplanen ist, darf nicht in einer bloßen Zahl untergehen; die Buchhaltung plant nicht
        $laterReplan = 0;
        if ($later > 0 && $role !== Role::Buchhaltung) {
            $replan = TripOrder::query()->where('trip_orders.date_from', '>', $limit);
            $this->trips->filter($replan, ['umplanen']);
            $laterReplan = $replan->count();
        }
        $query->where(fn ($w) => $w->whereNull('trip_orders.date_from')->orWhere('trip_orders.date_from', '<=', $limit));
        $this->trips->group($query);

        $entries = $query->toBase()->get()->map(function (object $t) use ($today) {
            $from = $t->date_from ? substr($t->date_from, 0, 10) : null;
            $upcoming = $from !== null && substr($t->date_to ?? $t->date_from, 0, 10) >= $today->toDateString();

            return ['sort' => ($upcoming ? '0' : '1').($from ?? '9999').$t->id, 'trip' => $t];
        });
        [$documents, $laterProcesses] = $this->processes($role, $today->toDateString(), $limit);
        $entries = $entries->concat($documents)->sortBy('sort', SORT_STRING)->values();

        $last = max(1, (int) ceil($entries->count() / self::PER_PAGE));
        $page = min($page, $last);
        $rows = $entries->forPage($page, self::PER_PAGE)->values();
        $orders = TripOrder::with(['customer', 'vehicle', 'driver', 'driver2', 'legs'])
            ->findMany($rows->pluck('trip.id')->filter())->keyBy('id');

        $buses = $this->buses($orders);

        return [
            'data' => $rows->map(fn (array $e) => isset($e['trip']) ? $this->trip($orders[$e['trip']->id], $e['trip'], $role) + ['bus' => $buses[$e['trip']->id] ?? null] : $e['row'])->all(),
            'current_page' => $page, 'last_page' => $last, 'total' => $entries->count(), 'later' => $later, 'later_replan' => $laterReplan, 'later_processes' => $laterProcesses, 'until' => $limit,
        ];
    }

    /**
     * „Bus 2“, wenn in der Reise mehrere fahren: Sonst stünde dieselbe Zeile zweimal da.
     *
     * @param  Collection<string, TripOrder>  $orders
     * @return array<string, string> nach ID des Fahrtauftrags
     */
    private function buses(Collection $orders): array
    {
        $all = TripOrder::whereIn('journey_id', $orders->pluck('journey_id')->filter()->unique())->whereNull('cancelled_at')
            ->get(['journey_id', 'vehicle_type', 'bus_no'])->toBase()->groupBy('journey_id');

        return $orders->toBase()->map(function (TripOrder $o) use ($all) {
            $buses = $all->get($o->journey_id ?? '', collect())->unique(fn (TripOrder $b) => $b->vehicle_type?->value.'|'.$b->bus_no);

            return $buses->count() < 2 ? null : "Bus $o->bus_no".($buses->pluck('vehicle_type')->unique()->count() > 1 && $o->vehicle_type ? " ({$o->vehicle_type->label()})" : '');
        })->filter()->all();
    }

    /** @return array<string, mixed> */
    private function trip(TripOrder $order, object $entry, Role $role): array
    {
        $next = $this->trips->describe($order, $entry->step, $role);
        $many = $entry->group_count > 1;
        // Beim Fahrer: Der Text nennt den Tag der Rückerfassung, die Taste führt vorher zum Auftrag und ab dann ins Erfassungsblatt
        $open = $next['step'] === 'abwarten' ? ($next['report_open'] ?? null) : null;
        $waiting = $open === null ? null : ($open ? 'Rückerfassen' : 'Fahrtauftrag öffnen');

        return [
            'kind' => 'trip', 'id' => $order->id, 'title' => $order->title, 'number' => $order->number, 'customer' => $order->customer?->display_name,
            'customer_id' => $order->customer_id,
            'date_from' => $order->date_from?->toDateString(),
            'date_to' => $many ? substr($entry->group_to, 0, 10) : $order->date_to?->toDateString(),
            'count' => (int) $entry->group_count, 'step' => $open ? 'erfassen' : $entry->step, 'text' => $next['text'], 'action' => $next['label'] ?? $waiting,
            'tone' => ! $next['soon'] || $next['label'] === null ? null : ($entry->step === 'umplanen' ? 'danger' : 'warn'),
        ];
    }

    /** @return array{list<array{sort: string, row: array<string, mixed>}>, int} Zeilen und Anzahl der späteren Vorgänge ohne Zeile */
    private function processes(Role $role, string $today, string $limit): array
    {
        // Festschreiben und Zahlungen buchen dürfen nur Administrator und Buchhaltung
        $books = $role !== Role::Disponent;
        $out = [];
        $later = 0;
        foreach ($this->processes->attentionRows() as $p) {
            $docs = collect($p['documents'])->where('cancelled', false);
            $end = $p['date_to'] ?? $p['date_from'];
            $over = $end === null || $end < $today;
            $cancelled = $p['state'] === 'abgesagt';
            $soon = ! $cancelled && ! $over && $p['date_from'] <= $limit;
            $tripsOpen = collect($p['trip_orders'])->contains(fn ($o) => ! $o['cancelled'] && $o['status'] !== 'erledigt');
            $before = count($out);
            // Solange eine Fahrt nicht rückerfasst ist, steht sie selbst in der Liste; die Rechnung ist erst danach dran
            $billable = $over && ! $tripsOpen;
            $final = fn (string $type) => $docs->where('type', $type)->where('status', 'festgeschrieben')->last();
            $customer = $p['customer'];
            $add = function (?array $doc, string $text, ?string $action, string $due, ?string $tone = null, bool $payment = false, string $rank = '1') use (&$out, $p, $customer, $soon) {
                if ($doc === null) {
                    return;
                }
                // Findet die Reise bald statt, zählt ihr Termin, sonst die Fälligkeit der Aufgabe
                $out[] = ['sort' => ($soon ? '0'.$p['date_from'] : $rank.$due).$doc['id'], 'row' => [
                    'kind' => $doc['type'] === 'reise' ? 'journey' : 'document', 'id' => $doc['id'], 'title' => $p['title'] ?? $doc['subject'] ?? 'Ohne Bezeichnung', 'number' => $doc['number'],
                    'customer' => $customer instanceof Customer ? $customer->display_name : null, 'date_from' => $p['date_from'], 'date_to' => $p['date_to'],
                    'count' => 1, 'step' => $doc['step'] ?? ($payment ? 'zahlung' : 'beleg'), 'text' => $text, 'action' => $action, 'tone' => $tone,
                ]];
            };

            foreach (ProcessAttention::refunds($p['documents'], $cancelled) as $d) {
                $add($d, ProcessAttention::refundText($d), $books ? 'Rückzahlung erfassen' : ProcessAttention::label($d['type']).' öffnen', $today, 'warn', true);
            }

            // Abgesagt: Nur das Geld des Kunden ist noch zu klären
            if ($cancelled) {
                continue;
            }

            // Die Reise selbst, solange es keinen Beleg gibt, an dem etwas zu tun ist
            $journey = $p['kind'] === 'journey' ? ['id' => $p['id'], 'type' => 'reise', 'number' => null, 'subject' => null] : null;
            if ($docs->isEmpty()) {
                // Auch weit im Voraus: Der Kunde wartet auf das Angebot. Eine Belegkette nur aus Storniertem ist abgeschlossen.
                $plans = $role !== Role::Buchhaltung;
                $p['places'] === []
                    ? $add($journey === null ? null : $journey + ($plans ? ['step' => 'fahrt'] : []), 'Reise angelegt, noch keine Fahrt eingetragen', $plans ? 'Fahrt hinzufügen' : 'Reise öffnen', $today, 'warn')
                    : $add($journey, 'Reise geplant, noch kein Angebot', $plans ? 'Angebot erstellen' : 'Reise öffnen', $today, 'warn');

                continue;
            }
            foreach ($docs->where('status', 'entwurf')->where('type', '!=', 'gutschrift') as $d) {
                if ($d['type'] !== 'rechnung' || $billable) {
                    $add($d, ProcessAttention::label($d['type']).' ist noch Entwurf', ProcessAttention::label($d['type']).' öffnen', $d['type'] === 'rechnung' ? ($end ?? $today) : $today);
                }
            }
            $todo = $p['attention']['todo'];
            if (in_array('Kunde hat zugesagt: Auftragsbestätigung erstellen', $todo, true)) {
                $add($final('angebot'), 'Kunde hat zugesagt', 'Auftrag bestätigen', $today);
            }
            if ($billable && in_array('Rechnung erstellen', $todo, true)) {
                $add($final('auftragsbestaetigung'), 'Noch keine Rechnung', 'Rechnung erstellen', $end ?? $today);
            }
            foreach ($docs->filter(fn ($d) => ($d['payment']['state'] ?? null) === 'guthaben') as $d) {
                $add($d, ProcessAttention::creditText($d['payment']['credit']), $books ? 'Rückzahlung erfassen' : ProcessAttention::label($d['type']).' öffnen', $today, null, true);
            }
            foreach ($docs->filter(fn ($d) => ProcessAttention::unsent($d)) as $d) {
                $add($d, ProcessAttention::label($d['type']).' noch nicht verschickt', ProcessAttention::label($d['type']).' öffnen', $today, 'warn');
            }
            foreach ($p['attention']['follow_up'] as $f) {
                $d = $docs->firstWhere('id', $f['document_id']);
                $f['kind'] === 'angebot'
                    ? $add($d, $f['text'], 'Nachfassen', $today)
                    : $add($d, $f['text'], $books ? 'Zahlung erfassen' : ProcessAttention::label($d['type']).' öffnen', $d['due_date'], $f['kind'] === 'zahlung' ? 'danger' : 'warn', true);
            }
            $followed = array_column($p['attention']['follow_up'], 'document_id');
            foreach ($docs->where('type', 'rechnung')->filter(fn ($d) => in_array($d['payment']['state'] ?? null, ['offen', 'teilweise'], true)) as $d) {
                if (! in_array($d['id'], $followed, true) && ! ProcessAttention::unsent($d)) {
                    $due = $d['due_date'];
                    $add($d, 'Rechnung offen'.($due ? ', fällig am '.Carbon::parse($due)->format('d.m.Y') : ''), $books ? 'Zahlung erfassen' : null, $due ?? '9999', null, true, '2');
                }
            }

            // Kein Vorgang darf fehlen: Hat er bis hier keine Zeile und keine offene Fahrt, die selbst in der Liste steht, wartet er
            if (count($out) === $before && ! $tripsOpen) {
                $invoices = $docs->where('type', 'rechnung');
                if (! $over && $invoices->isNotEmpty() && $invoices->every(fn ($d) => ($d['payment']['state'] ?? null) === 'bezahlt')) {
                    // Gefahren, berechnet und bezahlt: Nach dem letzten Reisetag ist der Vorgang von selbst abgeschlossen (Journey::billedRule)
                    continue;
                }
                if (! $over && ! $soon) {
                    $later++;
                } elseif ($final('angebot') && ! $final('auftragsbestaetigung')) {
                    $again = $final('angebot')['contact']['follow_up_on'] ?? null;
                    $add($final('angebot'), 'Angebot gestellt, Antwort steht aus'.($again ? ', nachfassen am '.Carbon::parse($again)->format('d.m.Y') : ''), $again ? 'Angebot öffnen' : 'Nachfassen', $today);
                } else {
                    $add($docs->last(), $over ? 'Vorgang ist noch offen' : 'Reise steht bevor', ProcessAttention::label($docs->last()['type']).' öffnen', $end ?? '9999');
                }
            }
        }

        return [$out, $later];
    }
}
