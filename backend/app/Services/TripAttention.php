<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\Role;
use App\Enums\TripOrderStatus;
use App\Models\Document;
use App\Models\TripOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * „Nächster Schritt“ je Fahrtauftrag: Wer die Disposition übernimmt, sieht lückenlos, was offen ist, ohne einen Auftrag zu öffnen.
 * Eine Regel für Liste, Filter und Startseite. Sie steht als SQL-Ausdruck hier, damit auch bei Tausenden Fahrten die Datenbank zählt
 * und blättert.
 *
 * Reihenfolge, das Dringendste gewinnt:
 *  - `abrechnen`: regelmäßige Fahrt ist vorbei und steht noch auf keiner Rechnung (Rückerfassung ist dafür nicht nötig)
 *  - `einteilen`: Datum, Bus oder Fahrer 1 fehlt (Fahrer 2 ist freiwillig)
 *  - `erfassen`: Fahrt einer Reise ist vorbei, aber noch nicht rückerfasst
 *  - `umplanen`: Bus oder Fahrer doppelt verplant, oder Fahrer abwesend
 *  - `ausgeben`: eingeteilt, der Fahrer hat den Auftrag noch nicht
 *  - `abwarten`: Der Auftrag ist beim Fahrer, die Fahrt steht bevor oder läuft
 *  - `berechnen`: rückerfasst, aber die Rechnung fehlt oder ist noch Entwurf
 *  - `zahlung`: Rechnung festgeschrieben, aber noch nicht vollständig bezahlt
 * Kein Schritt heißt: Rechnung bezahlt oder Fahrt abgesagt. Vorher verschwindet eine Fahrt nie aus der Übersicht (Vorgabe des
 * Nutzers, 2026-12-26). „Versendet“ hält das Programm nicht fest: Eine nicht verschickte Rechnung bleibt als unbezahlt sichtbar.
 */
class TripAttention
{
    public const STEPS = ['umplanen', 'einteilen', 'ausgeben', 'erfassen', 'abrechnen', 'berechnen', 'abwarten', 'zahlung'];

    /** Hier wartet man auf den Fahrttag oder den Kunden; die Fahrt wird weiter verfolgt, ist aber nicht „zu tun“ */
    private const WAITING = ['abwarten', 'zahlung'];

    /** Schritte der Disposition; die Buchhaltung darf sie nicht ausführen */
    private const PLANNING = ['umplanen', 'einteilen', 'ausgeben'];

    /** Fahrten, die so bald beginnen, sind dringend */
    public const SOON_DAYS = 7;

    /** @var list<string>|null */
    private ?array $clashes = null;

    /** @var array{drafts: list<string>, unpaid: list<string>}|null */
    private ?array $invoices = null;

    public function __construct(private readonly TripAvailability $availability, private readonly TripOrderService $orders, private readonly PaymentService $payments) {}

    /** Schritte, bei denen diese Rolle jetzt etwas tun muss (Ansicht „Zu tun“). @return list<string> */
    public static function todoFor(Role $role): array
    {
        return array_values(array_diff(self::stepsFor($role), self::WAITING));
    }

    /** @return list<string> */
    public static function stepsFor(Role $role): array
    {
        return $role === Role::Buchhaltung ? array_values(array_diff(self::STEPS, self::PLANNING)) : self::STEPS;
    }

    /** Hängt den Schritt als Spalte `step` an die Abfrage der Liste. */
    public function select(Builder $query): void
    {
        [$sql, $bindings] = $this->expression();
        $query->selectRaw("$sql as step", $bindings);
    }

    /** @param list<string> $steps */
    public function filter(Builder $query, array $steps): void
    {
        [$sql, $bindings] = $this->expression();
        $this->candidates($query)->whereRaw("$sql in (".implode(',', array_fill(0, count($steps), '?')).')', [...$bindings, ...$steps]);
    }

    /**
     * Regelmäßige Fahrten mit gleicher Bezeichnung, die auf dieselbe Rechnung warten, werden eine Zeile (die früheste Fahrt vertritt sie). Sonst verdecken die
     * täglichen Werks- und Schulfahrten eines Monats die einzelnen Fahrten. Noch ohne Rechnung: eine Zeile je Bezeichnung, Kunde und Monat.
     */
    public function group(Builder $query): void
    {
        $regular = 'trip_orders.unit_price is not null and trip_orders.journey_section_id is null';
        $groups = $query->clone()->toBase();
        $groups->columns = null;
        $groups->bindings['select'] = [];
        $groups->selectRaw("(case when $regular and trip_orders.billing_document_id is not null then trip_orders.billing_document_id
                when $regular and coalesce(trip_orders.date_to, trip_orders.date_from) < ? then concat(coalesce(trip_orders.customer_id, ''), date_format(trip_orders.date_from, '%Y-%m'))
                else trip_orders.id end) as group_key,
            substring_index(min(concat(coalesce(trip_orders.date_from, ''), '|', trip_orders.id)), '|', -1) as first_id,
            count(*) as group_count, max(coalesce(trip_orders.date_to, trip_orders.date_from)) as group_to", [$this->today()->toDateString()])
            ->groupBy('group_key', 'trip_orders.title');
        $query->joinSub($groups, 'g', 'g.first_id', '=', 'trip_orders.id')->addSelect(['g.group_count', 'g.group_to']);
    }

