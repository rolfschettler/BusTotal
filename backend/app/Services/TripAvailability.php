<?php

namespace App\Services;

use App\Models\DriverAbsence;
use App\Models\TripOrder;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Die eine Regel, ob ein Bus oder ein Fahrer in einem Zeitraum frei ist. Auswahllisten, Hinweise am Fahrtauftrag und Plantafel nutzen
 * dieselbe, damit sie nie Verschiedenes sagen. Das Ergebnis ist immer ein Hinweis, nie eine Sperre.
 *
 * - `absent`: der Fahrer hat Urlaub, ist krank oder in Schulung
 * - `busy`: ein anderer Fahrtauftrag überschneidet sich
 * - `tight`: die Fahrten liegen nacheinander, aber mit weniger als MIN_GAP Minuten dazwischen
 * - `same_day`: eine andere Fahrt am selben Tag, beide eintägig und mit verschiedener Abfahrtszeit, bei mindestens einer fehlt die
 *   Rückkehr. Ob die Zeit dazwischen reicht, weiß das Programm dann nicht.
 * - `away`: Bus oder Fahrer ist zwischen zwei Strecken einer anderen Reise am Ziel (Hinfahrt vorbei, Rückfahrt steht bevor)
 *
 * Kennen beide Fahrten Beginn und Ende mit Uhrzeit, zählen die Uhrzeiten, sonst die Tage.
 */
class TripAvailability
{
    public const TIMEZONE = 'Europe/Berlin';

    /** So viele Minuten sollten zwischen Rückkehr und nächster Abfahrt liegen (Tanken, Reinigen, Fahrerwechsel). Annahme. */
    private const MIN_GAP = 30;

    /** Fahrtaufträge, die den Zeitraum berühren und stattfinden. @return Collection<int, TripOrder> */
    public function trips(Carbon $from, Carbon $to): Collection
    {
        return TripOrder::whereNull('cancelled_at')->whereNotNull('date_from')
            ->where('date_from', '<=', $to->toDateString())
            ->whereRaw('COALESCE(date_to, date_from) >= ?', [$from->toDateString()])
            ->orderBy('date_from')->orderByRaw('COALESCE(depot_departure_at, departure_at)')->orderBy('id')->get();
    }

    /** Auch die Tage davor und danach: Eine Rückkehr um 23:50 Uhr ist knapp für eine Abfahrt nach Mitternacht. @return Collection<int, TripOrder> */
    public function nearby(Carbon $from, Carbon $to): Collection
    {
        return $this->trips($from->copy()->subDay(), $to->copy()->addDay());
    }

    /** So viele Tage dauert eine Reise höchstens, deren Hin- und Rückfahrt zusammengehören */
    private const MAX_STAY = 60;

    /** Alles, was zum Prüfen von Fahrten in diesem Zeitraum nötig ist. @return array{trips: Collection, absences: Collection, away: list<array<string, mixed>>} */
    public function pool(Carbon $from, Carbon $to): array
    {
        $away = $this->stays($from, $to);
        // Auch wer in den Standtagen dazwischen fehlt, kann die Reise nicht fahren
        $first = collect($away)->map(fn (array $s) => $this->lastDay($s['after']))->push($from)->min();
        $last = collect($away)->map(fn (array $s) => $s['before']->date_from)->push($to)->max();

        return ['trips' => $this->nearby($from, $to), 'absences' => $this->absences($first, $last), 'away' => $away];
    }

