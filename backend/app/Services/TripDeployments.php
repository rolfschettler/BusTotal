<?php

namespace App\Services;

use App\Enums\TripOrderStatus;
use App\Models\JourneySection;
use App\Models\TripOrder;
use Closure;
use Illuminate\Support\Collection;

/**
 * Welche Fahrtaufträge einer Reise zusammen eingeteilt werden. Drei Begriffe, vom größten zum kleinsten:
 *
 * - `line`: alle Strecken desselben Busses in einer Reise („Reisebus 1“), in Fahrtreihenfolge
 * - `chain`: die Strecken davon, zwischen denen der Bus am Ziel bleibt. Fährt er dazwischen nach Hause, beginnt eine neue Kette
 * - `unit`: die aufeinanderfolgenden Strecken einer Kette mit demselben Bus und denselben Fahrern. Das ist ein Eintrag der Plantafel
 *
 * Nichts davon wird gespeichert, es ergibt sich aus `starts_at_depot`, `ends_at_depot` und der Einteilung. Eine Fahrt ohne Reise und eine Reise mit
 * nur einer Strecke sind überall eine Gruppe mit einem Auftrag.
 */
class TripDeployments
{
    /** Diese Felder gelten für alle gemeinsam eingeteilten Strecken; Zeiten, Personen und Hinweise hat jede Strecke für sich */
    public const ASSIGNMENT = ['vehicle_id', 'external_company', 'external_plate', 'driver_id', 'driver2_id'];

    /** @return Collection<int, TripOrder> */
    public function line(TripOrder $order): Collection
    {
        $journeyId = $order->journey_section_id === null || $order->isCancelled() ? null : JourneySection::whereKey($order->journey_section_id)->value('journey_id');

        return $journeyId === null ? collect([$order]) : $this->lines([$journeyId])->first(fn (Collection $l) => $l->contains('id', $order->id)) ?? collect([$order]);
    }

    /** @return Collection<int, TripOrder> */
    public function chain(TripOrder $order): Collection
    {
        return $this->pick($this->split($this->line($order), $this->stays(...)), $order);
    }

    /** @return Collection<int, TripOrder> */
    public function unit(TripOrder $order): Collection
    {
        return $this->pick($this->units($this->line($order)), $order);
    }

    /**
     * Die Busse mehrerer Reisen, je Bus seine Strecken in Fahrtreihenfolge. Abgesagte Aufträge zählen nicht.
     *
     * @param  list<string>  $journeyIds
     * @return Collection<string, Collection<int, TripOrder>>
     */
    public function lines(array $journeyIds): Collection
    {
        if ($journeyIds === []) {
            return collect();
        }

        return TripOrder::whereNull('cancelled_at')->whereIn('journey_section_id', JourneySection::whereIn('journey_id', $journeyIds)->select('id'))
            ->with(['section.journey', 'customer', 'vehicle', 'driver', 'driver2'])->get()
            ->groupBy(fn (TripOrder $t) => "{$t->section->journey_id}|{$t->vehicle_type?->value}|{$t->bus_no}")
            ->map(fn (Collection $legs) => $this->sort($legs));
    }

    /** @param Collection<int, TripOrder> $line @return list<Collection<int, TripOrder>> */
    public function units(Collection $line): array
    {
        return $this->split($line, fn (TripOrder $a, TripOrder $b) => $this->stays($a, $b) && $this->sameAssignment($a, $b));
    }

    /** Bleibt der Bus zwischen diesen beiden aufeinanderfolgenden Strecken am Ziel? */
    public function stays(TripOrder $a, TripOrder $b): bool
    {
        return ! $a->ends_at_depot && ! $b->starts_at_depot;
    }

    /** Rückerfasste und abgerechnete Strecken werden nicht mehr umgeplant */
    public function isLocked(TripOrder $order): bool
    {
        return $order->status === TripOrderStatus::Erledigt || $order->billing_status === 'abgerechnet';
    }

