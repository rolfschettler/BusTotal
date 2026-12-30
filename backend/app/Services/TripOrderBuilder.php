<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Enums\TripOrderStatus;
use App\Models\Document;
use App\Models\Journey;
use App\Models\JourneySection;
use App\Models\TripOrder;
use App\Models\TripOrderLeg;
use App\Support\TripFrame;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Der eine Weg von der Auftragsbestätigung zu den Fahrtaufträgen: je Bus ein Auftrag mit allen seinen Strecken. Ändert eine neue
 * Auftragsbestätigung die Reise, werden die vorhandenen Aufträge angepasst; Bus, Fahrer und Zeiten bleiben.
 *
 * Fährt der Bus zwischen zwei Strecken nach Hause (TripFrame::stays), sind es zwei Aufträge: Dazwischen ist er frei. Von Hand geht dasselbe
 * mit split(). Innerhalb eines Auftrags steht der Bus zwischen den Strecken immer am Ziel.
 */
class TripOrderBuilder
{
    public function __construct(private readonly TourSnapshotService $snapshots) {}

    /** @return list<TripOrder> alle Aufträge der Reise, die neu sind oder geändert wurden */
    public function apply(Document $confirmation): array
    {
        if ($confirmation->type !== DocumentType::Auftragsbestaetigung || $confirmation->isDraft() || $confirmation->journey_id === null) {
            return [];
        }

        return DB::transaction(function () use ($confirmation) {
            $journey = Journey::lockForUpdate()->findOrFail($confirmation->journey_id);
            $slots = $this->slots($confirmation, $journey);
            $this->adoptTypes($journey, $slots);
            $existing = $this->legsOf($journey)->groupBy(fn (TripOrderLeg $l) => $this->slot($l->vehicle_type, $l->bus_no));
            $touched = [];

            foreach ($slots->keys()->merge($existing->keys())->unique() as $slot) {
                foreach ($this->applySlot($confirmation, $journey, $slots->get($slot, []), $existing->get($slot, collect())) as $order) {
                    $touched[$order->id] = $order;
                }
            }

            return array_values($touched);
        });
    }

    /**
     * Einzelne Strecken zu einem eigenen Auftrag machen: anderer Bus, anderer Fahrer, oder der Bus fährt zwischendurch nach Hause.
     *
     * @param  list<string>  $legIds
     * @param  bool  $home  Fährt der Bus zwischen den getrennten Strecken zum Betriebshof?
     */
    public function split(TripOrder $order, array $legIds, bool $home): TripOrder
    {
        return DB::transaction(function () use ($order, $legIds, $home) {
            $order = $this->lockOpen($order);
            $legs = $order->legs()->get();
            $moving = $legs->whereIn('id', $legIds);
            if ($moving->isEmpty() || $moving->count() !== count(array_unique($legIds))) {
                $this->fail('Bitte die Strecken auswählen, die ein eigener Auftrag werden.');
            }
            if ($moving->count() === $legs->count()) {
                $this->fail('Mindestens eine Strecke muss in diesem Fahrtauftrag bleiben.');
            }

            $auto = $order->title === $this->title($order);
            $new = $order->replicate(['number', 'vehicle_id', 'driver_id', 'driver2_id', 'external_company', 'external_plate', 'issued_at', 'issued_by', 'changed_at', 'starts_at', 'ends_at']);
            $new->forceFill(['status' => TripOrderStatus::Entwurf, 'created_by' => auth()->id()])->save();

            foreach ($legs->values() as $i => $leg) {
                $next = $legs->values()->get($i + 1);
                if ($next !== null && $moving->contains('id', $leg->id) !== $moving->contains('id', $next->id)) {
                    $this->setDepot($leg, null, $home);
                    $this->setDepot($next, $home, null);
                }
            }
            foreach ($moving as $leg) {
                $leg->trip_order_id = $new->id;
            }
            $legs->each->save();
            $this->finish($order, $auto);
            $this->finish($new, true);

            return $new->fresh();
        });
    }