    /**
     * Zeiten, in denen ein Bus oder Fahrer zwischen zwei Strecken derselben Reise am Ziel bleibt.
     *
     * @return list<array{field: string, id: string, journey_id: string, title: string, after: TripOrder, before: TripOrder}>
     */
    public function stays(Carbon $from, Carbon $to): array
    {
        $legs = TripOrder::whereNull('cancelled_at')->whereNotNull('journey_section_id')->whereNotNull('date_from')
            ->where(fn ($q) => $q->whereNotNull('vehicle_id')->orWhereNotNull('driver_id'))
            ->whereBetween('date_from', [$from->copy()->subDays(self::MAX_STAY)->toDateString(), $to->copy()->addDays(self::MAX_STAY)->toDateString()])
            // Nur Reisen, in denen ein Bus am Ziel bleibt
            ->whereIn('journey_section_id', fn ($q) => $q->select('id')->from('journey_sections')->whereIn('journey_id', fn ($j) => $j->select('js.journey_id')
                ->from('trip_orders as t')->join('journey_sections as js', 'js.id', '=', 't.journey_section_id')->where('t.ends_at_depot', false)->whereNull('t.cancelled_at')))
            ->with('section.journey')->orderBy('date_from')->orderByRaw('COALESCE(depot_departure_at, departure_at)')->orderBy('id')->get()
            ->filter(fn (TripOrder $t) => $t->section?->journey !== null);

        $lines = [];
        foreach ($legs as $t) {
            foreach (array_filter(['vehicle' => [$t->vehicle_id], 'driver' => array_unique(array_filter([$t->driver_id, $t->driver2_id]))]) as $field => $ids) {
                foreach (array_filter($ids) as $id) {
                    $lines["$field|$id|{$t->section->journey_id}"][] = $t;
                }
            }
        }

        $stays = [];
        foreach ($lines as $key => $trips) {
            [$field, $id, $journeyId] = explode('|', $key);
            foreach (array_slice($trips, 1) as $i => $before) {
                $after = $trips[$i];
                if (! $after->ends_at_depot && ! $before->starts_at_depot && $this->lastDay($after)->lte($to) && $before->date_from->gte($from)) {
                    $stays[] = ['field' => $field, 'id' => $id, 'journey_id' => $journeyId, 'title' => $after->section->journey->title, 'after' => $after, 'before' => $before];
                }
            }
        }

        return $stays;
    }

    /** Reisen, bei denen ein Bus rund um diesen Zeitraum am Ziel bleiben könnte, auch wenn an den Tagen selbst keine Strecke liegt. @return list<string> */
    public function journeysAround(Carbon $from, Carbon $to): array
    {
        return TripOrder::from('trip_orders as t')->join('journey_sections as js', 'js.id', '=', 't.journey_section_id')
            ->whereNull('t.cancelled_at')->where('t.ends_at_depot', false)
            ->whereBetween('t.date_from', [$from->copy()->subDays(self::MAX_STAY)->toDateString(), $to->toDateString()])->distinct()->pluck('js.journey_id')->all();
    }

    private function lastDay(TripOrder $t): Carbon
    {
        return $t->date_to ?? $t->date_from;
    }

    /** Fehlt der Fahrer an den Tagen zwischen dieser und der nächsten Strecke der Reise? @param array{absences: Collection, away: list<array<string, mixed>>} $pool */
    public function absenceDuringStay(TripOrder $order, string $driverId, array $pool): ?DriverAbsence
    {
        foreach ($pool['away'] as $s) {
            if ($s['field'] === 'driver' && $s['id'] === $driverId && $s['after']->id === $order->id) {
                return $pool['absences']->first(fn (DriverAbsence $a) => $a->driver_id === $driverId
                    && $a->start_date->lt($s['before']->date_from) && $a->end_date->gt($this->lastDay($s['after'])));
            }
        }

        return null;
    }

    /**
     * Fahrten, die so nicht stattfinden können, weil Bus oder Fahrer dann am Ziel einer Reise steht oder der Fahrer dort abwesend wäre.
     *
     * @return list<string> Kennungen der Fahrtaufträge
     */
    public function stayClashes(Carbon $from, Carbon $to): array
    {
        $pool = $this->pool($from, $to);
        if ($pool['away'] === []) {
            return [];
        }
        $pool['trips']->loadMissing('section');
        $found = [];
        foreach ($pool['trips'] as $t) {
            foreach (array_filter(['vehicle' => [$t->vehicle_id], 'driver' => array_filter([$t->driver_id, $t->driver2_id])]) as $field => $ids) {
                foreach (array_filter($ids) as $id) {
                    if ($this->away($t, $field, $id, $pool['away']) || ($field === 'driver' && $this->absenceDuringStay($t, $id, $pool))) {
                        $found[$t->id] = true;
                    }
                }
            }
        }

        return array_keys($found);
    }

    /** Fällt die Fahrt in die Zeit am Ziel? Mit Uhrzeiten genau, sonst nach Tagen. @param array<string, mixed> $stay */
    private function within(TripOrder $order, array $stay): bool
    {
        [$after, $before] = [$stay['after'], $stay['before']];

        return ($order->hasTimes() && $after->hasTimes() ? $order->depot_return_at->gt($after->depot_return_at) : $this->lastDay($order)->gte($this->lastDay($after)))
            && ($order->hasTimes() && $before->hasTimes() ? $order->depot_departure_at->lt($before->depot_departure_at) : $order->date_from->lte($before->date_from));
    }

    /** @return Collection<int, DriverAbsence> */
    public function absences(Carbon $from, Carbon $to): Collection
    {
        return DriverAbsence::where('start_date', '<=', $to->toDateString())->where('end_date', '>=', $from->toDateString())
            ->orderBy('start_date')->get();
    }

