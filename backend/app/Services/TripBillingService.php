<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\TripOrderStatus;
use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\DocumentPayment;
use App\Models\PricingSetting;
use App\Models\TripOrder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Was aus der Rückerfassung in die eine Rechnung des Auftrags gehört (Etappe 4b, docs/PLAN-ETAPPE-4b.md).
 *
 * Es wird nur vorgeschlagen, nie von selbst berechnet. Jede übernommene Position merkt sich ihre Herkunft (`source_ref`), damit
 * nichts zweimal angeboten wird. Mit dem Festschreiben gelten die Fahrtaufträge als abgerechnet, der Storno gibt sie wieder frei.
 */
class TripBillingService
{
    /** Teilstrecken ohne Fahrgäste (Rückerfassung): Sie zählen wie im Angebot nur anteilig. */
    private const EMPTY_LEGS = ['betriebshof', 'leerfahrt'];

    public function __construct(private readonly PaymentService $payments) {}

    /** Gilt nur für die Rechnung zu einer Auftragsbestätigung mit Reise. */
    public function applies(Document $invoice): bool
    {
        return $invoice->type === DocumentType::Rechnung && $invoice->journey_id !== null && $invoice->source_id !== null
            && $invoice->source?->type === DocumentType::Auftragsbestaetigung;
    }

    /**
     * Die Fahrtaufträge dieser Rechnung: zu den Strecken des eigenen Auftrags (eine Reise kann mehrere Aufträge haben), nicht abgesagt, nicht „Nur Sammelrechnung“, noch mit keiner anderen Rechnung abgerechnet.
     *
     * @return Collection<int, TripOrder>
     */
    public function orders(Document $invoice, bool $withCollective = false): Collection
    {
        if (! $this->applies($invoice)) {
            return collect();
        }

        return TripOrder::with(['times', 'borders', 'extras', 'costs', 'section'])
            ->whereHas('section', fn ($q) => $q->where('journey_id', $invoice->journey_id))
            ->whereIn('journey_section_id', $this->orderSections($invoice->source))
            ->whereNull('cancelled_at')
            ->when(! $withCollective, fn ($q) => $q->where('collective_only', false))
            ->where(fn ($q) => $q->whereNull('billing_document_id')->orWhere('billing_document_id', $invoice->id))
            ->orderBy('date_from')->orderBy('bus_no')->get();
    }

    /**
     * Die Strecken, die der Auftrag umfasst. Über die Strecke statt über den Beleg am Fahrtauftrag, weil ein Fahrtauftrag auch aus einer
     * früheren Auftragsbestätigung derselben Strecke stammen kann.
     *
     * @return list<string>
     */
    private function orderSections(Document $confirmation): array
    {
        return $confirmation->lines()->pluck('journey_section_id')
            ->merge(array_column($confirmation->tour_snapshot['sections'] ?? [], 'section_id'))
            ->filter()->unique()->values()->all();
    }

    /**
     * Für die Oberfläche: noch nicht erfasste Fahrten, die offenen Vorschläge und Hinweise. Null, wenn es nichts abzurechnen gibt.
     *
     * @return array{open_orders: list<array<string, mixed>>, suggestions: list<array<string, mixed>>, hints: list<string>}|null
     */
    public function check(Document $invoice): ?array
    {
        $orders = $this->orders($invoice);
        if ($orders->isEmpty()) {
            return null;
        }
        [$items, $hints] = $this->items($invoice, $orders);
        $lines = $invoice->lines()->get();
        $taken = $lines->pluck('source_ref')->filter()->flip();

        // Eine Position, deren Eintrag in der Rückerfassung inzwischen geändert wurde, muss das Büro ansehen.
        $known = collect($items)->pluck('ref')->flip();
        foreach ($lines as $line) {
            if ($line->source_ref !== null && ! str_starts_with($line->source_ref, 'km:') && ! $known->has($line->source_ref)) {
                $hints[] = "Position {$line->position} „{$line->title}“ passt nicht mehr zur Rückerfassung. Bitte prüfen, damit nichts doppelt berechnet wird.";
            }
        }
        if ($orders->contains(fn (TripOrder $o) => $o->borders->isNotEmpty())) {
            $hints[] = 'Fahrt ins Ausland: Der Auslandsanteil wird noch nicht berechnet. Bitte vor dem Versenden mit dem Steuerberater klären.';
        }

        return [
            'open_orders' => $orders->where('status', '!=', TripOrderStatus::Erledigt)->map(fn (TripOrder $o) => [
                'id' => $o->id, 'number' => $o->number, 'title' => $o->title, 'bus_no' => $o->bus_no,
                'status' => $o->status->value, 'date_from' => $o->date_from?->toDateString(),
            ])->values()->all(),
            'suggestions' => array_values(array_filter($items, fn (array $i) => ! $taken->has($i['ref']))),
            'hints' => array_values(array_unique($hints)),
        ];
    }