    /** Alle Aufträge desselben Busses in dieser Reise wieder zu einem machen. Bus und Fahrer dieses Auftrags gelten für alle Strecken. */
    public function merge(TripOrder $order): TripOrder
    {
        return DB::transaction(function () use ($order) {
            $order = $this->lockOpen($order);
            $others = $this->siblings($order);
            if ($others->isEmpty()) {
                $this->fail('Es gibt keinen weiteren Fahrtauftrag dieses Busses.');
            }
            $auto = $order->title === $this->title($order);
            foreach ($others as $other) {
                $this->lockOpen($other);
                if ($other->number !== null) {
                    $this->fail("Der Fahrtauftrag {$other->number} hat schon eine Nummer und bleibt deshalb ein eigener Auftrag.");
                }
                TripOrderLeg::where('trip_order_id', $other->id)->update(['trip_order_id' => $order->id]);
                $other->delete();
            }
            $legs = $this->sorted($order->legs()->get());
            foreach ($legs as $i => $leg) {
                $this->setDepot($leg, $i === 0 ? true : false, $i === $legs->count() - 1);
                $leg->save();
            }
            $this->finish($order, $auto);

            return $order->fresh();
        });
    }

    /** Weitere Aufträge desselben Busses in derselben Reise. @return Collection<int, TripOrder> */
    public function siblings(TripOrder $order): Collection
    {
        return $order->journey_id === null ? collect() : TripOrder::where('journey_id', $order->journey_id)->where('id', '!=', $order->id)
            ->where('vehicle_type', $order->vehicle_type?->value)->where('bus_no', $order->bus_no)->whereNull('cancelled_at')->orderBy('date_from')->get();
    }

    /** Stand vor dem Ausgeben: „Geplant“ heißt vollständig. Ein ausgegebener Auftrag bleibt ausgegeben. */
    public function refreshStatus(TripOrder $order): TripOrder
    {
        if (! $order->isIssued()) {
            $m = $order->load('legs')->missing();
            $order->status = $m['vehicle'] || $m['driver'] || $m['destination'] !== [] || $m['times'] !== [] ? TripOrderStatus::Entwurf : TripOrderStatus::Disponiert;
        }

        return $order;
    }

    // ---------- intern ----------

    /**
     * Was die Auftragsbestätigung verlangt: je Bus seine Strecken in der Reihenfolge der Reise.
     *
     * @return Collection<string, list<array<string, mixed>>>
     */
    private function slots(Document $document, Journey $journey): Collection
    {
        $sections = JourneySection::where('journey_id', $journey->id)->with('vehicles')->get()->keyBy('id');
        $snapshot = collect($document->tour_snapshot['sections'] ?? [])->filter(fn (array $s) => $sections->has($s['section_id'] ?? null))->values();
        $slots = [];
        foreach ($snapshot as $i => $s) {
            $section = $sections[$s['section_id']];
            if ($section->tour_data !== null && ($document->section_signatures[$section->id] ?? null) === null) {
                // Preis von Hand: Die Strecke wurde ohne Einfluss auf den Beleg geplant und gilt, wie sie jetzt ist
                $s = $this->snapshots->fromArchive($section) + $s;
                $s['vehicles'] = $section->vehicles->map(fn ($v) => ['type' => $v->vehicle_type?->value, 'label' => $v->vehicle_type?->label(), 'count' => $v->vehicle_count])->all();
            }
            foreach ($s['vehicles'] ?? [] as $vehicle) {
                // Nach Strecke fährt jeder Bus seine eigene, sonst fahren alle Busse dieselbe
                $buses = $section->isByRoute() ? [(int) $section->bus_no] : range(1, max(1, (int) ($vehicle['count'] ?? 1)));
                foreach ($buses as $bus) {
                    $slots[$this->slot($vehicle['type'] ?? null, $bus)][$i] = $s + [
                        'type' => $vehicle['type'] ?? null, 'bus' => $bus, 'start_at' => $section->plan['start_at'] ?? null,
                        // Die Bezeichnung, wie sie jetzt in der Reise steht (vielleicht von Hand geändert)
                        'name' => $section->title ?: ($s['title'] ?? $s['kind_label'] ?? 'Fahrt'),
                        'days' => $section->isByRoute() ? ['date_from' => $section->start_on?->toDateString(), 'date_to' => $section->endsOn()?->toDateString()] : TripFrame::days($s['kind'] ?? null, $snapshot->count(), $s, $section->start_on?->toDateString(),
                            $document->service_date_from?->toDateString(), $document->service_date_to?->toDateString()),
                    ];
                }
            }
        }

        return collect($this->nameBuses($journey, $slots))->map(function (array $wanted) {
            ksort($wanted);

            return array_values($wanted);
        });
    }