    /**
     * Alle Busse und Fahrer, die im Zeitraum der Fahrt nicht einfach frei sind. Wer fehlt, ist frei.
     *
     * @param  TripOrder  $order  die geplante Fahrt (auch ungespeichert); ihre eigene Belegung zählt nicht
     * @param  list<string>  $own  weitere Fahrten, die mit ihr zusammen eingeteilt werden
     * @return array{vehicles: array<string, array{state: string, text: string}>, drivers: array<string, array{state: string, text: string}>}
     */
    public function around(TripOrder $order, array $own = []): array
    {
        if ($order->date_from === null) {
            return ['vehicles' => [], 'drivers' => []];
        }
        $to = $order->date_to ?? $order->date_from;
        $pool = $this->pool($order->date_from, $to);
        $pool['trips'] = $pool['trips']->whereNotIn('id', $own);
        [$trips, $absences] = [$pool['trips'], $pool['absences']];
        $stayIds = fn (string $field) => array_column(array_filter($pool['away'], fn (array $s) => $s['field'] === $field), 'id');

        $vehicles = [];
        foreach ($trips->pluck('vehicle_id')->merge($stayIds('vehicle'))->filter()->unique() as $id) {
            if ($hit = $this->vehicle($order, $id, $pool)) {
                $vehicles[$id] = ['state' => $hit['state'], 'text' => $this->short($hit)];
            }
        }
        $drivers = [];
        $ids = $trips->pluck('driver_id')->merge($trips->pluck('driver2_id'))->merge($absences->pluck('driver_id'))->merge($stayIds('driver'))->filter()->unique();
        foreach ($ids as $id) {
            $absence = $this->absence($order, $id, $absences);
            if ($absence !== null) {
                $drivers[$id] = ['state' => 'absent', 'text' => $this->describeAbsence($absence)];
            } elseif ($hit = $this->driver($order, $id, $pool)) {
                $drivers[$id] = ['state' => $hit['state'], 'text' => $this->short($hit)];
            }
        }

        return ['vehicles' => $vehicles, 'drivers' => $drivers];
    }

    /**
     * @param  array{trips: Collection, away: list<array<string, mixed>>}  $pool  aus pool()
     * @return array{state: string, trip?: TripOrder, minutes?: ?int, away?: array<string, mixed>}|null
     */
    public function vehicle(TripOrder $order, string $vehicleId, array $pool): ?array
    {
        return $this->conflict($order, $pool['trips'], fn (TripOrder $t) => $t->vehicle_id === $vehicleId) ?? $this->away($order, 'vehicle', $vehicleId, $pool['away']);
    }

    /** Auch als Fahrer 2 ist man eingesetzt. Parameter und Ergebnis wie vehicle(). */
    public function driver(TripOrder $order, string $driverId, array $pool): ?array
    {
        return $this->conflict($order, $pool['trips'], fn (TripOrder $t) => $t->driver_id === $driverId || $t->driver2_id === $driverId)
            ?? $this->away($order, 'driver', $driverId, $pool['away']);
    }

    /** @param list<array<string, mixed>> $stays @return array{state: string, away: array<string, mixed>}|null */
    private function away(TripOrder $order, string $field, string $id, array $stays): ?array
    {
        foreach ($stays as $stay) {
            if ($stay['field'] === $field && $stay['id'] === $id && $order->id !== $stay['after']->id && $order->id !== $stay['before']->id
                && $order->section?->journey_id !== $stay['journey_id'] && $this->within($order, $stay)) {
                return ['state' => 'away', 'away' => $stay];
            }
        }

        return null;
    }

    /** „mit der Reise „Dresden“ unterwegs (30.12.2026 bis 01.01.2027)“ @param array{away: array<string, mixed>} $hit */
    public function describeAway(array $hit): string
    {
        $s = $hit['away'];

        return "mit der Reise „{$s['title']}“ unterwegs ({$s['after']->date_from->format('d.m.Y')} bis {$this->lastDay($s['before'])->format('d.m.Y')})";
    }

    /** @param Collection<int, DriverAbsence> $absences */
    public function absence(TripOrder $order, string $driverId, Collection $absences): ?DriverAbsence
    {
        $to = $order->date_to ?? $order->date_from;

        return $absences->first(fn (DriverAbsence $a) => $a->driver_id === $driverId
            && $a->start_date->lte($to) && $a->end_date->gte($order->date_from));
    }