    /**
     * Was in der Spalte „Nächster Schritt“ steht. `text` sagt, warum; `soon` heißt: bald oder schon vorbei.
     *
     * `label` ist die Taste; null: gerade nichts zu tun.
     *
     * @return array{step: string, label: ?string, text: string, soon: bool, document_id?: ?string}|null
     */
    public function describe(TripOrder $order, ?string $step, Role $role): ?array
    {
        if ($step === null) {
            return null;
        }
        // Die Buchhaltung plant nicht und sieht keine Gründe: Sie können Abwesenheiten nennen (Personendaten)
        if (! in_array($step, self::stepsFor($role), true)) {
            return ['step' => $step, 'label' => null, 'text' => 'Noch in der Disposition', 'soon' => false];
        }
        if ($step === 'berechnen' || $step === 'zahlung') {
            return $this->describeInvoice($order, $step, $role);
        }
        [$label, $text] = match ($step) {
            'einteilen' => ['Einteilen', (($order->date_to ?? $order->date_from)?->toDateString() < $this->today()->toDateString() && $order->date_from ? 'Fahrt ist vorbei: ' : '').$this->missing($order)],
            'erfassen' => ['Rückerfassen', 'Die Fahrt ist vorbei'],
            'abrechnen' => ['Abrechnen', 'Die Fahrt ist vorbei'],
            'umplanen' => ['Umplanen', collect($this->orders->warnings($order))->first(fn (array $w) => in_array($w['state'] ?? null, ['busy', 'absent', 'away'], true))['text'] ?? 'Doppelt verplant oder abwesend'],
            'abwarten' => [null, ($order->date_from->toDateString() <= $this->today()->toDateString() ? 'Unterwegs' : 'Beim Fahrer').', nach der Fahrt '.($this->isRegular($order) ? 'abrechnen' : 'rückerfassen')],
            'ausgeben' => $order->hasTimes() ? ['Ausgeben', $this->hints($order)] : ['Uhrzeiten eintragen', 'Abfahrt und Rückkehr fehlen'],
        };

        return [
            'step' => $step, 'label' => $label, 'text' => $text,
            'soon' => $step !== 'abwarten' && $order->date_from !== null && $order->date_from->toDateString() <= $this->today()->addDays(self::SOON_DAYS)->toDateString(),
        ];
    }

    /** @return array{step: string, label: ?string, text: string, soon: bool, document_id: ?string} */
    private function describeInvoice(TripOrder $order, string $step, Role $role): array
    {
        $open = [...$this->invoices()['drafts'], ...$this->invoices()['unpaid']];
        $invoice = $order->billing_document_id !== null
            ? Document::find($order->billing_document_id)
            : Document::where('type', DocumentType::Rechnung)->whereNull('cancelled_by_id')->where('journey_id', $order->section?->journey_id)
                ->whereNotNull('journey_id')->whereIn('id', $open)->orderByRaw("status = 'entwurf' desc")->orderBy('created_at')->first();
        // Festschreiben und Zahlungen buchen dürfen nur Administrator und Buchhaltung
        $books = $role !== Role::Disponent;
        $out = ['step' => $step, 'soon' => true, 'document_id' => $invoice?->id ?? $order->document_id];

        if ($invoice === null) {
            return $out + ['label' => 'Rechnung erstellen', 'text' => 'Noch keine Rechnung'];
        }
        if ($step === 'berechnen') {
            return $out + ['label' => $books ? 'Rechnung festschreiben' : 'Rechnung öffnen', 'text' => 'Rechnung ist noch Entwurf'];
        }

        $pay = $this->payments->summary($invoice);
        $due = $invoice->due_date?->format('d.m.Y');
        [$label, $text] = match (true) {
            $pay['state'] === 'guthaben' => ['Rückzahlung erfassen', "$invoice->number: Guthaben zurückzahlen"],
            $pay['state'] === 'bezahlt' => ['Zahlung prüfen', "$invoice->number: zu viel bezahlt"],
            $pay['overdue'] => ['Zahlung erfassen', "$invoice->number überfällig seit $due"],
            default => ['Zahlung erfassen', "$invoice->number noch nicht bezahlt".($due ? ", fällig am $due" : '')],
        };

        return array_merge($out, ['label' => $books ? $label : null, 'text' => $text, 'soon' => $pay['overdue']]);
    }