    /**
     * „Neue Fahrt“ kennt nur die Zahl der Busse, eine weitere Strecke nennt auch den Fahrzeugtyp. Es sind dieselben Busse: Bus 1 ohne Typ ist
     * der erste Bus mit Typ. Wer die Strecke schon fährt, behält sie; was übrig ist, bleibt ein eigener Bus ohne Typ.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $slots  je Bus seine Strecken nach ihrer Stelle in der Reise
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function nameBuses(Journey $journey, array $slots): array
    {
        $open = array_values(array_filter(array_keys($slots), fn (string $slot) => str_starts_with($slot, '|')));
        if ($open === []) {
            return $slots;
        }
        sort($open, SORT_NATURAL);
        $sections = collect($open)->flatMap(fn (string $slot) => array_column($slots[$slot], 'section_id'))->unique();
        $driving = $this->legsOf($journey)->whereIn('journey_section_id', $sections)->whereNotNull('vehicle_type')
            ->map(fn (TripOrderLeg $l) => $this->slot($l->vehicle_type, $l->bus_no))->unique()->sort(SORT_NATURAL)->values()->all();
        $named = array_values(array_unique([...$driving, ...array_diff(array_keys($slots), $open)]));

        foreach ($open as $old) {
            // Fährt ein Bus mit Typ dieselbe Strecke, ist er ein anderer
            $new = collect($named)->first(fn (string $slot) => array_intersect_key($slots[$slot] ?? [], $slots[$old]) === []);
            if ($new === null) {
                continue;
            }
            $named = array_diff($named, [$new]);
            [$type, $bus] = explode('|', $new);
            foreach ($slots[$old] as $position => $wanted) {
                $slots[$new][$position] = ['type' => $type, 'bus' => (int) $bus] + $wanted;
            }
            unset($slots[$old]);
        }

        return $slots;
    }

    /**
     * Ein Auftrag von Hand kennt keinen Fahrzeugtyp, erst die geplante Strecke nennt ihn. Es bleibt derselbe Bus mit demselben Fahrtauftrag.
     *
     * @param  Collection<string, list<array<string, mixed>>>  $slots
     */
    private function adoptTypes(Journey $journey, Collection $slots): void
    {
        $legs = $this->legsOf($journey);
        $taken = $legs->map(fn (TripOrderLeg $l) => $this->slot($l->vehicle_type, $l->bus_no))->unique()->values()->toBase();
        foreach ($taken->filter(fn (string $slot) => str_starts_with($slot, '|') && ! $slots->has($slot))->sort(SORT_NATURAL) as $old) {
            $new = $slots->keys()->first(fn (string $slot) => ! $taken->contains($slot));
            if ($new === null) {
                return;
            }
            $taken->push($new);
            $bus = ['vehicle_type' => $slots[$new][0]['type'], 'bus_no' => $slots[$new][0]['bus']];
            $mine = $legs->filter(fn (TripOrderLeg $l) => $this->slot($l->vehicle_type, $l->bus_no) === $old);
            TripOrder::whereIn('id', $mine->pluck('trip_order_id')->unique())->get()->each(fn (TripOrder $o) => $o->forceFill($bus)->save());
            $mine->each(fn (TripOrderLeg $l) => $l->forceFill($bus)->save());
        }
    }

