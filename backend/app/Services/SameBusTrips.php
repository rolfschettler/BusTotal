<?php

namespace App\Services;

use App\Models\TripOrder;
use Illuminate\Support\Collection;

/**
 * Bleibt der Bus am Reiseziel, gehören seine Fahrten zusammen: Hinfahrt, Ausflüge und Rückfahrt haben immer denselben Bus und dieselben
 * Fahrer, „alles oder nichts“. Ein Wechsel gilt deshalb für alle. Kommt der Bus zwischendurch heim, sind es getrennte Einsätze.
 */
class SameBusTrips
{
    private const BUS = ['vehicle_id', 'external_company', 'external_plate'];

    private const DRIVERS = ['driver_id', 'driver2_id'];

    /** Das Wichtigste zuerst: So zählt bei mehreren Fahrten die schlechteste Auskunft */
    private const STATES = ['blocked', 'absent', 'busy', 'tight', 'same_day'];

    public function __construct(private TripOrderBuilder $builder, private TripAvailability $availability) {}

    /**
     * Alle Fahrten des Einsatzes in zeitlicher Folge, samt der gefragten.
     *
     * @param  Collection<int, TripOrder>|null  $trips  alle Fahrten der Reise mit `legs`, sonst werden sie geladen
     * @return Collection<int, TripOrder>
     */
    public function stay(TripOrder $order, ?Collection $trips = null): Collection
    {
        if ($order->journey_id === null) {
            return collect([$order]);
        }
        $mine = ($trips ?? $this->builder->siblings($order)->push($order)->loadMissing('legs'))->toBase()
            ->filter(fn (TripOrder $t) => $t->bus_no === $order->bus_no && $t->vehicle_type === $order->vehicle_type && $t->date_from !== null)
            ->sortBy([['date_from', 'asc'], ['starts_at', 'asc']])->values();
        $key = fn (TripOrder $t) => ($this->broughtBy($t, $mine) ?? $t)->id;
        $self = $mine->firstWhere('id', $order->id);

        return $self === null ? collect([$order]) : $mine->filter(fn (TripOrder $t) => $key($t) === $key($self))->values();
    }

    /** Beginnt die Fahrt am Reiseziel: die Hin- und Rückfahrt oder die Hinfahrt, die den Bus hingebracht hat. @param Collection<int, TripOrder> $mine */
    private function broughtBy(TripOrder $trip, Collection $mine): ?TripOrder
    {
        if ($trip->legs->first()?->from_depot !== false) {
            return null;
        }

        return $mine->first(fn (TripOrder $t) => $t->legs->first()?->from_depot && $t->legs->last()->to_depot && $t->date_from->lte($trip->date_from) && ($t->date_to ?? $t->date_from)->gte($trip->date_from))
            ?? $mine->takeUntil(fn (TripOrder $t) => $t->id === $trip->id)->last(fn (TripOrder $t) => $t->legs->first()?->from_depot && ! $t->legs->last()->to_depot);
    }

    /** Die anderen Fahrten des Einsatzes, die sich noch einteilen lassen. @return Collection<int, TripOrder> */
    public function others(TripOrder $order): Collection
    {
        return $this->stay($order)->filter(fn (TripOrder $t) => $t->id !== $order->id && $t->isOpen())->values();
    }

    /**
     * Für die Oberfläche: für wie viele Fahrten Bus und Fahrer gelten und welche davon der Fahrer schon hat. Null: nur für diese.
     *
     * @return array{count: int, issued: list<string>}|null
     */
    public function summary(TripOrder $order, ?Collection $trips = null): ?array
    {
        $open = $order->isOpen() ? $this->stay($order, $trips)->filter(fn (TripOrder $t) => $t->isOpen()) : collect();

        return $open->count() < 2 ? null : ['count' => $open->count(), 'issued' => $open->filter(fn (TripOrder $t) => $t->isIssued())->pluck('title')->values()->all()];
    }

    /**
     * Die Einteilung, die danach für alle gilt. War ein Teil hier noch offen und wurde nicht angefasst, kommt er von einer anderen Fahrt:
     * Wer nur den Bus wechselt, nimmt niemandem den Fahrer weg.
     *
     * @param  array<string, ?string>  $before
     * @param  array<string, ?string>  $after
     * @param  Collection<int, TripOrder>  $others
     * @return array<string, ?string>
     */
    public function crew(array $before, array $after, Collection $others): array
    {
        foreach ([self::BUS, self::DRIVERS] as $fields) {
            $part = fn (array $crew) => array_intersect_key($crew, array_flip($fields));
            if (array_filter($part($after)) === [] && array_filter($part($before)) === []) {
                $from = $others->first(fn (TripOrder $t) => array_filter($t->only($fields)) !== []);
                $after = array_merge($after, $from?->only($fields) ?? []);
            }
        }

        return $after;
    }

    /**
     * Wer ist nicht frei? Frei ist nur, wer bei allen Fahrten des Einsatzes frei ist.
     *
     * @param  TripOrder  $planned  die Fahrt mit den Tagen und Zeiten, die gerade im Formular stehen
     * @return array{vehicles: array<string, array{state: string, text: string}>, drivers: array<string, array{state: string, text: string}>}
     */
    public function around(TripOrder $planned, ?TripOrder $saved): array
    {
        $found = $this->availability->around($planned);
        foreach ($saved === null ? [] : $this->others($saved) as $other) {
            foreach ($this->availability->around($other) as $kind => $hits) {
                foreach ($hits as $id => $hit) {
                    $now = $found[$kind][$id] ?? null;
                    if ($now === null || array_search($hit['state'], self::STATES, true) < array_search($now['state'], self::STATES, true)) {
                        $found[$kind][$id] = $hit;
                    }
                }
            }
        }

        return $found;
    }
}