    /** Regelmäßige Fahrt ohne Reise: Sie kommt ohne Rückerfassung auf die Monatsrechnung */
    private function isRegular(TripOrder $order): bool
    {
        return $order->unit_price !== null && $order->journey_section_id === null;
    }

    private function missing(TripOrder $order): string
    {
        $own = blank($order->external_company);
        $parts = array_keys(array_filter([
            'Datum' => $order->date_from === null,
            'Bus' => $own && $order->vehicle_id === null,
            'Fahrer' => $own && $order->driver_id === null,
        ]));

        return match (count($parts)) {
            0 => 'Noch nicht fertig eingeteilt',
            1 => "{$parts[0]} fehlt",
            2 => "{$parts[0]} und {$parts[1]} fehlen",
            default => 'Datum, Bus und Fahrer fehlen',
        };
    }

    private function hints(TripOrder $order): string
    {
        $n = count($this->orders->warnings($order));

        return $n === 0 ? 'Bus und Fahrer stehen fest' : ($n === 1 ? 'Vorher einen Hinweis prüfen' : "Vorher $n Hinweise prüfen");
    }

    /** Grobe Vorauswahl über Spalten mit Index: Der große Bestand bezahlter Fahrten bleibt außen vor. */
    private function candidates(Builder $query): Builder
    {
        return $query->whereNull('trip_orders.cancelled_at')
            ->where(fn ($w) => $w->where(fn ($a) => $a->where('trip_orders.status', '!=', TripOrderStatus::Erledigt->value)->where('trip_orders.billing_status', '!=', 'abgerechnet'))
                ->orWhereNull('trip_orders.billing_document_id')
                ->orWhereIn('trip_orders.billing_document_id', [...$this->invoices()['drafts'], ...$this->invoices()['unpaid']]));
    }

    /** @return array{string, list<string>} SQL und Werte */
    private function expression(): array
    {
        $today = $this->today()->toDateString();
        $past = 'coalesce(trip_orders.date_to, trip_orders.date_from) < ?';
        $clashes = $this->clashes();
        $isClash = $this->in('trip_orders.id', $clashes);
        [$billed, $billedBindings] = $this->invoiceExpression();

        return ["(case
            when trip_orders.cancelled_at is not null then null
            when trip_orders.status = 'erledigt' or trip_orders.billing_status = 'abgerechnet'
                or (trip_orders.unit_price is not null and trip_orders.journey_section_id is null and (trip_orders.billing_document_id is not null or $past)) then $billed
            when trip_orders.date_from is null or trip_orders.status = 'entwurf'
                or (coalesce(trip_orders.external_company, '') = '' and (trip_orders.vehicle_id is null or trip_orders.driver_id is null)) then 'einteilen'
            when $past then 'erfassen'
            when $isClash then 'umplanen'
            when trip_orders.status = 'disponiert' then 'ausgeben'
            else 'abwarten'
            end)", [$today, ...$billedBindings, $today, ...$clashes]];
    }

    /**
     * Nach der Fahrt: Rechnung erstellen, festschreiben, Zahlung. Die Fahrt nennt ihre Rechnung selbst (billing_document_id), sonst
     * zählen die Rechnungen ihrer Reise.
     *
     * @return array{string, list<string>}
     */
    private function invoiceExpression(): array
    {
        ['drafts' => $drafts, 'unpaid' => $unpaid] = $this->invoices();
        $journey = fn (string $condition) => "exists (select 1 from documents d join journey_sections s on s.journey_id = d.journey_id
            where s.id = trip_orders.journey_section_id and d.type = 'rechnung' and d.cancelled_by_id is null and $condition)";