    /**
     * @param  list<array<string, mixed>>  $wanted
     * @param  Collection<int, TripOrderLeg>  $legs  vorhandene Strecken dieses Busses
     * @return list<TripOrder>
     */
    private function applySlot(Document $document, Journey $journey, array $wanted, Collection $legs): array
    {
        $orders = TripOrder::whereIn('id', $legs->pluck('trip_order_id')->unique())->lockForUpdate()->get()->keyBy('id');
        $before = $orders->map(fn (TripOrder $o) => ['auto' => $o->title === $this->title($o), 'state' => $this->fingerprint($o)]);
        $legs = $legs->keyBy('journey_section_id');
        $stays = TripFrame::stays($wanted);

        foreach ($legs->keys()->diff(array_column($wanted, 'section_id')) as $gone) {
            $this->assertOpen($orders[$legs[$gone]->trip_order_id]);
            $legs[$gone]->delete();
        }

        $current = [];
        foreach ($wanted as $i => $w) {
            $leg = $legs->get($w['section_id']);
            if ($leg !== null) {
                $this->shift($leg, $leg->route['day'] ?? null, $w['days']['date_from']);
                $plan = [$leg->route['trip'] ?? null, $leg->route['start_at'] ?? null];
                $leg->forceFill(['title' => $w['name'], 'route' => $this->route($w)] + ($leg->starts_at === null && $leg->ends_at === null ? $w['days'] : []));
                if ($leg->isDirty(['title', 'route'])) {
                    // Gleicher Inhalt in anderer Reihenfolge der Schlüssel ist keine Änderung
                    $this->assertOpenIf($orders[$leg->trip_order_id], $leg->isDirty('title') || Arr::except((array) $leg->getOriginal('route'), 'start_at') != Arr::except($leg->route, 'start_at'));
                }
                $this->followPlan($orders[$leg->trip_order_id], $leg, $plan, [$w['trip'] ?? null, $w['start_at']], $w['days']['date_from']);
            } else {
                $leg = new TripOrderLeg;
                $leg->forceFill([
                    'journey_section_id' => $w['section_id'], 'vehicle_type' => $w['type'], 'bus_no' => $w['bus'],
                    'title' => $w['name'], 'route' => $this->route($w), 'from_depot' => $i === 0 || ! $stays[$i - 1], 'to_depot' => $i === count($wanted) - 1 || ! $stays[$i],
                ] + $w['days']);
            }
            $current[$i] = $leg;
        }

        foreach ($current as $i => $leg) {
            if ($leg->exists) {
                continue;
            }
            // Eine neue Strecke gehört zum Auftrag, der den Bus hierher bringt oder von hier weiterfährt
            $order = ($i > 0 && $stays[$i - 1]) ? $orders->get($current[$i - 1]->trip_order_id) : null;
            $next = $current[$i + 1] ?? null;
            $order ??= $next?->exists && $stays[$i] ? $orders->get($next->trip_order_id) : null;
            if ($order === null) {
                $order = new TripOrder;
                $order->forceFill([
                    'status' => TripOrderStatus::Entwurf, 'journey_id' => $journey->id, 'document_id' => $document->id, 'customer_id' => $document->customer_id,
                    'title' => '', 'trip_kind' => $wanted[$i]['trip']['trip_kind'] ?? 'gelegenheit', 'vehicle_type' => $wanted[$i]['type'], 'bus_no' => $wanted[$i]['bus'],
                    'created_by' => auth()->id(),
                ])->save();
                $orders->put($order->id, $order);
                $before->put($order->id, ['auto' => true, 'state' => null]);
            }
            $this->assertOpen($order);
            $leg->trip_order_id = $order->id;
            $leg->position = $i + 1;
            $leg->forceFill(TripFrame::times($wanted[$i]['trip'] ?? null, $wanted[$i]['start_at'], $wanted[$i]['days']['date_from'], $leg->from_depot, $leg->to_depot))->save();
        }

        // Innerhalb eines Auftrags steht der Bus am Ziel, vor der ersten und nach der letzten Strecke der Reise ist er zu Hause
        foreach ($current as $i => $leg) {
            [$prev, $next] = [$current[$i - 1] ?? null, $current[$i + 1] ?? null];
            $this->setDepot($leg,
                $prev === null ? true : ($prev->trip_order_id === $leg->trip_order_id ? false : null),
                $next === null ? true : ($next->trip_order_id === $leg->trip_order_id ? false : null));
            $leg->position = $i + 1;
            $leg->save();
        }

        $touched = [];
        foreach ($orders as $order) {
            if ($order->legs()->doesntExist()) {
                // Dieser Bus fährt nicht mehr mit. Eine vergebene Nummer bleibt nachvollziehbar.
                $order->number === null ? $order->delete() : $order->forceFill(['cancelled_at' => now()])->save();
                $touched[] = $order;

                continue;
            }
            if ($order->status === TripOrderStatus::Erledigt || $order->billing_status === 'abgerechnet') {
                continue;
            }
            $order->forceFill(['document_id' => $document->id, 'customer_id' => $document->customer_id]);
            $changed = $this->fingerprint($order) !== $before[$order->id]['state'];
            if ($changed && $order->isIssued()) {
                $m = $order->load('legs')->missing();
                $order->changed_at = now();
                if ($m['destination'] !== [] || $m['times'] !== []) {
                    $order->status = TripOrderStatus::Entwurf;
                }
            }
            $this->finish($order, $before[$order->id]['auto']);
            if ($changed) {
                $touched[] = $order;
            }
        }

        return $touched;
    }