    /** Das Wichtigste zuerst: belegt, dann knapp, dann „am selben Tag“. @return array{state: string, trip: TripOrder, minutes: ?int}|null */
    private function conflict(TripOrder $order, Collection $trips, Closure $uses): ?array
    {
        $hints = [];
        foreach ($trips as $trip) {
            if ($trip->id === $order->id || ! $uses($trip)) {
                continue;
            }
            $hit = $this->compare($order, $trip);
            if (($hit['state'] ?? null) === 'busy') {
                return $hit;
            }
            if ($hit !== null) {
                $hints[$hit['state']] ??= $hit;
            }
        }

        return $hints['tight'] ?? $hints['same_day'] ?? null;
    }

    /** Können zwei Fahrten nicht vom selben Bus oder Fahrer gefahren werden? */
    public function isBusy(TripOrder $a, TripOrder $b): bool
    {
        return ($this->compare($a, $b)['state'] ?? null) === 'busy';
    }

    /** @return array{state: string, trip: TripOrder, minutes: ?int}|null */
    private function compare(TripOrder $order, TripOrder $trip): ?array
    {
        if ($order->hasTimes() && $trip->hasTimes()) {
            if ($order->depot_departure_at->lt($trip->depot_return_at) && $trip->depot_departure_at->lt($order->depot_return_at)) {
                return ['state' => 'busy', 'trip' => $trip, 'minutes' => null];
            }
            $gap = (int) ($order->depot_departure_at->gte($trip->depot_return_at)
                ? $trip->depot_return_at->diffInMinutes($order->depot_departure_at)
                : $order->depot_return_at->diffInMinutes($trip->depot_departure_at));

            return $gap < self::MIN_GAP ? ['state' => 'tight', 'trip' => $trip, 'minutes' => $gap] : null;
        }
        if (! $this->overlaps($order, $trip)) {
            return null;
        }

        return ['state' => $this->onlySameDay($order, $trip) ? 'same_day' : 'busy', 'trip' => $trip, 'minutes' => null];
    }

    private function overlaps(TripOrder $a, TripOrder $b): bool
    {
        return $a->date_from->lte($b->date_to ?? $b->date_from) && $b->date_from->lte($a->date_to ?? $a->date_from);
    }

    private function onlySameDay(TripOrder $a, TripOrder $b): bool
    {
        $oneDay = fn (TripOrder $t) => $t->date_to === null || $t->date_to->isSameDay($t->date_from);
        [$first, $second] = [$a->startsAt(), $b->startsAt()];

        return $oneDay($a) && $oneDay($b) && $first !== null && $second !== null && ! $first->equalTo($second);
    }

    /** „Salzburg am 12.05.2027 bis 14.05.2027“, mit bekannten Zeiten „Ulm am 12.05.2027 08:00 bis 10:30 Uhr“ */
    public function describe(TripOrder $trip): string
    {
        [$from, $to] = [$trip->date_from->format('d.m.Y'), ($trip->date_to ?? $trip->date_from)->format('d.m.Y')];
        if ($trip->hasTimes()) {
            return "{$trip->title} am $from {$this->time($trip)} bis ".($from === $to ? '' : "$to ").$this->time($trip, $trip->depot_return_at).' Uhr';
        }

        return "{$trip->title} am $from".($from === $to ? '' : " bis $to");
    }

    /** „nur 15 Minuten Abstand zu Ulm am …“ @param array{state: string, trip: TripOrder, minutes: ?int} $hit */
    public function describeGap(array $hit): string
    {
        return ($hit['minutes'] === 0 ? 'keinen Abstand' : 'nur '.$hit['minutes'].($hit['minutes'] === 1 ? ' Minute' : ' Minuten').' Abstand')." zu {$this->describe($hit['trip'])}";
    }

    public function describeAbsence(DriverAbsence $a): string
    {
        return "{$a->type->label()} {$a->start_date->format('d.m.Y')} bis {$a->end_date->format('d.m.Y')}";
    }

    /** Uhrzeit in deutscher Zeit; ohne Angabe die des Beginns */
    public function time(TripOrder $trip, ?Carbon $moment = null): ?string
    {
        $moment = func_num_args() > 1 ? $moment : $trip->startsAt();

        return $moment?->copy()->setTimezone(self::TIMEZONE)->format('H:i');
    }

    /** @param array<string, mixed> $hit */
    private function short(array $hit): string
    {
        return match ($hit['state']) {
            'tight' => $this->describeGap($hit),
            'away' => $this->describeAway($hit),
            'same_day' => "am selben Tag auch um {$this->time($hit['trip'])}: {$hit['trip']->title}",
            default => $this->describe($hit['trip']),
        };
    }
}