        return ["(case
            when trip_orders.billing_document_id is not null then (case
                when {$this->in('trip_orders.billing_document_id', $drafts)} then 'berechnen'
                when {$this->in('trip_orders.billing_document_id', $unpaid)} then 'zahlung' end)
            when trip_orders.unit_price is not null and trip_orders.journey_section_id is null then 'abrechnen'
            when {$journey("d.status = 'entwurf'")} then 'berechnen'
            when {$journey($this->in('d.id', $unpaid))} then 'zahlung'
            when {$journey("d.status <> 'entwurf'")} then null
            else 'berechnen' end)", [...$drafts, ...$unpaid, ...$unpaid]];
    }

    /**
     * Alle Rechnungen, die noch Entwurf oder nicht ausgeglichen sind (bezahlt wie in Journey::completionRule).
     *
     * @return array{drafts: list<string>, unpaid: list<string>}
     */
    private function invoices(): array
    {
        if ($this->invoices !== null) {
            return $this->invoices;
        }
        $paid = DB::table('document_payments')->whereNull('cancelled_at')->groupBy('document_id')
            ->selectRaw("document_id, sum(case when kind = 'eingang' then amount else -amount end) as paid");
        $rows = DB::table('documents as d')->leftJoinSub($paid, 'p', 'p.document_id', '=', 'd.id')
            ->where('d.type', DocumentType::Rechnung->value)->whereNull('d.cancelled_by_id')
            ->where(fn ($w) => $w->where('d.status', DocumentStatus::Entwurf->value)->orWhereRaw('round(d.payable_total - coalesce(p.paid, 0), 2) <> 0'))
            ->get(['d.id', 'd.status']);
        [$drafts, $unpaid] = $rows->partition(fn ($d) => $d->status === DocumentStatus::Entwurf->value);

        return $this->invoices = ['drafts' => $drafts->pluck('id')->all(), 'unpaid' => $unpaid->pluck('id')->all()];
    }

    /** @param list<string> $values */
    private function in(string $column, array $values): string
    {
        return $values === [] ? '1 = 0' : "$column in (".implode(',', array_fill(0, count($values), '?')).')';
    }

    /**
     * Kommende Fahrten, deren Bus oder Fahrer doppelt verplant oder deren Fahrer abwesend ist. Ob es sich wirklich überschneidet,
     * entscheidet TripAvailability; hier werden nur schnell die Paare gefunden, die dafür in Frage kommen.
     *
     * @return list<string>
     */
    private function clashes(): array
    {
        if ($this->clashes !== null) {
            return $this->clashes;
        }
        $today = $this->today()->toDateString();
        $trips = DB::table('trip_orders')->whereNull('cancelled_at')->whereNotNull('date_from')
            ->whereRaw('coalesce(date_to, date_from) >= ?', [$today])
            ->where(fn ($w) => $w->whereNotNull('vehicle_id')->orWhereNotNull('driver_id'))
            ->orderBy('date_from')->orderBy('id')
            ->get(['id', 'vehicle_id', 'driver_id', 'driver2_id', 'date_from', 'date_to', 'depot_departure_at', 'depot_return_at']);

        $byResource = [];
        foreach ($trips as $t) {
            $t->until = $t->date_to ?? $t->date_from;
            foreach (array_filter(["v$t->vehicle_id" => $t->vehicle_id, "d$t->driver_id" => $t->driver_id, "d$t->driver2_id" => $t->driver2_id]) as $key => $id) {
                $byResource[$key][] = $t;
            }
        }

        $pairs = [];
        foreach ($byResource as $list) {
            foreach ($list as $i => $a) {
                // Nach Beginn sortiert: Sobald eine Fahrt nach dem Ende beginnt, kommt keine Überschneidung mehr
                for ($j = $i + 1; isset($list[$j]) && $list[$j]->date_from <= $a->until; $j++) {
                    $b = $list[$j];
                    $timed = $a->depot_departure_at && $a->depot_return_at && $b->depot_departure_at && $b->depot_return_at;
                    if (! $timed || ($a->depot_departure_at < $b->depot_return_at && $b->depot_departure_at < $a->depot_return_at)) {
                        $pairs[] = [$a->id, $b->id];
                    }
                }
            }
        }

        $found = [];
        $models = collect(array_unique(array_merge(...$pairs ?: [[]])))->chunk(1000)
            ->flatMap(fn ($ids) => TripOrder::whereIn('id', $ids->values())->get())->keyBy('id');
        foreach ($pairs as [$a, $b]) {
            if ($this->availability->isBusy($models[$a], $models[$b])) {
                $found[$a] = $found[$b] = true;
            }
        }

        $absences = $this->availability->absences($this->today(), Carbon::parse($trips->max('until') ?? $today));
        foreach ($absences as $absence) {
            foreach ($byResource["d$absence->driver_id"] ?? [] as $t) {
                if ($absence->start_date->toDateString() <= $t->until && $absence->end_date->toDateString() >= $t->date_from) {
                    $found[$t->id] = true;
                }
            }
        }

        foreach ($this->availability->stayClashes($this->today(), Carbon::parse($trips->max('until') ?? $today)) as $id) {
            $found[$id] = true;
        }

        return $this->clashes = array_map('strval', array_keys($found));
    }

    private function today(): Carbon
    {
        return Carbon::today(TripAvailability::TIMEZONE);
    }
}