    /** Wechselt eine Seite zwischen Betriebshof und Ziel, bedeutet die Zeit dort etwas anderes: Sie wird geleert, die Abfahrt mit Gästen bleibt. Null lässt die Seite, wie sie ist. */
    private function setDepot(TripOrderLeg $leg, ?bool $from, ?bool $to): void
    {
        if ($to !== null && $leg->to_depot !== $to) {
            $leg->forceFill(['to_depot' => $to, 'ends_at' => null]);
        }
        if ($from !== null && $leg->from_depot !== $from) {
            $leg->forceFill(['from_depot' => $from] + ($from
                ? ['departure_at' => $leg->departure_at ?? $leg->starts_at, 'starts_at' => null]
                : ['starts_at' => $leg->departure_at, 'departure_at' => null]));
        }
        if (! $leg->hasReturn()) {
            $leg->forceFill(['return_at' => null, 'return_place' => null]);
        }
        if (! $leg->hasArrival()) {
            $leg->forceFill(['arrival_at' => null]);
        }
        if (! $leg->hasReturnArrival()) {
            $leg->forceFill(['return_arrival_at' => null]);
        }
    }

    private function finish(TripOrder $order, bool $autoTitle): void
    {
        foreach ($this->sorted($order->legs()->get()) as $i => $leg) {
            $leg->forceFill(['position' => $i + 1])->save();
        }
        $order->unsetRelation('legs');
        if ($autoTitle) {
            $order->title = $this->title($order);
        }
        $this->refreshStatus($order->syncSpan())->save();
    }

    /** Der Name der Reise; fährt der Bus nur einen Teil, stehen seine Strecken dabei. */
    private function title(TripOrder $order): string
    {
        $journey = $order->journey ?? Journey::find($order->journey_id);
        $titles = $order->legs()->pluck('title');
        $sections = JourneySection::where('journey_id', $order->journey_id)->get(['id', 'pricing']);
        // Nach Strecke fährt jeder Bus die ganze Fahrt
        $whole = $sections->count() === $titles->count() || $sections->contains(fn (JourneySection $s) => $s->isByRoute());

        return mb_substr((string) $journey?->title.($whole ? '' : ': '.$titles->implode(', ')), 0, 150);
    }

    /** @return Collection<int, TripOrderLeg> in der Reihenfolge der Reise */
    private function sorted(Collection $legs): Collection
    {
        $positions = JourneySection::whereIn('id', $legs->pluck('journey_section_id'))->pluck('position', 'id');

        return $legs->sortBy(fn (TripOrderLeg $l) => $positions[$l->journey_section_id] ?? $l->position)->values();
    }

