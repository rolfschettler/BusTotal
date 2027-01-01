<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\Role;
use App\Enums\TripOrderStatus;
use App\Models\Document;
use App\Models\TripOrder;
use App\Models\VehicleBlock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * „Nächster Schritt“ je Fahrtauftrag: Wer die Disposition übernimmt, sieht lückenlos, was offen ist, ohne einen Auftrag zu öffnen.
 * Eine Regel für Liste, Filter und Startseite. Sie steht als SQL-Ausdruck hier, damit auch bei Tausenden Fahrten die Datenbank zählt
 * und blättert.
 *
 * Reihenfolge, das Dringendste gewinnt:
 *  - `abrechnen`: regelmäßige Fahrt ist vorbei und steht noch auf keiner Rechnung (Rückerfassung ist dafür nicht nötig)
 *  - `einteilen`: Datum, Ziel, eine Uhrzeit, Bus oder Fahrer 1 fehlt (Fahrer 2 ist freiwillig)
 *  - `erfassen`: Fahrt einer Reise ist vorbei, aber noch nicht rückerfasst. Ist ihre Rechnung schon ganz bezahlt (ohne
 *    Rückerfassung festgeschrieben), ist die Rückerfassung freiwillig (Entscheidung des Nutzers, 2026-12-29)
 *  - `umplanen`: Bus oder Fahrer doppelt verplant, Fahrer abwesend oder Bus gesperrt
 *  - `ausgeben`: alles geplant, der Fahrer hat den Auftrag noch nicht
 *  - `informieren`: nach dem Ausgeben geändert, der Fahrer hat noch den alten Stand. Erledigt ist das mit dem neuen Ausdruck (TripOrderPdf-Abruf) oder der E-Mail an ihn
 *  - `abwarten`: Der Auftrag ist beim Fahrer, die Fahrt steht bevor oder läuft
 *  - `berechnen`: rückerfasst, aber die Rechnung fehlt, ist noch Entwurf oder noch nicht verschickt
 *  - `zahlung`: Rechnung festgeschrieben, aber noch nicht vollständig bezahlt
 * Kein Schritt heißt: Rechnung bezahlt, Fahrt abgesagt oder ein Ausflug, der mit der Hin- und Rückfahrt erfasst wird. Vorher verschwindet eine Fahrt nie aus der Übersicht (Vorgabe des
 * Nutzers, 2026-12-26). Ob eine Rechnung verschickt ist, sagt ihr Häkchen (`sent_at`).
 */
class TripAttention
{
    public const STEPS = ['umplanen', 'einteilen', 'ausgeben', 'informieren', 'erfassen', 'abrechnen', 'berechnen', 'abwarten', 'zahlung'];

    /** Hier wartet man auf den Fahrttag oder den Kunden; die Fahrt wird weiter verfolgt, ist aber nicht „zu tun“ */
    private const WAITING = ['abwarten', 'zahlung'];

    /** Schritte der Disposition; die Buchhaltung darf sie nicht ausführen */
    private const PLANNING = ['umplanen', 'einteilen', 'ausgeben', 'informieren'];

    /** Der Fahrer hat noch den alten Stand */
    public const CHANGED = 'Nach dem Ausgeben geändert: Fahrer neu informieren';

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

    /** Der nächste Schritt eines einzelnen Auftrags, nach derselben Regel wie in der Liste. */
    public function next(TripOrder $order, Role $role): ?array
    {
        $query = TripOrder::query()->select('trip_orders.id')->whereKey($order->id);
        $this->select($query);

        return $this->describe($order, $query->first()?->step, $role);
    }

    /** @param list<string> $steps */
    public function filter(Builder $query, array $steps): void
    {
        [$sql, $bindings] = $this->expression();
        $this->candidates($query)->whereRaw("$sql in (".implode(',', array_fill(0, count($steps), '?')).')', [...$bindings, ...$steps]);
    }

    /** Lässt Fahrten weg, deren Rechnung ganz bezahlt ist: Dort ist die Rückerfassung freiwillig. */
    public function withoutPaid(Builder $query): void
    {
        $query->where(fn ($w) => $w->whereNull('trip_orders.billing_document_id')
            ->orWhereIn('trip_orders.billing_document_id', [...$this->invoices()['drafts'], ...$this->invoices()['unpaid']]));
    }