    /** Solange eine Fahrt nicht erfasst ist, wird nicht festgeschrieben (außer ausdrücklich ohne Fahrtwerte). */
    public function problems(Document $invoice): array
    {
        $open = $this->orders($invoice)->where('status', '!=', TripOrderStatus::Erledigt)->count();

        return $open === 0 ? [] : [($open === 1 ? 'Eine Fahrt ist' : "{$open} Fahrten sind").' noch nicht erfasst. Bitte zuerst die Rückerfassung abschließen oder ohne Fahrtwerte abrechnen.'];
    }

    /**
     * Die Positionen der Rechnung mit dem gewählten Vorschlag.
     *
     * @param  list<array<string, mixed>>  $lines  vorhandene Positionen
     * @param  string|null  $price  Bruttobetrag, wenn in der Rückerfassung keiner steht
     * @return list<array<string, mixed>>
     */
    public function take(Document $invoice, array $lines, string $ref, ?string $price): array
    {
        [$items] = $this->items($invoice, $this->orders($invoice));
        $item = collect($items)->firstWhere('ref', $ref);
        if ($item === null) {
            $this->fail('Diesen Vorschlag gibt es nicht mehr. Bitte die Seite neu laden.');
        }
        if (collect($lines)->contains(fn (array $l) => ($l['source_ref'] ?? null) === $ref)) {
            $this->fail('Das ist schon übernommen.');
        }
        if (! $item['takeable']) {
            $this->fail((string) $item['note']);
        }

        if ($item['kind'] === 'km') {
            foreach ($lines as $i => $line) {
                if ($line['id'] === $item['line_id']) {
                    $lines[$i] = ['quantity' => $item['quantity'], 'source_ref' => $ref,
                        'description' => trim(($line['description'] ? $line['description'].' · ' : '').$item['line_note'])] + $line;
                }
            }

            return $lines;
        }

        $gross = $item['gross'];
        if ($gross === null) {
            if ($price === null || (float) $price <= 0) {
                $this->fail('Bitte den Betrag angeben.');
            }
            $gross = $price;
        }

        return [...$lines, [
            'title' => $item['title'], 'description' => $item['detail'], 'quantity' => '1', 'unit' => 'pauschal',
            'unit_price' => $this->net($gross, $item['tax_rate']), 'tax_rate' => $item['tax_rate'], 'tax_note' => null,
            'trip_kind' => $item['trip_kind'], 'journey_section_id' => $item['journey_section_id'],
            'vehicle_type' => $item['vehicle_type'], 'source_ref' => $ref,
        ]];
    }

    /** Was von den übernommenen Positionen schon bar an den Fahrer bezahlt wurde, als Betrag mit zwei Stellen. */
    public function cashPaid(Document $invoice): string
    {
        $taken = $invoice->lines()->pluck('source_ref')->filter()->flip();
        if ($taken->isEmpty()) {
            return '0.00';
        }
        [$items] = $this->items($invoice, $this->orders($invoice));
        $cents = collect($items)->filter(fn (array $i) => $i['cash'] && $i['gross'] !== null && $taken->has($i['ref']))
            ->sum(fn (array $i) => (int) round((float) $i['gross'] * 100));

        return number_format($cents / 100, 2, '.', '');
    }

    /**
     * Nach dem Festschreiben: Die Fahrtaufträge gehören zu dieser Rechnung, erfasste gelten als abgerechnet (und sind damit
     * gesperrt). Bar Bezahltes wird als Zahlung gebucht.
     */
    public function bill(Document $invoice): void
    {
        $orders = $this->orders($invoice);
        foreach ($orders as $order) {
            $order->forceFill([
                'billing_document_id' => $invoice->id,
                // Eine noch nicht erfasste Fahrt bleibt offen, damit sie disponiert und erfasst werden kann.
                'billing_status' => $order->status === TripOrderStatus::Erledigt ? 'abgerechnet' : 'offen',
            ])->save();
        }

        if ((float) $invoice->cash_paid > 0) {
            // Direkt angelegt: Das Geld ist da, auch wenn es einmal mehr als der offene Betrag sein sollte (Guthaben).
            $paidOn = $orders->max('date_to');
            DocumentPayment::create([
                'document_id' => $invoice->id, 'kind' => PaymentKind::Eingang,
                'paid_on' => ($paidOn && $paidOn->lte(Carbon::today()) ? $paidOn : Carbon::today())->toDateString(),
                'amount' => $invoice->cash_paid, 'method' => PaymentMethod::Bar->value,
                'note' => 'Unterwegs bar an den Fahrer bezahlt', 'from_trip' => true, 'created_by' => auth()->id(),
            ]);
        }
    }