    private function fingerprint(TripOrder $order): string
    {
        return $order->legs()->get()->map(fn (TripOrderLeg $l) => [$l->journey_section_id, $l->title, $l->from_depot, $l->to_depot, $l->date_from?->toDateString(), $l->date_to?->toDateString(),
            $l->starts_at?->timestamp, $l->ends_at?->timestamp, collect($l->route['trip']['stops'] ?? [])->pluck('label')->all(), ! empty($l->route['trip']['round_trip'])])->toJson();
    }

    /** @return Collection<int, TripOrderLeg> */
    private function legsOf(Journey $journey): Collection
    {
        return TripOrderLeg::whereHas('order', fn ($q) => $q->where('journey_id', $journey->id)->whereNull('cancelled_at'))->get();
    }

    private function slot(mixed $type, int $bus): string
    {
        return ($type instanceof \BackedEnum ? $type->value : $type).'|'.$bus;
    }

    /** Die Strecke ohne Preise: die Grundlage des Fahrerblatts. @return array<string, mixed> */
    private function route(array $wanted): array
    {
        return array_diff_key($wanted, array_flip(['vehicles', 'type', 'bus', 'name', 'days'])) + ['day' => $wanted['days']['date_from']]
            // Einzelne Fahrt: Beide Tage sind mit dem Kunden vereinbart (TripOrderService::assertAgreed)
            + (isset($wanted['pricing']) ? ['day_to' => $wanted['days']['date_to']] : []);
    }

    /**
     * Neu geplant: Zeiten aus dem alten Zeitplan ziehen mit, von Hand geänderte bleiben.
     *
     * @param  array{?array<string, mixed>, ?string}  $old  Tour und geplante Abfahrt
     * @param  array{?array<string, mixed>, ?string}  $new
     */
    private function followPlan(TripOrder $order, TripOrderLeg $leg, array $old, array $new, ?string $day): void
    {
        if ($old == $new || $order->status === TripOrderStatus::Erledigt || $order->billing_status === 'abgerechnet') {
            return;
        }
        $times = fn (array $plan) => TripFrame::times($plan[0], $plan[1], $day, $leg->from_depot, $leg->to_depot);
        $current = [];
        foreach (TripOrderLeg::MOMENTS as $field) {
            $current[$field] = $leg->{$field};
        }
        $leg->forceFill(TripFrame::follow($current, $times($old), $times($new)));
    }

    /** Die Strecke liegt jetzt an einem anderen Tag: Zeiten und Tage wandern mit, die Uhrzeit in Deutschland bleibt. */
    private function shift(TripOrderLeg $leg, ?string $old, ?string $new): void
    {
        if ($old === null || $new === null || $old === $new) {
            return;
        }
        $days = (int) round(Carbon::parse($old)->diffInDays(Carbon::parse($new), false));
        foreach (TripOrderLeg::MOMENTS as $field) {
            $leg->{$field} = $leg->{$field}?->copy()->timezone('Europe/Berlin')->addDays($days)->utc();
        }
        $leg->date_from = $leg->date_from?->copy()->addDays($days);
        $leg->date_to = $leg->date_to?->copy()->addDays($days);
    }

    private function assertOpenIf(TripOrder $order, bool $changed): void
    {
        if ($changed) {
            $this->assertOpen($order);
        }
    }

    private function assertOpen(TripOrder $order): void
    {
        if ($order->status === TripOrderStatus::Erledigt || $order->billing_status === 'abgerechnet') {
            $this->fail("Der Fahrtauftrag {$order->number} ist schon rückerfasst. Nehmen Sie zuerst die Rückerfassung zurück.");
        }
    }

    private function lockOpen(TripOrder $order): TripOrder
    {
        $order = TripOrder::lockForUpdate()->findOrFail($order->id);
        if ($order->isCancelled() || $order->journey_id === null) {
            $this->fail('Dieser Fahrtauftrag lässt sich nicht aufteilen.');
        }
        if ($order->isIssued() || $order->billing_status === 'abgerechnet') {
            $this->fail("Der Fahrtauftrag {$order->number} ist schon ausgegeben. Nehmen Sie zuerst die Ausgabe zurück.");
        }

        return $order;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['assignment' => [$message]]);
    }
}