    /**
     * Regelmäßige Fahrten mit gleicher Bezeichnung, die auf dieselbe Rechnung warten, werden eine Zeile (die früheste Fahrt vertritt sie). Sonst verdecken die
     * täglichen Werks- und Schulfahrten eines Monats die einzelnen Fahrten. Noch ohne Rechnung: eine Zeile je Bezeichnung, Kunde und Monat.
     */
    public function group(Builder $query): void
    {
        $regular = 'trip_orders.unit_price is not null';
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
        // Für die Buchhaltung ist der Auftrag beim Fahrer; informieren muss ihn die Disposition
        if ($step === 'informieren' && ! in_array($step, self::stepsFor($role), true)) {
            $step = 'abwarten';
        }
        // Die Buchhaltung plant nicht und sieht keine Gründe: Sie können Abwesenheiten nennen (Personendaten)
        if (! in_array($step, self::stepsFor($role), true)) {
            return ['step' => $step, 'label' => null, 'text' => 'Noch in der Disposition', 'soon' => false];
        }
        if ($step === 'berechnen' || $step === 'zahlung') {
            return $this->describeInvoice($order, $step, $role);
        }
        [$label, $text] = match ($step) {
            'einteilen' => $this->planning($order),
            'erfassen' => ['Rückerfassen', 'Die Fahrt ist vorbei'],
            'abrechnen' => ['Abrechnen', 'Die Fahrt ist vorbei'],
            'umplanen' => ['Umplanen', collect($this->orders->warnings($order))->first(fn (array $w) => in_array($w['state'] ?? null, ['busy', 'absent', 'blocked'], true))['text'] ?? 'Doppelt verplant, abwesend oder gesperrt'],
            'abwarten' => [null, $this->waiting($order)],
            'ausgeben' => ['An Fahrer ausgeben', $this->hints($order)],
            'informieren' => ['Fahrtauftrag öffnen', self::CHANGED],
        };

        return (in_array($step, ['abwarten', 'informieren'], true) && ! $order->isRegular() && ! $order->instruction_only ? [
            // Ab wann die Rückerfassung geht: Jede Seite nennt den Tag, statt die Taste wegzulassen (Regel in TripReportService)
            'report_from' => $order->date_from->toDateString(), 'report_open' => $this->hasBegun($order),
        ] : []) + [
            'step' => $step, 'label' => $label, 'text' => $text,
            'soon' => $step === 'informieren' || ($step !== 'abwarten' && $order->date_from !== null && $order->date_from->toDateString() <= $this->today()->addDays(self::SOON_DAYS)->toDateString()),
        ];
    }

    private function hasBegun(TripOrder $order): bool
    {
        return $order->date_from->toDateString() <= $this->today()->toDateString();
    }

    /** Der Auftrag ist beim Fahrer: was danach kommt und ab wann es geht */
    private function waiting(TripOrder $order): string
    {
        $begun = $this->hasBegun($order);
        if ($order->instruction_only) {
            return $begun ? 'Unterwegs' : 'Beim Fahrer';
        }
        if ($order->isRegular()) {
            return ($begun ? 'Unterwegs' : 'Beim Fahrer').', abrechnen ab '.($order->date_to ?? $order->date_from)->copy()->addDay()->format('d.m.Y');
        }

        return $begun ? 'Unterwegs, Rückerfassung schon möglich' : 'Beim Fahrer, Rückerfassung ab '.$order->date_from->format('d.m.Y');
    }