    /** Beim Storno: Fahrtaufträge wieder offen, die Barbuchung entfällt (die neue Rechnung bucht sie erneut). */
    public function release(Document $invoice): void
    {
        foreach (TripOrder::where('billing_document_id', $invoice->id)->get() as $order) {
            $order->forceFill(['billing_document_id' => null, 'billing_status' => 'offen'])->save();
        }
        DocumentPayment::where('document_id', $invoice->id)->where('from_trip', true)->whereNull('cancelled_at')->get()
            ->each(fn (DocumentPayment $p) => $this->payments->cancel($p, 'Rechnung storniert'));
    }

    /**
     * Alle Vorschläge (auch schon übernommene) und die Hinweise dazu.
     *
     * @param  Collection<int, TripOrder>  $orders
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    private function items(Document $invoice, Collection $orders): array
    {
        $items = [];
        $hints = [];
        $pricing = PricingSetting::current();

        if ($invoice->price_mode === 'km') {
            [$items, $hints] = $this->kilometres($invoice, $orders, $pricing);
        }

        foreach ($orders->where('status', TripOrderStatus::Erledigt) as $order) {
            $base = [
                'order_id' => $order->id, 'trip_kind' => $order->trip_kind?->value,
                'journey_section_id' => $order->journey_section_id, 'vehicle_type' => $order->vehicle_type?->value,
            ];
            $where = collect([
                $order->date_from?->format('d.m.Y'), 'Fahrtauftrag '.($order->number ?? $order->title),
            ])->filter()->implode(' · ');
            $seen = [];
            // Stabil, auch wenn die Zeilen der Rückerfassung beim Speichern neu angelegt werden
            $ref = function (string $kind, array $values) use ($order, &$seen): string {
                $hash = substr(md5(implode('|', $values)), 0, 12);
                $n = $seen[$kind.$hash] = ($seen[$kind.$hash] ?? 0) + 1;

                return "{$kind}:{$order->id}:{$hash}:{$n}";
            };

            foreach ($order->extras as $e) {
                $cash = $e->payment === 'bar';
                $missing = $e->amount === null;
                $items[] = $base + [
                    'ref' => $ref('extra', [$e->title, $e->quantity, $e->place, $e->amount, $e->payment, $e->tax_rate]),
                    'kind' => 'extra', 'title' => $e->title,
                    'detail' => collect(['Unterwegs', $e->place, filled($e->quantity) ? 'Menge '.$e->quantity : null, $where])->filter()->implode(' · '),
                    'gross' => $missing ? null : (string) $e->amount,
                    'net' => $missing ? null : $this->net((string) $e->amount, (string) $e->tax_rate),
                    'tax_rate' => (string) $e->tax_rate, 'cash' => $cash,
                    'takeable' => ! ($cash && $missing),
                    'note' => $cash && $missing ? 'Bar bezahlt, aber der Betrag fehlt. Bitte in der Rückerfassung nachtragen.' : ($cash ? 'Schon bar an den Fahrer bezahlt.' : null),
                ];
            }

            $rate = $pricing->taxRateFor($order->trip_kind);
            foreach ($order->costs->where('charge_customer', true) as $c) {
                $missing = $c->amount === null;
                $items[] = $base + [
                    'ref' => $ref('cost', [$c->category->value, $c->amount, $c->receipt_no]),
                    'kind' => 'cost', 'title' => $c->category->label(),
                    'detail' => collect(['Unterwegs ausgelegt', filled($c->receipt_no) ? 'Beleg '.$c->receipt_no : null, $where])->filter()->implode(' · '),
                    'gross' => $missing ? null : (string) $c->amount,
                    'net' => $missing ? null : $this->net((string) $c->amount, $rate),
                    'tax_rate' => $rate, 'cash' => false, 'takeable' => true,
                    'note' => $c->travel_service ? 'Reisevorleistung: Für die Steuer gelten Besonderheiten (§ 25 UStG). Bitte mit dem Steuerberater klären.' : null,
                ];
            }
        }

        return [$items, $hints];
    }

    /**
     * Abrechnung nach Kilometern: je Strecke und Fahrzeugtyp die Menge der Position „Fahrstrecke“ durch die gefahrenen ersetzen,
     * in beide Richtungen. Der vereinbarte Kilometerpreis bleibt.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    private function kilometres(Document $invoice, Collection $orders, PricingSetting $pricing): array
    {
        $items = [];
        $hints = [];
        $lines = $invoice->lines()->get();
        $all = $this->orders($invoice, true);
        $key = fn (TripOrder $o) => $o->journey_section_id.':'.$o->vehicle_type?->value;
        $number = fn (float $v) => rtrim(rtrim(number_format($v, 1, ',', '.'), '0'), ',');

        foreach ($orders->groupBy($key) as $group => $own) {
            $first = $own->first();
            $name = '„'.$first->title.'“';
            $ref = 'km:'.$group;
            if ($own->contains(fn (TripOrder $o) => $o->status !== TripOrderStatus::Erledigt)) {
                continue;
            }
            if ($all->filter(fn (TripOrder $o) => $key($o) === $group)->count() !== $own->count()) {
                $hints[] = "{$name}: Ein Teil der Busse gehört zur Sammelrechnung. Bitte die Kilometer von Hand anpassen.";

                continue;
            }
            $matching = $lines->filter(fn (DocumentLine $l) => $l->journey_section_id === $first->journey_section_id
                && $l->vehicle_type === $first->vehicle_type?->value && $l->unit === 'km');
            if ($matching->count() !== 1) {
                $hints[] = "{$name}: Es gibt nicht genau eine Position mit der Einheit „km“. Bitte den Preis von Hand anpassen.";

                continue;
            }
            $driven = 0.0;
            $complete = true;
            foreach ($own as $order) {
                $billed = $this->billedKm($order, (int) $pricing->empty_km_percent);
                $complete = $complete && $billed !== null;
                $driven += (float) $billed;
            }
            if (! $complete) {
                $hints[] = "{$name}: Es fehlen Kilometerstände (zum Beispiel beim Fremdunternehmer). Bitte die Kilometer von Hand prüfen.";

                continue;
            }

            $line = $matching->first();
            $driven = round($driven, 1);
            // Schon übernommen: die vereinbarte Menge steht nicht mehr in der Zeile
            if ($line->source_ref !== $ref && abs($driven - (float) $line->quantity) < 0.05) {
                continue;
            }
            $planned = (float) $line->quantity;
            $difference = round($driven - $planned, 1);
            $items[] = [
                'ref' => $ref, 'kind' => 'km', 'title' => 'Gefahrene Kilometer: '.$first->title,
                'detail' => "Im Auftrag {$number($planned)} km, gefahren {$number($driven)} km (abrechenbar), Unterschied ".($difference > 0 ? '+' : '').$number($difference).' km',
                'line_note' => "Nach gefahrenen Kilometern: {$number($driven)} km statt {$number($planned)} km",
                'line_id' => $line->id, 'quantity' => (string) $driven,
                'net' => number_format($difference * (float) $line->unit_price, 2, '.', ''), 'gross' => null,
                'tax_rate' => (string) $line->tax_rate, 'cash' => false, 'takeable' => true, 'note' => null,
            ];
        }

        return [$items, $hints];
    }

    /**
     * Abrechenbare Kilometer eines Busses: Fahrt mit Gästen plus Leerfahrten zum Prozentsatz der Preise. Sind die Teilstrecken
     * nicht vollständig gekennzeichnet, gilt die geplante Leerfahrt. Null ohne Kilometerstände am Anfang und Ende.
     */
    private function billedKm(TripOrder $order, int $emptyPercent): ?float
    {
        $rows = $order->times->values();
        if ($rows->count() < 2 || $rows->first()->km === null || $rows->last()->km === null) {
            return null;
        }
        $total = (float) ($rows->last()->km - $rows->first()->km);
        $marked = $rows->every(fn ($t) => $t->km !== null) && $rows->slice(1)->every(fn ($t) => filled($t->leg));
        $empty = $marked
            ? (float) $rows->slice(1)->filter(fn ($t) => in_array($t->leg, self::EMPTY_LEGS, true))->sum(fn ($t) => $t->km - $rows[$rows->search($t) - 1]->km)
            : (float) ($order->route['trip']['empty_km'] ?? 0);
        $empty = max(0.0, min($empty, $total));

        return $total - $empty + $empty * $emptyPercent / 100;
    }

    /** Netto aus einem Bruttobetrag, kaufmännisch auf den Cent. */
    private function net(string $gross, string $rate): string
    {
        return number_format(round((float) $gross * 100 / (1 + (float) $rate / 100)) / 100, 2, '.', '');
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['document' => [$message]]);
    }
}