    /**
     * Der ganze Zeitraum mehrerer Strecken als eine (ungespeicherte) Fahrt, auch mit den Standtagen: So wird geprüft, wer für alles frei ist.
     *
     * @param  Collection<int, TripOrder>  $legs
     */
    public function span(Collection $legs): ?TripOrder
    {
        $dated = $legs->filter(fn (TripOrder $t) => $t->date_from !== null);
        if ($dated->isEmpty()) {
            return null;
        }
        $first = $dated->sortBy(fn (TripOrder $t) => $t->date_from->toDateString().$t->startsAt()?->toIso8601String())->first();
        $last = $dated->sortBy(fn (TripOrder $t) => ($t->date_to ?? $t->date_from)->toDateString().$t->depot_return_at?->toIso8601String())->last();

        return (new TripOrder)->forceFill([
            'id' => $first->id, 'journey_section_id' => $first->journey_section_id,
            'date_from' => $first->date_from, 'date_to' => $last->date_to ?? $last->date_from,
            'departure_at' => $first->departure_at, 'depot_departure_at' => $first->depot_departure_at, 'depot_return_at' => $last->depot_return_at,
        ]);
    }

    /**
     * Die Strecken eines Busses für die Anzeige; null, wenn es nur eine ist.
     *
     * @param  Collection<int, TripOrder>  $line
     * @return list<array<string, mixed>>|null
     */
    public function describe(Collection $line, TripOrder $order): ?array
    {
        if ($line->count() < 2) {
            return null;
        }
        $line = $line->values();
        $chain = $this->pick($this->split($line, $this->stays(...)), $order)->pluck('id');

        return $line->map(function (TripOrder $t, int $i) use ($line, $chain) {
            $next = $line->get($i + 1);

            return [
                'id' => $t->id, 'kind_label' => $t->section->kind->label(), 'title' => $t->title,
                'date_from' => $t->date_from?->toDateString(), 'date_to' => ($t->date_to ?? $t->date_from)?->toDateString(),
                'vehicle' => $t->vehicle?->display_name ?? $t->external_company, 'driver' => $t->driver?->display_name, 'driver2' => $t->driver2?->display_name,
                'status' => $t->status->value, 'locked' => $this->isLocked($t),
                // Gehört zur selben Einteilung wie der gezeigte Auftrag
                'in_chain' => $chain->contains($t->id),
                // Was der Bus bis zur nächsten Strecke macht; null nach der letzten
                'stays_after' => $next === null ? null : $this->stays($t, $next),
                'stay_editable' => $next !== null && ! $t->isIssued() && ! $next->isIssued() && ! $this->isLocked($t) && ! $this->isLocked($next),
            ];
        })->all();
    }

    private function sameAssignment(TripOrder $a, TripOrder $b): bool
    {
        foreach (['vehicle_id', 'external_company', 'driver_id', 'driver2_id'] as $field) {
            if (($a->{$field} ?: null) !== ($b->{$field} ?: null)) {
                return false;
            }
        }

        return true;
    }

    /** @param list<Collection<int, TripOrder>> $groups @return Collection<int, TripOrder> */
    private function pick(array $groups, TripOrder $order): Collection
    {
        return collect($groups)->first(fn (Collection $g) => $g->contains('id', $order->id)) ?? collect([$order]);
    }

    /** @return list<Collection<int, TripOrder>> */
    private function split(Collection $line, Closure $together): array
    {
        $groups = [];
        $previous = null;
        foreach ($line as $leg) {
            if ($previous !== null && $together($previous, $leg)) {
                $groups[count($groups) - 1]->push($leg);
            } else {
                $groups[] = collect([$leg]);
            }
            $previous = $leg;
        }

        return $groups;
    }

    /** Nach Datum und Uhrzeit. Eine Strecke ohne Datum steht dort, wo sie in der Reise steht. */
    private function sort(Collection $legs): Collection
    {
        $day = '';
        $keys = [];
        foreach ($legs->sortBy(fn (TripOrder $t) => $t->section->position) as $t) {
            $keys[$t->id] = $day = $t->date_from?->toDateString() ?? $day;
        }

        return $legs->sort(fn (TripOrder $a, TripOrder $b) => ($keys[$a->id] <=> $keys[$b->id])
            ?: ($a->startsAt() && $b->startsAt() ? $a->startsAt() <=> $b->startsAt() : 0)
            ?: ($a->section->position <=> $b->section->position))->values();
    }
}
