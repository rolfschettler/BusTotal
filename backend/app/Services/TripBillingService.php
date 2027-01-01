<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\TripOrderStatus;
use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\DocumentPayment;
use App\Models\JourneySection;
use App\Models\PricingSetting;
use App\Models\TripOrder;
use App\Models\TripOrderLeg;
use App\Models\TripOrderTime;
use App\Support\LineTexts;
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

    /** Steuerhinweis der Zeilen für den Auslandsanteil. */
    private const ABROAD_NOTE = 'Nicht steuerbar: Beförderung im Ausland (§ 3b Abs. 1 UStG)';

    public function __construct(private readonly PaymentService $payments, private readonly DocumentCalculator $calculator) {}

    /** Gilt für die Rechnung einer Reise. */
    public function applies(Document $invoice): bool
    {
        return $invoice->type === DocumentType::Rechnung && $invoice->journey_id !== null;
    }

    /** Monatsrechnung über regelmäßige Fahrten: Zu ihr gehören genau die Fahrten, die beim Erstellen gewählt wurden. */
    private function isMonthly(Document $invoice): bool
    {
        return $invoice->type === DocumentType::Rechnung && $invoice->journey_id === null && $invoice->id !== null;
    }

    /**
     * Fahrten, auf deren Rückerfassung die Rechnung wartet. Regelmäßige Fahrten werden auch ohne sie abgerechnet.
     *
     * @param  Collection<int, TripOrder>  $orders
     * @return Collection<int, TripOrder>
     */
    private function unreported(Collection $orders): Collection
    {
        return $orders->filter(fn (TripOrder $o) => $o->status !== TripOrderStatus::Erledigt && ! $o->isRegular());
    }

    /**
     * Die Fahrtaufträge dieser Rechnung: bei einer Monatsrechnung die gewählten Fahrten, sonst alle der Reise, nicht abgesagt, nicht „Nur Sammelrechnung“, noch mit keiner anderen Rechnung abgerechnet.
     *
     * @return Collection<int, TripOrder>
     */
    public function orders(Document $invoice, bool $withCollective = false): Collection
    {
        if ($this->isMonthly($invoice)) {
            return TripOrder::with(['legs.times', 'borders', 'extras', 'costs'])
                ->where('billing_document_id', $invoice->id)->whereNotNull('unit_price')
                ->orderBy('date_from')->orderBy('starts_at')->orderBy('id')->get();
        }
        if (! $this->applies($invoice)) {
            return collect();
        }

        return TripOrder::with(['legs.times', 'borders', 'extras', 'costs'])
            ->where('journey_id', $invoice->journey_id)
            ->whereNull('cancelled_at')
            // Ausflüge mit dem Bus der Hin- und Rückfahrt sind in ihr enthalten
            ->where('instruction_only', false)
            ->when(! $withCollective, fn ($q) => $q->where('collective_only', false))
            ->where(fn ($q) => $q->whereNull('billing_document_id')->orWhere('billing_document_id', $invoice->id))
            ->orderBy('date_from')->orderBy('bus_no')->get();
    }

    /**
     * Für die Oberfläche: noch nicht erfasste Fahrten, die offenen Vorschläge und Hinweise. Null, wenn es nichts abzurechnen gibt.
     *
     * @return array{required: bool, open_orders: list<array<string, mixed>>, suggestions: list<array<string, mixed>>, hints: list<string>}|null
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
        if ($this->isSplit($taken->keys()->all())) {
            $taken->put('abroad', true);
        }
        $byRoute = $this->byRoute($invoice);
        if ($byRoute) {
            // Es zählt, was gefahren wurde: Steht eine andere Zahl in der Rechnung, fehlt die richtige noch
            foreach ($items as $item) {
                if ($item['kind'] === 'km' && abs((float) $lines->firstWhere('id', $item['line_id'])?->quantity - (float) $item['quantity']) >= 0.05) {
                    $taken->forget($item['ref']);
                }
            }
        }

        // Eine Position, deren Eintrag in der Rückerfassung inzwischen geändert wurde, muss das Büro ansehen.
        $known = collect($items)->pluck('ref')->flip();
        foreach ($lines as $line) {
            if ($line->source_ref !== null && ! str_starts_with($line->source_ref, 'km:') && ! str_starts_with($line->source_ref, 'abroad:') && ! $known->has($line->source_ref)) {
                $hints[] = "Position {$line->position} „{$line->title}“ passt nicht mehr zur Rückerfassung. Bitte prüfen, damit nichts doppelt berechnet wird.";
            }
        }

        return [
            // Ohne Rückerfassung lässt sich diese Rechnung nicht festschreiben (siehe required)
            'required' => $byRoute || $this->goesAbroad($invoice),
            'by_route' => $byRoute,
            'open_orders' => $this->unreported($orders)->map(fn (TripOrder $o) => [
                'id' => $o->id, 'number' => $o->number, 'title' => $o->title, 'bus_no' => $o->bus_no,
                'status' => $o->status->value, 'date_from' => $o->date_from?->toDateString(),
                // Vor dem ersten Fahrttag geht die Rückerfassung nicht: Die Oberfläche nennt dann den Tag statt einer Taste
                'report_from' => $o->date_from?->toDateString() > Carbon::today('Europe/Berlin')->toDateString() ? $o->date_from->toDateString() : null,
            ])->values()->all(),
            'suggestions' => array_values(array_filter($items, fn (array $i) => ! $taken->has($i['ref']))),
            'hints' => array_values(array_unique($hints)),
        ];
    }

    /**
     * Was als Nächstes in die Rechnung gehört und ohne Eingabe feststeht. Der Auslandsanteil teilt die fertigen Beträge auf und kommt
     * deshalb zuletzt. Mit $only nur Leistungen und Kosten dieses Fahrtauftrags: Was das Büro bei den anderen gelöscht hat, bleibt gelöscht.
     *
     * @return array<string, mixed>|null
     */
    public function next(Document $invoice, ?TripOrder $only = null): ?array
    {
        return collect($this->check($invoice)['suggestions'] ?? [])->first(fn (array $i) => $i['takeable'] && match ($i['kind']) {
            'km' => true,
            'abroad' => (float) $i['quantity'] > 0,
            default => $i['gross'] !== null && ($only === null || $i['order_id'] === $only->id),
        });
    }

    /** @return list<string> Kennungen aller Einträge aus der Rückerfassung, auch der schon übernommenen */
    public function refs(Document $invoice): array
    {
        return array_column($this->items($invoice, $this->orders($invoice))[0], 'ref');
    }

    /** Einzelne Fahrt nach Strecke: Abgerechnet wird immer nach gefahrenen Kilometern. */
    private function byRoute(Document $invoice): bool
    {
        return $invoice->journey_id !== null && JourneySection::where('journey_id', $invoice->journey_id)->where('pricing', 'strecke')->exists();
    }

    private function goesAbroad(Document $invoice): bool
    {
        return $invoice->journey_id !== null && JourneySection::where('journey_id', $invoice->journey_id)->where('abroad', true)->exists();
    }

    /**
     * Ohne Rückerfassung fehlen nach Strecke die gefahrenen Kilometer und im Ausland der Anteil ohne deutsche Umsatzsteuer. Darüber
     * entscheidet niemand mit einer Rückfrage.
     *
     * @return list<string>
     */
    public function required(Document $invoice): array
    {
        if (! $this->applies($invoice)) {
            return [];
        }
        $byRoute = $this->byRoute($invoice);
        if (! $byRoute && ! $this->goesAbroad($invoice)) {
            return [];
        }
        // Eine Reise kann Fahrten enthalten, deren Rückerfassung freiwillig ist (Festpreis im Inland): Sie halten hier nicht auf
        $open = $this->orders($invoice)->where('status', '!=', TripOrderStatus::Erledigt)->filter(fn (TripOrder $o) => $o->legs->contains(fn (TripOrderLeg $l) => $l->isByRoute() || ! empty($l->route['abroad'])));
        $byKm = $open->contains(fn (TripOrder $o) => $o->legs->contains(fn (TripOrderLeg $l) => $l->isByRoute()));
        $open = $open->count();
        if ($open > 0 && $byKm) {
            return [($open === 1 ? 'Ein Fahrtauftrag ist' : "{$open} Fahrtaufträge sind").' noch nicht rückerfasst. Abgerechnet wird nach gefahrenen Kilometern, sie fehlen noch.'];
        }
        if ($open > 0) {
            return [($open === 1 ? 'Diese Fahrt geht ins Ausland und ist' : "Diese Fahrt geht ins Ausland. {$open} Fahrtaufträge sind").' noch nicht rückerfasst. Ohne die Rückerfassung fehlt der Auslandsanteil für die Umsatzsteuer.'];
        }
        $kinds = array_column($this->check($invoice)['suggestions'] ?? [], 'kind');
        if ($byRoute && in_array('km', $kinds, true)) {
            return ['Die gefahrenen Kilometer stehen noch nicht in der Rechnung. Bitte übernehmen.'];
        }

        return in_array('abroad', $kinds, true) ? ['Der Auslandsanteil steht noch nicht in der Rechnung. Bitte „Fahrt ins Ausland“ übernehmen.'] : [];
    }

    /**
     * Solange eine Fahrt nicht erfasst ist oder etwas aus der Rückerfassung in der Rechnung fehlt, wird nicht festgeschrieben, außer
     * ausdrücklich ohne diese Angaben: Nichts geht verloren, ohne dass es jemand entschieden hat.
     */
    public function problems(Document $invoice): array
    {
        $open = $this->unreported($this->orders($invoice))->count();

        $problems = $open === 0 ? [] : [($open === 1 ? 'Eine Fahrt ist' : "{$open} Fahrten sind").' noch nicht rückerfasst. Bitte zuerst die Rückerfassung abschließen oder ohne diese Angaben festschreiben.'];
        $missing = array_column($this->check($invoice)['suggestions'] ?? [], 'title');
        if ($missing !== []) {
            $problems[] = 'Aus der Rückerfassung fehlt noch in der Rechnung: '.implode(', ', $missing).'. Bitte übernehmen oder ohne diese Angaben festschreiben.';
        }

        return $problems;
    }

    /**
     * Die Positionen der Rechnung mit dem gewählten Vorschlag.
     *
     * @param  list<array<string, mixed>>  $lines  vorhandene Positionen
     * @param  string|null  $price  Bruttobetrag, wenn in der Rückerfassung keiner steht
     * @param  string|null  $km  Kilometer im Ausland beim Aufteilen
     * @return list<array<string, mixed>>
     */
    public function take(Document $invoice, array $lines, string $ref, ?string $price, ?string $km = null): array
    {
        [$items] = $this->items($invoice, $this->orders($invoice));
        $item = collect($items)->firstWhere('ref', $ref);
        if ($item === null) {
            $this->fail('Diesen Vorschlag gibt es nicht mehr. Bitte die Seite neu laden.');
        }
        $byRoute = $this->byRoute($invoice);
        if (! ($byRoute && $item['kind'] === 'km') && collect($lines)->contains(fn (array $l) => ($l['source_ref'] ?? null) === $ref)) {
            $this->fail('Das ist schon übernommen.');
        }
        if (! $item['takeable']) {
            $this->fail((string) $item['note']);
        }
        if ($item['kind'] === 'abroad') {
            foreach ($item['shares'] as $section => [$total, $foreign]) {
                // Bei einer Reise hat jede Fahrt ihren eigenen Anteil
                $lines = $this->split($lines, $total, $section === '' || count($item['shares']) === 1 ? (float) ($km ?? $foreign) : $foreign, $section);
            }

            return $lines;
        }

        if ($item['kind'] === 'km') {
            foreach ($lines as $i => $line) {
                if ($line['id'] === $item['line_id']) {
                    // Die geplanten Kilometer und ein älterer Vermerk gelten nicht mehr
                    $line['description'] = LineTexts::withoutQuantityNote((string) $line['description']);
                    $lines[$i] = ['quantity' => $item['quantity'], 'source_ref' => $ref,
                        'description' => $item['line_note'].($line['description'] !== '' ? ' · '.$line['description'] : '')] + $line;
                }
            }

            return $byRoute ? $this->fillMinimum($lines, $item) : $lines;
        }

        $gross = $item['gross'];
        if ($gross === null) {
            if ($price === null || (float) $price <= 0) {
                $this->fail('Bitte den Betrag angeben.');
            }
            $gross = $price;
        }

        // Zu den Positionen derselben Fahrt, nicht ans Ende hinter die anderen Fahrten der Reise
        $same = array_keys(array_filter(array_values($lines), fn (array $l) => $item['journey_section_id'] !== null && ($l['journey_section_id'] ?? null) === $item['journey_section_id']));
        array_splice($lines, $same === [] ? count($lines) : end($same) + 1, 0, [[
            'title' => $item['title'], 'description' => $item['detail'], 'quantity' => '1', 'unit' => 'pauschal',
            'unit_price' => $this->net($gross, $item['tax_rate']), 'tax_rate' => $item['tax_rate'], 'tax_note' => null,
            'trip_kind' => $item['trip_kind'], 'journey_section_id' => $item['journey_section_id'],
            'vehicle_type' => $item['vehicle_type'], 'source_ref' => $ref,
        ]]);

        return $lines;
    }

    /**
     * Der Ausgleich zum Mindestpreis füllt nur auf, was die Fahrt nicht selbst einbringt: Sind mehr Kilometer gefahren, wird er kleiner.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private function fillMinimum(array $lines, array $item): array
    {
        foreach ($lines as $i => $line) {
            if ($line['id'] !== $item['minimum_line_id']) {
                continue;
            }
            if ((float) $item['minimum'] > 0) {
                $lines[$i]['unit_price'] = $item['minimum'];
            } else {
                unset($lines[$i]);
            }
        }

        return array_values($lines);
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
        foreach ($orders->concat($orders->flatMap(fn (TripOrder $o) => $o->excursions())) as $order) {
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

        foreach ($orders as $order) {
            [$more, $moreHints] = $this->underway($order, $pricing);
            array_push($items, ...$more);
            array_push($hints, ...$moreHints);
        }

        [$abroad, $abroadHints] = $this->abroad($invoice, $orders, $items);

        return [[...$items, ...$abroad], [...$hints, ...$abroadHints]];
    }

    /**
     * Zusatzleistungen und weiterberechnete Kosten eines rückerfassten Fahrtauftrags, mit den Hinweisen dazu.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    public function underway(TripOrder $order, PricingSetting $pricing): array
    {
        $items = [];
        $hints = [];
        if ($order->status === TripOrderStatus::Erledigt) {
            $base = [
                'order_id' => $order->id, 'trip_kind' => $order->trip_kind?->value,
                'journey_section_id' => $order->legs->first()?->journey_section_id, 'vehicle_type' => $order->vehicle_type?->value,
            ];
            $where = collect([
                ($order->isRegular() ? $order->serviceDate() : $order->date_from)?->format('d.m.Y'), 'Fahrtauftrag '.($order->number ?? $order->title),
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
                    'note' => null,
                ];
                if ($c->travel_service) {
                    $hints[] = "„{$c->category->label()}“ ist eine Reisevorleistung: Für die Steuer gelten Besonderheiten (§ 25 UStG). Bitte mit dem Steuerberater klären.";
                }
            }
        }

        return [$items, $hints];
    }

    /**
     * Fahrt ins Ausland (§ 3b UStG): ein Vorschlag für den ganzen Auftrag. Er erscheint, sobald alle Fahrten erfasst sind und
     * mindestens ein Grenzübertritt eingetragen ist.
     *
     * @param  Collection<int, TripOrder>  $orders
     * @param  list<array<string, mixed>>  $items  die übrigen Vorschläge
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    private function abroad(Document $invoice, Collection $orders, array $items): array
    {
        // Reise aus einzelnen Fahrten: Nur die Fahrten ins Ausland werden aufgeteilt, jede für sich
        $rides = $orders->filter(fn (TripOrder $o) => $o->legs->contains(fn (TripOrderLeg $l) => isset($l->route['included'])));
        if ($rides->isNotEmpty()) {
            $crossing = $rides->filter(fn (TripOrder $o) => $o->borders->isNotEmpty() || ! empty($o->legs->first()->route['abroad']))->map(fn (TripOrder $o) => $o->legs->first()->journey_section_id);
            $orders = $rides->filter(fn (TripOrder $o) => $crossing->contains($o->legs->first()->journey_section_id));
        }
        if ($orders->every(fn (TripOrder $o) => $o->borders->isEmpty())
            || $orders->contains(fn (TripOrder $o) => $o->status !== TripOrderStatus::Erledigt)) {
            return [[], []];
        }
        $lines = $invoice->lines()->get();
        if ($this->isSplit($lines->pluck('source_ref')->filter()->all())) {
            // Der Eintrag bleibt bekannt, angeboten wird er nicht mehr (siehe check).
            return [[], []];
        }

        $total = 0.0;
        $foreign = 0.0;
        $known = true;
        $shares = [];
        foreach ($orders as $order) {
            $km = $this->passengerKm($order);
            if ($km === null) {
                return [[], ['Fahrt ins Ausland: Es fehlen Kilometerstände. Bitte die Positionen von Hand in Inland und Ausland aufteilen.']];
            }
            $total += $km;
            $abroad = 0.0;
            foreach ($order->borders as $border) {
                $known = $known && $border->km_in !== null && $border->km_out !== null;
                $abroad += max(0, (int) $border->km_out - (int) $border->km_in);
            }
            $foreign += $abroad;
            $section = $rides->isEmpty() ? '' : (string) $order->legs->first()->journey_section_id;
            $shares[$section] = [($shares[$section][0] ?? 0.0) + $km, ($shares[$section][1] ?? 0.0) + $abroad];
        }
        if ($total <= 0 || ! $lines->contains(fn (DocumentLine $l) => $this->isTransport($l->journey_section_id, $l->source_ref, (string) $l->tax_rate))) {
            return [[], ['Fahrt ins Ausland: Es gibt keine Position zum Aufteilen. Bitte den Auslandsanteil von Hand eintragen.']];
        }

        $shares = array_filter(array_map(fn (array $s) => [$s[0], min($s[1], $s[0])], $shares), fn (array $s) => $s[1] > 0 || ! $known);
        $kmOpen = collect($items)->contains(fn (array $i) => $i['kind'] === 'km' && ! $lines->contains('source_ref', $i['ref']));
        $countries = $orders->flatMap(fn (TripOrder $o) => $o->borders->pluck('country'))->unique()->implode(', ');

        return [[[
            'ref' => 'abroad', 'kind' => 'abroad', 'title' => 'Fahrt ins Ausland',
            'detail' => $countries.'. Teilt die Beförderung in Inland (mit Steuer) und Ausland (ohne). Der Nettopreis bleibt gleich.',
            'quantity' => $known ? (string) min($foreign, $total) : null, 'total' => (string) $total, 'shares' => $shares,
            'net' => null, 'gross' => null, 'tax_rate' => '0', 'cash' => false, 'takeable' => ! $kmOpen,
            'note' => $kmOpen ? 'Bitte zuerst die gefahrenen Kilometer übernehmen.' : null,
        ]], []];
    }

    /** Zeilen für die Kilometer. Eine Bereitstellung ohne km-Stand zählt nicht mit: Sie liegt am selben Ort wie die Abfahrt danach. */
    private function measuredRows(TripOrderLeg $leg): Collection
    {
        return $leg->times->reject(fn (TripOrderTime $t) => $t->event === TripOrderTime::STAGING && $t->km === null)->values();
    }

    /**
     * Kilometer der Beförderung eines Busses: alle Strecken ohne die leere Fahrt vom und zum Betriebshof. Was der Bus zwischen zwei
     * Strecken am Ziel fährt, gehört nicht dazu.
     */
    private function passengerKm(TripOrder $order): ?float
    {
        $sum = 0.0;
        foreach ($order->legs as $leg) {
            $km = $this->legKm($leg, ['betriebshof']);
            // Festpreis: Ist unklar, wie viel leer war, wird nichts geschätzt
            if ($km === null || ($leg->isFixedPrice() && ! $km['known'])) {
                return null;
            }
            $sum += $km['total'] - $km['empty'];
        }

        return $order->legs->isEmpty() ? null : $sum;
    }

    /**
     * Gefahrene Kilometer einer Strecke und wie viele davon leer. Sind die Teilstrecken nicht vollständig gekennzeichnet, gilt die
     * geplante Leerfahrt. Null ohne Kilometerstände am Anfang und Ende.
     *
     * @param  list<string>  $empty  Arten, die als leer zählen
     *                               Fehlt ein Kilometerstand dazwischen, reicht es, wenn die Teilstrecken davor und danach beide leer oder beide nicht leer sind.
     * @return array{total: float, empty: float, known: bool}|null
     */
    private function legKm(TripOrderLeg $leg, array $empty): ?array
    {
        $rows = $this->measuredRows($leg);
        if ($rows->count() < 2 || $rows->first()->km === null || $rows->last()->km === null) {
            // Der Fremdunternehmer nennt nur die Kilometer, leer war dann, was leer geplant ist
            $driven = $leg->isByRoute() && filled($leg->order->external_company) ? $leg->order->driven_km : null;

            return $driven === null ? null : ['total' => (float) $driven, 'empty' => min((float) ($leg->route['trip']['empty_km'] ?? 0), (float) $driven), 'known' => true];
        }
        $total = (float) ($rows->last()->km - $rows->first()->km);
        $marked = true;
        $km = 0.0;
        $before = $rows->first()->km;
        $kinds = [];
        foreach ($rows->slice(1) as $row) {
            $kinds[] = in_array($row->leg, $empty, true);
            $marked = $marked && filled($row->leg);
            if ($row->km === null) {
                continue;
            }
            $marked = $marked && count(array_unique($kinds)) === 1;
            $km += $kinds[0] ? $row->km - $before : 0;
            [$before, $kinds] = [$row->km, []];
        }
        $planned = $leg->route['trip']['empty_km'] ?? null;
        $km = (float) ($marked ? $km : $planned);

        return ['total' => $total, 'empty' => max(0.0, min($km, $total)), 'known' => $marked || $planned !== null];
    }

    /** Zur Beförderung gehören die besteuerten Positionen einer Strecke, ohne Zusatzleistungen und Kosten von unterwegs. */
    private function isTransport(?string $sectionId, ?string $ref, string $rate): bool
    {
        return $sectionId !== null && (float) $rate > 0 && ($ref === null || str_starts_with($ref, 'km:'));
    }

    /** @param  list<string|null>  $refs */
    private function isSplit(array $refs): bool
    {
        return collect($refs)->contains(fn (?string $r) => str_starts_with((string) $r, 'abroad:'));
    }

    /**
     * Jede Beförderungsposition wird zu einer Zeile Inland und einer Zeile Ausland; zusammen ergeben sie auf den Cent den alten
     * Nettobetrag.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private function split(array $lines, float $total, float $foreign, string $section = ''): array
    {
        if ($foreign <= 0 || $foreign > $total) {
            $this->fail('Bitte die Kilometer im Ausland angeben, höchstens '.$this->number($total).'.');
        }

        $result = [];
        foreach ($lines as $line) {
            if (($section !== '' && $line['journey_section_id'] !== $section) || ! $this->isTransport($line['journey_section_id'], $line['source_ref'], $line['tax_rate'])) {
                $result[] = $line;

                continue;
            }
            $cents = $this->calculator->lineNetCents($line['quantity'], $line['unit_price']);
            $inside = (int) round($cents * ($total - $foreign) / $total);
            $from = number_format($cents / 100, 2, ',', '.').' €';
            if ($line['unit'] !== 'pauschal' || (float) $line['quantity'] !== 1.0) {
                $quantity = rtrim(rtrim(number_format((float) $line['quantity'], 2, ',', '.'), '0'), ',');
                $unit = match (true) {
                    $line['unit'] === 'Std' => 'Std.',
                    (float) $line['quantity'] === 1.0 => $line['unit'],
                    default => ['Tag' => 'Tage', 'Nacht' => 'Nächte'][$line['unit']] ?? $line['unit'],
                };
                $from = "{$quantity} {$unit} × ".number_format((float) $line['unit_price'], 2, ',', '.').' € = '.$from;
            }
            // Der Anteil steht vorn: Menge und Einzelpreis der Position sind durch das Aufteilen verschwunden
            $part = fn (string $ref, string $label, float $km, int $amount) => [
                'title' => "{$line['title']} ({$label})",
                'description' => collect(["Anteil {$label}: {$this->number($km)} von {$this->number($total)} km mit Fahrgästen, aus {$from}", $line['description']])->filter()->implode(' · '),
                'quantity' => '1', 'unit' => 'pauschal', 'unit_price' => number_format($amount / 100, 2, '.', ''), 'source_ref' => $ref,
            ] + $line;

            if ($foreign < $total) {
                $result[] = $part('abroad:in', 'Inland', $total - $foreign, $inside);
            }
            $result[] = ['tax_rate' => '0', 'tax_note' => self::ABROAD_NOTE] + $part('abroad:out', 'Ausland', $foreign, $cents - $inside);
        }

        return $result;
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, ',', '.'), '0'), ',');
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
        // Nach dem Aufteilen in Inland und Ausland gibt es keine Kilometerposition mehr.
        if ($this->isSplit($lines->pluck('source_ref')->filter()->all())) {
            return [[], []];
        }
        // Gar keine Kilometerposition: Das steht im Beleg schon am Feld „Preis“, mit der Taste zum Umstellen.
        if (! $lines->contains('unit', 'km')) {
            return [[], []];
        }
        // Je Strecke und Fahrzeugtyp: die Strecken aller Busse, die sie fahren
        $legs = fn (Collection $orders) => $orders->flatMap(fn (TripOrder $o) => $o->legs->map(fn (TripOrderLeg $l) => ['order' => $o, 'leg' => $l]))
            ->groupBy(fn (array $r) => $r['leg']->journey_section_id.':'.$r['order']->vehicle_type?->value);
        $all = $legs($this->orders($invoice, true));
        $number = $this->number(...);

        foreach ($legs($orders) as $group => $own) {
            $first = $own->first()['leg'];
            if ($first->isFixedPrice()) {
                // Eine Fahrt der Reise mit Festpreis: Die Kilometer ändern nichts
                continue;
            }
            $type = $own->first()['order']->vehicle_type?->value;
            $name = '„'.$first->title.'“';
            $ref = 'km:'.$group;
            if ($own->contains(fn (array $r) => $r['order']->status !== TripOrderStatus::Erledigt)) {
                continue;
            }
            if ($all[$group]->count() !== $own->count()) {
                $hints[] = "{$name}: Ein Teil der Busse gehört zur Sammelrechnung. Bitte die Kilometer von Hand anpassen.";

                continue;
            }
            // Eine Position ohne Fahrzeugtyp (Preis von Hand) gilt für alle Busse der Strecke, solange sie vom selben Typ sind
            $oneType = $all->keys()->filter(fn (string $g) => str_starts_with($g, $first->journey_section_id.':'))->count() === 1;
            $matching = $lines->filter(fn (DocumentLine $l) => $l->journey_section_id === $first->journey_section_id
                && ($l->vehicle_type === $type || ($oneType && $l->vehicle_type === null)) && $l->unit === 'km');
            if ($matching->count() !== 1) {
                $hints[] = "{$name}: Es gibt nicht genau eine Position mit der Einheit „km“. Bitte den Preis von Hand anpassen.";

                continue;
            }
            $driven = $loaded = $empty = 0.0;
            $complete = true;
            foreach ($own as $row) {
                $billed = $this->billedKm($row['leg'], (int) $pricing->empty_km_percent);
                $complete = $complete && $billed !== null;
                $driven += (float) $billed;
                $km = $billed === null ? null : $this->legKm($row['leg'], self::EMPTY_LEGS);
                $empty += (float) ($km['empty'] ?? 0);
                $loaded += (float) ($km['total'] ?? 0) - (float) ($km['empty'] ?? 0);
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
            // Schon einmal übernommen: Die vereinbarte Menge steht nur noch im Auftrag
            $agreed = $line->source_ref === $ref ? $invoice->source?->lines()->where('journey_section_id', $first->journey_section_id)->where('unit', 'km')->value('quantity') : null;
            $planned = (float) ($agreed ?? $line->quantity);
            $difference = round($driven - $planned, 1);
            // Wie viel sich gegenüber der Rechnung ändert, der Ausgleich zum Mindestpreis eingerechnet
            $change = ($driven - (float) $line->quantity) * (float) $line->unit_price;
            $minimum = $first->isByRoute() ? $lines->first(fn (DocumentLine $l) => $l->journey_section_id === $first->journey_section_id && $l->title === 'Mindestpreis-Ausgleich') : null;
            $fill = $minimum === null ? null : max(0.0, round((float) $minimum->unit_price - $change, 2));
            $items[] = [
                'minimum_line_id' => $minimum?->id, 'minimum' => $fill === null ? null : number_format($fill, 2, '.', ''),
                'ref' => $ref, 'kind' => 'km', 'title' => 'Gefahrene Kilometer: '.$first->title,
                'detail' => "Im Auftrag {$number($planned)} km, gefahren {$number($driven)} km (abrechenbar), Unterschied ".($difference > 0 ? '+' : '').$number($difference).' km',
                'line_note' => "Nach gefahrenen Kilometern: {$number($driven)} km statt {$number($planned)} km"
                    .($empty > 0 ? " ({$number($loaded)} km mit Fahrgästen, {$number($empty)} km Leerfahrt zu {$pricing->empty_km_percent} %)" : ''),
                'line_id' => $line->id, 'quantity' => (string) $driven,
                'net' => number_format($change + ($fill === null ? 0 : $fill - (float) $minimum->unit_price), 2, '.', ''), 'gross' => null,
                'tax_rate' => (string) $line->tax_rate, 'cash' => false, 'takeable' => true, 'note' => null,
            ];
        }

        return [$items, $hints];
    }

    /** Abrechenbare Kilometer einer Strecke: Fahrt mit Gästen plus Leerfahrten zum Prozentsatz der Preise. */
    private function billedKm(TripOrderLeg $leg, int $emptyPercent): ?float
    {
        $km = $this->legKm($leg, self::EMPTY_LEGS);

        return $km === null ? null : $km['total'] - $km['empty'] + $km['empty'] * $emptyPercent / 100;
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
