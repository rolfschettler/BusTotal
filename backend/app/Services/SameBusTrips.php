<?php

namespace App\Services;

use App\Models\TripOrder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Bleibt der Bus am Reiseziel, gehören seine Fahrten zusammen: Hinfahrt, Ausflüge und Rückfahrt haben immer denselben Bus und dieselben
 * Fahrer, „alles oder nichts“. Ein Wechsel gilt deshalb für alle. Kommt der Bus zwischendurch heim, sind es getrennte Einsätze.
 */
class SameBusTrips
{
    private const BUS = ['vehicle_id', 'external_company', 'external_plate'];

    private const DRIVERS = ['driver_id', 'driver2_id'];

    /** Beginnt am Betriebshof (Hinfahrt, auch Hin- und Rückfahrt in einem), Ausflug vor Ort, Rückfahrt */
    private const OUTWARD = 0;

    private const THERE = 1;

    private const BACK = 2;

    public function __construct(private TripOrderBuilder $builder) {}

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
            // Am selben Tag zuerst die Hinfahrt, zuletzt die Rückfahrt: So gilt die Folge auch, wenn eine Uhrzeit falsch eingetragen ist
            ->sortBy(fn (TripOrder $t) => [$t->date_from->toDateString(), $this->role($t), (string) $t->starts_at])->values();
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
            ?? $mine->takeUntil(fn (TripOrder $t) => $t->id === $trip->id)->last(fn (TripOrder $t) => $this->role($t) === self::OUTWARD && ! $t->legs->last()->to_depot)
            // Liegt sie nach ihrem Datum außerhalb, gehört sie trotzdem dazu
            ?? $mine->first(fn (TripOrder $t) => $this->role($t) === self::OUTWARD);
    }

    private function role(TripOrder $trip): int
    {
        return match (true) {
            (bool) $trip->legs->first()?->from_depot => self::OUTWARD,
            (bool) $trip->legs->last()?->to_depot => self::BACK,
            default => self::THERE,
        };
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
     * Warum die Uhrzeiten zweier Fahrten desselben Einsatzes nicht zusammenpassen; null, wenn sie passen oder noch nicht bekannt sind.
     * Der Satz gilt für beide Fahrten.
     */
    public function timeClash(TripOrder $a, TripOrder $b): ?string
    {
        [$first, $second] = $this->role($a) <= $this->role($b) ? [$a, $b] : [$b, $a];
        [$name, $begins, $ends] = ["„{$second->legs->first()?->title}“", $second->starts_at, $second->ends_at];

        if ($this->role($first) === self::OUTWARD) {
            $leg = $first->legs->first();
            $there = $first->legs->last()->to_depot ? $leg->arrival_at : $first->ends_at;
            $known = $there ?? $first->starts_at;
            if ($begins !== null && $known !== null && $begins->lt($known)) {
                return "$name beginnt {$this->clock($begins)}, der Bus ".($there === null ? "fährt aber erst {$this->clock($known)} am Betriebshof ab." : "kommt aber erst {$this->clock($known)} am Ziel an.");
            }
            // Hin- und Rückfahrt in einem: Der Ausflug muss vor der Rückfahrt enden
            $leaves = $first->legs->last()->to_depot ? $first->legs->last()->return_at : null;
            $known = $leaves ?? ($first->legs->last()->to_depot ? $first->ends_at : null);
            if ($ends !== null && $known !== null && $ends->gt($known)) {
                return "$name endet {$this->clock($ends)}, ".($leaves === null ? "der Bus ist aber schon {$this->clock($known)} zurück am Betriebshof." : "die Rückfahrt beginnt aber schon {$this->clock($known)}.");
            }

            return null;
        }
        $name = "„{$first->legs->first()?->title}“";
        if ($this->role($first) === self::THERE && $this->role($second) === self::BACK) {
            return $first->ends_at !== null && $begins !== null && $first->ends_at->gt($begins) ? "$name endet {$this->clock($first->ends_at)}, die Rückfahrt beginnt aber schon {$this->clock($begins)}." : null;
        }

        return $first->hasTimes() && $second->hasTimes() && $first->starts_at->lt($ends) && $begins->lt($first->ends_at)
            ? "$name und „{$second->legs->first()?->title}“ überschneiden sich: {$this->span($first)} und {$this->span($second)}." : null;
    }

    private function clock(Carbon $moment): string
    {
        return $moment->copy()->setTimezone(TripAvailability::TIMEZONE)->format('\\a\\m d.m. \\u\\m H:i').' Uhr';
    }

    private function span(TripOrder $trip): string
    {
        $at = fn (Carbon $m, string $format) => $m->copy()->setTimezone(TripAvailability::TIMEZONE)->format($format);

        return $at($trip->starts_at, 'd.m. H:i').' bis '.$at($trip->ends_at, $at($trip->starts_at, 'd.m.') === $at($trip->ends_at, 'd.m.') ? 'H:i' : 'd.m. H:i').' Uhr';
    }

    /** Die nächste Fahrt, bis zu der der Bus am Ziel wartet. Eine Hin- und Rückfahrt in einem deckt die Tage dazwischen schon selbst ab. */
    public function next(TripOrder $order, ?Collection $trips = null): ?TripOrder
    {
        $stay = $this->stay($order, $trips);
        $self = $stay->firstWhere('id', $order->id);
        if ($stay->count() < 2 || $stay->first()->legs->last()?->to_depot || $self->legs->last()?->to_depot !== false) {
            return null;
        }

        return $stay->get($stay->search($self, true) + 1);
    }
}