    /** @return array{step: string, label: ?string, text: string, soon: bool, document_id: ?string} */
    private function describeInvoice(TripOrder $order, string $step, Role $role): array
    {
        $open = [...$this->invoices()['drafts'], ...$this->invoices()['unpaid']];
        $invoice = $order->billing_document_id !== null
            ? Document::find($order->billing_document_id)
            : Document::where('type', DocumentType::Rechnung)->whereNull('cancelled_by_id')->where('journey_id', $order->journey_id)
                ->whereNotNull('journey_id')->whereIn('id', $open)->orderByRaw("status = 'entwurf' desc, sent_at is null desc")->orderBy('created_at')->first();
        // Festschreiben und Zahlungen buchen dürfen nur Administrator und Buchhaltung
        $books = $role !== Role::Disponent;
        $out = ['step' => $step, 'soon' => true, 'document_id' => $invoice?->id ?? $order->document_id];

        // Eine Rechnung für alle Busse: Erst wenn jeder rückerfasst ist, ist sie dran
        if (($invoice === null || $invoice->isDraft()) && $order->status === TripOrderStatus::Erledigt && ($open = $this->unreported($order))->isNotEmpty()) {
            return array_merge($out, $this->describeUnreported($order, $open));
        }
        if ($invoice === null) {
            $link = $this->invoiceLink($order);
            $for = match (true) {
                $link['invoice_buses'] < 2 => '',
                $link['invoice_buses'] === 2 => 'für beide Busse ',
                default => "für alle {$link['invoice_buses']} Busse ",
            };

            return $out + ['label' => "Rechnung {$for}erstellen", 'text' => 'Noch keine Rechnung', 'create_from' => $link['invoice_from']];
        }
        if ($step === 'berechnen' && ! $invoice->isDraft()) {
            return $out + ['label' => 'Rechnung öffnen', 'text' => "$invoice->number ist noch nicht verschickt"];
        }
        if ($step === 'berechnen') {
            // Die Taste öffnet nur: „Festschreiben“ stünde für etwas Endgültiges, das erst in der Rechnung geschieht
            return $out + ['label' => 'Rechnung öffnen', 'text' => 'Rechnung ist noch Entwurf'.($books ? ': prüfen und festschreiben' : '')];
        }

        $pay = $this->payments->summary($invoice);
        $due = $invoice->due_date?->format('d.m.Y');
        [$label, $text] = match (true) {
            $pay['state'] === 'guthaben' => ['Rückzahlung erfassen', "$invoice->number: ".ProcessAttention::creditText($pay['credit'])],
            $pay['state'] === 'bezahlt' => ['Zahlung prüfen', "$invoice->number: zu viel bezahlt"],
            $pay['overdue'] => ['Zahlung erfassen', "$invoice->number überfällig seit $due"],
            default => ['Zahlung erfassen', "$invoice->number noch nicht bezahlt".($due ? ", fällig am $due" : '')],
        };

        return array_merge($out, ['label' => $books ? $label : null, 'text' => $text, 'soon' => $pay['overdue']]);
    }

    /** Die anderen Fahrtaufträge derselben Reise, die noch nicht rückerfasst sind. @return Collection<int, TripOrder> */
    private function unreported(TripOrder $order): Collection
    {
        if ($order->journey_id === null) {
            return collect();
        }
        $query = TripOrder::query()->select('trip_orders.*')->where('trip_orders.journey_id', $order->journey_id)->whereKeyNot($order->id)
            ->where('trip_orders.instruction_only', false)
            ->whereNull('trip_orders.cancelled_at')->where('trip_orders.status', '!=', TripOrderStatus::Erledigt->value);
        $this->select($query);

        return $query->orderBy('bus_no')->orderBy('date_from')->get()->toBase();
    }

    /**
     * Dieser Bus ist fertig, ein anderer noch nicht: sagen, welcher, und dorthin führen.
     *
     * @param  Collection<int, TripOrder>  $open
     * @return array<string, mixed>
     */
    private function describeUnreported(TripOrder $order, Collection $open): array
    {
        $name = fn (TripOrder $o) => match (true) {
            $o->vehicle_type !== $order->vehicle_type => "Bus $o->bus_no ({$o->vehicle_type?->label()})",
            $o->bus_no === $order->bus_no => "„{$o->title}“",
            default => "Bus $o->bus_no",
        };
        $first = $open->first();
        $report = $first->step === 'erfassen';

        return [
            // Derselbe Bus, andere Fahrt: Welche, steht im Satz. Der Titel in der Taste wäre zu lang.
            'label' => ($first->bus_no === $order->bus_no && $first->vehicle_type === $order->vehicle_type ? 'Nächste Fahrt' : $name($first)).($report ? ' rückerfassen' : ' öffnen'),
            'text' => $open->map($name)->join(', ', ' und ').($open->count() === 1 ? ' ist' : ' sind').' noch nicht rückerfasst. Danach kommt eine gemeinsame Rechnung',
            'soon' => false, 'trip' => ['id' => $first->id, 'report' => $report],
        ];
    }

    /**
     * Der direkte Weg vom Fahrtauftrag zur Rechnung: `invoice` ist die Rechnung der Fahrt (auch als Entwurf), `invoice_from` der Auftrag,
     * aus dem sie jetzt entstehen kann. Vor dem letzten Fahrttag bleibt es beim Weg über die Auftragsbestätigung.
     *
     * Eine Rechnung gilt für alle Busse der Reise: `invoice_buses` sagt, für wie viele. Bei mehreren gibt es sie hier erst, wenn alle
     * rückerfasst sind; wer darauf verzichtet, erstellt sie aus der Auftragsbestätigung.
     *
     * @return array{invoice: ?array{id: string, number: ?string}, invoice_from: ?string, invoice_buses: int}
     */
    public function invoiceLink(TripOrder $order): array
    {
        $documents = app(DocumentService::class);
        $source = $order->document;
        $invoice = $order->billingDocument ?? ($source ? $documents->activeFollowUp($source, DocumentType::Rechnung) : null);
        $end = $order->date_to ?? $order->date_from;
        $driven = $order->status === TripOrderStatus::Erledigt || ($end !== null && $end->toDateString() <= $this->today()->toDateString());
        // Dieselben Bedingungen wie DocumentService::convert(), damit die Taste nie in eine Ablehnung führt
        $possible = $invoice === null && $driven && ! $order->isCancelled() && $source !== null && ! $source->isDraft()
            && $source->cancelled_by_id === null && $source->replaced_by_id === null
            && ! Document::where('journey_id', $source->journey_id)->where('type', $source->type)->where('status', DocumentStatus::Entwurf)->exists();

        $buses = $order->journey_id === null ? 1 : TripOrder::where('journey_id', $order->journey_id)->whereNull('cancelled_at')->distinct()->count(DB::raw('concat(coalesce(vehicle_type, \'\'), bus_no)'));
        $single = $order->journey_id === null || TripOrder::where('journey_id', $order->journey_id)->whereNull('cancelled_at')->where('instruction_only', false)->count() < 2;
        $possible = $possible && ! $order->instruction_only && ($single || ($order->status === TripOrderStatus::Erledigt && $this->unreported($order)->isEmpty()));

        return ['invoice' => $invoice?->only(['id', 'number']), 'invoice_from' => $possible ? $source->id : null,
            'invoice_buses' => $buses];
    }

    /** @return array{string, string} Taste und Grund */
    private function planning(TripOrder $order): array
    {
        $m = $order->missing();
        // Erst die Eckdaten, dann die Einteilung: Ein offener Bus oder Fahrer ist kein Fehler, sondern die Arbeit der Dispo
        $facts = $order->missingFacts();
        $crew = array_keys(array_filter(['Bus' => $m['vehicle'], 'Fahrer' => $m['driver']]));
        $text = match (true) {
            $facts !== [] => 'Noch einzutragen: '.implode(', ', $facts),
            $crew !== [] => 'Noch zu disponieren: '.implode(', ', $crew),
            default => 'Noch nicht fertig geplant',
        };
        $over = $order->date_from !== null && ($order->date_to ?? $order->date_from)->toDateString() < $this->today()->toDateString();

        return [$facts !== [] ? Arr::join(array_keys($facts), ', ', ' und ').' eintragen' : 'Disponieren', ($over ? 'Die Fahrt ist schon vorbei. ' : '').$text];
    }

    private function hints(TripOrder $order): string
    {
        $warnings = $this->orders->warnings($order);
        if (in_array('trip_times', array_column($warnings, 'code'), true)) {
            return 'Vorher die Uhrzeiten berichtigen: Sie passen nicht zu den anderen Fahrten der Reise';
        }
        $n = count($warnings);

        return $n === 0 ? 'Alles geplant' : ($n === 1 ? 'Vorher einen Hinweis prüfen' : "Vorher $n Hinweise prüfen");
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
        $open = [...$this->invoices()['drafts'], ...$this->invoices()['unpaid']];

        return ["(case
            when trip_orders.cancelled_at is not null then null
            when trip_orders.instruction_only = 1 and (trip_orders.status = 'erledigt' or $past) then null
            when trip_orders.status = 'erledigt' or trip_orders.billing_status = 'abgerechnet'
                or (trip_orders.unit_price is not null and (trip_orders.billing_document_id is not null or $past)) then $billed
            when trip_orders.billing_document_id is not null and $past and not {$this->in('trip_orders.billing_document_id', $open)} then null
            when trip_orders.date_from is null
                or (coalesce(trip_orders.external_company, '') = '' and (trip_orders.vehicle_id is null or trip_orders.driver_id is null)) then 'einteilen'
            when $past then 'erfassen'
            when $isClash then 'umplanen'
            when trip_orders.status = 'entwurf' then 'einteilen'
            when trip_orders.status = 'disponiert' then 'ausgeben'
            when trip_orders.changed_at is not null then 'informieren'
            else 'abwarten'
            end)", [$today, $today, ...$billedBindings, $today, ...$open, $today, ...$clashes]];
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
        $journey = fn (string $condition) => "exists (select 1 from documents d where d.journey_id = trip_orders.journey_id and d.type = 'rechnung' and d.cancelled_by_id is null and $condition)";

        return ["(case
            when trip_orders.billing_document_id is not null then (case
                when {$this->in('trip_orders.billing_document_id', $drafts)} then 'berechnen'
                when {$this->in('trip_orders.billing_document_id', $unpaid)} then 'zahlung' end)
            when trip_orders.unit_price is not null then 'abrechnen'
            when {$journey($this->in('d.id', $drafts))} then 'berechnen'
            when {$journey($this->in('d.id', $unpaid))} then 'zahlung'
            when {$journey("d.status <> 'entwurf'")} then null
            else 'berechnen' end)", [...$drafts, ...$unpaid, ...$drafts, ...$unpaid]];
    }

    /**
     * Alle Rechnungen, die noch nicht erledigt sind (bezahlt wie in Journey::completionRule). `drafts`: Wir sind dran (Entwurf, oder
     * festgeschrieben und noch nicht verschickt), `unpaid`: Der Kunde ist dran.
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
            ->selectRaw('d.id, d.status, d.sent_at, round(d.payable_total - coalesce(p.paid, 0), 2) as open')->get();
        [$drafts, $unpaid] = $rows->partition(fn ($d) => $d->status === DocumentStatus::Entwurf->value || ($d->sent_at === null && (float) $d->open > 0));

        return $this->invoices = ['drafts' => $drafts->pluck('id')->all(), 'unpaid' => $unpaid->pluck('id')->all()];
    }

    /** @param list<string> $values */
    private function in(string $column, array $values): string
    {
        return $values === [] ? '(1 = 0)' : "($column in (".implode(',', array_fill(0, count($values), '?')).'))';
    }

    /**
     * Kommende Fahrten, deren Bus oder Fahrer doppelt verplant, deren Fahrer abwesend oder deren Bus gesperrt ist. Ob es sich wirklich überschneidet,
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
            ->get(['id', 'vehicle_id', 'driver_id', 'driver2_id', 'date_from', 'date_to', 'starts_at', 'ends_at']);

        // Wartet der Bus am Ziel, ist er bis zur nächsten Fahrt belegt, auch wenn die Fahrt dorthin schon vorbei ist
        $waiting = $this->availability->waitingTrips($this->today());
        $current = $trips->pluck('id')->flip();
        $trips = $trips->concat($waiting->whereNotIn('id', $current->keys())->map(fn (TripOrder $t) => (object) ($t->only(['id', 'vehicle_id', 'driver_id', 'driver2_id']) + [
            'date_from' => $t->date_from->toDateString(), 'date_to' => null, 'starts_at' => $t->starts_at?->format('Y-m-d H:i:s'), 'ends_at' => null,
        ]))->values())->sortBy([['date_from', 'asc'], ['id', 'asc']])->values();

        $byResource = [];
        foreach ($trips as $t) {
            $t->until = $t->date_to ?? $t->date_from;
            if ($wait = $waiting->get($t->id)) {
                $t->until = $wait->busyUntilDay()->toDateString();
                $t->ends_at = $wait->busyUntil()?->format('Y-m-d H:i:s');
            }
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
                    $timed = $a->starts_at && $a->ends_at && $b->starts_at && $b->ends_at;
                    if (! $timed || ($a->starts_at < $b->ends_at && $b->starts_at < $a->ends_at)) {
                        $pairs[] = [$a->id, $b->id];
                    }
                }
            }
        }

        $found = [];
        $models = collect(array_unique(array_merge(...$pairs ?: [[]])))->chunk(1000)
            ->flatMap(fn ($ids) => TripOrder::whereIn('id', $ids->values())->get())->keyBy('id')->merge($waiting);
        foreach ($pairs as [$a, $b]) {
            if ($this->availability->isBusy($models[$a], $models[$b])) {
                $found[$a] = $found[$b] = true;
            }
        }

        $last = Carbon::parse($trips->max('until') ?? $today);
        $absences = $this->availability->absences($this->today(), $last)->toBase()->concat($this->availability->blocks($this->today(), $last));
        foreach ($absences as $absence) {
            foreach ($byResource[$absence instanceof VehicleBlock ? "v$absence->vehicle_id" : "d$absence->driver_id"] ?? [] as $t) {
                if ($absence->start_date->toDateString() <= $t->until && $absence->end_date->toDateString() >= $t->date_from) {
                    $found[$t->id] = true;
                }
            }
        }

        return $this->clashes = array_map('strval', array_keys(array_intersect_key($found, $current->all())));
    }

    private function today(): Carbon
    {
        return Carbon::today(TripAvailability::TIMEZONE);
    }
}
