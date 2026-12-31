<?php

namespace App\Services;

use App\Models\DriverAbsence;
use App\Models\TripOrder;
use App\Models\VehicleBlock;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Die eine Regel, ob ein Bus oder ein Fahrer in einem Zeitraum frei ist. Auswahllisten, Hinweise am Fahrtauftrag und Plantafel nutzen
 * dieselbe, damit sie nie Verschiedenes sagen. Das Ergebnis ist immer ein Hinweis, nie eine Sperre.
 *
 * - `absent`: der Fahrer hat Urlaub, ist krank oder in Schulung
 * - `blocked`: der Bus ist gesperrt, zum Beispiel für die Werkstatt
 * - `busy`: ein anderer Fahrtauftrag überschneidet sich
 * - `tight`: die Fahrten liegen nacheinander, aber mit weniger als MIN_GAP Minuten dazwischen
 * - `same_day`: eine andere Fahrt am selben Tag, beide eintägig und mit verschiedener Abfahrtszeit, bei mindestens einer fehlt die
 *   Rückkehr. Ob die Zeit dazwischen reicht, weiß das Programm dann nicht.
 *
 * Kennen beide Fahrten Abfahrt und Rückkehr am Betriebshof, zählen die Uhrzeiten, sonst die Tage.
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
            ->orderBy('date_from')->orderByRaw('starts_at')->orderBy('id')->get();
    }

    /** Auch die Tage davor und danach: Eine Rückkehr um 23:50 Uhr ist knapp für eine Abfahrt nach Mitternacht. @return Collection<int, TripOrder> */
    public function nearby(Carbon $from, Carbon $to): Collection
    {
        return $this->trips($from->copy()->subDay(), $to->copy()->addDay());
    }

    /** @return Collection<int, DriverAbsence> */
    public function absences(Carbon $from, Carbon $to): Collection
    {
        return DriverAbsence::where('start_date', '<=', $to->toDateString())->where('end_date', '>=', $from->toDateString())
            ->orderBy('start_date')->get();
    }

    /** @return Collection<int, VehicleBlock> */
    public function blocks(Carbon $from, Carbon $to): Collection
    {
        return VehicleBlock::where('start_date', '<=', $to->toDateString())->where('end_date', '>=', $from->toDateString())
            ->orderBy('start_date')->get();
    }

    /** Alles, was zum Prüfen dieses Zeitraums nötig ist. @return array{trips: Collection, absences: Collection, blocks: Collection} */
    public function pool(Carbon $from, Carbon $to): array
    {
        return ['trips' => $this->nearby($from, $to), 'absences' => $this->absences($from, $to), 'blocks' => $this->blocks($from, $to)];
    }

    /**
     * Alle Busse und Fahrer, die im Zeitraum der Fahrt nicht einfach frei sind. Wer fehlt, ist frei.
     *
     * @param  TripOrder  $order  die geplante Fahrt (auch ungespeichert); ihre eigene Belegung zählt nicht
     * @return array{vehicles: array<string, array{state: string, text: string}>, drivers: array<string, array{state: string, text: string}>}
     */
    public function around(TripOrder $order): array
    {
        if ($order->date_from === null) {
            return ['vehicles' => [], 'drivers' => []];
        }
        $to = $order->date_to ?? $order->date_from;
        ['trips' => $trips, 'absences' => $absences, 'blocks' => $blocks] = $this->pool($order->date_from, $to);

        $vehicles = [];
        foreach ($trips->pluck('vehicle_id')->merge($blocks->pluck('vehicle_id'))->filter()->unique() as $id) {
            if ($block = $this->block($order, $id, $blocks)) {
                $vehicles[$id] = ['state' => 'blocked', 'text' => $this->describeAbsence($block)];
            } elseif ($hit = $this->vehicle($order, $id, $trips)) {
                $vehicles[$id] = ['state' => $hit['state'], 'text' => $this->short($hit)];
            }
        }
        $drivers = [];
        $ids = $trips->pluck('driver_id')->merge($trips->pluck('driver2_id'))->merge($absences->pluck('driver_id'))->filter()->unique();
        foreach ($ids as $id) {
            $absence = $this->absence($order, $id, $absences);
            if ($absence !== null) {
                $drivers[$id] = ['state' => 'absent', 'text' => $this->describeAbsence($absence)];
            } elseif ($hit = $this->driver($order, $id, $trips)) {
                $drivers[$id] = ['state' => $hit['state'], 'text' => $this->short($hit)];
            }
        }

        return ['vehicles' => $vehicles, 'drivers' => $drivers];
    }

    /** @param Collection<int, TripOrder> $trips @return array{state: string, trip: TripOrder, minutes: ?int}|null */
    public function vehicle(TripOrder $order, string $vehicleId, Collection $trips): ?array
    {
        return $this->conflict($order, $trips, fn (TripOrder $t) => $t->vehicle_id === $vehicleId);
    }

    /** Auch als Fahrer 2 ist man eingesetzt. @param Collection<int, TripOrder> $trips @return array{state: string, trip: TripOrder, minutes: ?int}|null */
    public function driver(TripOrder $order, string $driverId, Collection $trips): ?array
    {
        return $this->conflict($order, $trips, fn (TripOrder $t) => $t->driver_id === $driverId || $t->driver2_id === $driverId);
    }

    /** @param Collection<int, DriverAbsence> $absences */
    public function absence(TripOrder $order, string $driverId, Collection $absences): ?DriverAbsence
    {
        $to = $order->date_to ?? $order->date_from;

        return $absences->first(fn (DriverAbsence $a) => $a->driver_id === $driverId
            && $a->start_date->lte($to) && $a->end_date->gte($order->date_from));
    }

    /** @param Collection<int, VehicleBlock> $blocks */
    public function block(TripOrder $order, string $vehicleId, Collection $blocks): ?VehicleBlock
    {
        $to = $order->date_to ?? $order->date_from;

        return $blocks->first(fn (VehicleBlock $b) => $b->vehicle_id === $vehicleId
            && $b->start_date->lte($to) && $b->end_date->gte($order->date_from));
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
        // Zwei abgetrennte Teile derselben Reise mit demselben Bus gehören zusammen und stehen sich nicht im Weg
        if ($order->journey_id !== null && $order->journey_id === $trip->journey_id && $order->vehicle_type === $trip->vehicle_type && $order->bus_no === $trip->bus_no) {
            return null;
        }
        if ($order->hasTimes() && $trip->hasTimes()) {
            if ($order->starts_at->lt($trip->ends_at) && $trip->starts_at->lt($order->ends_at)) {
                return ['state' => 'busy', 'trip' => $trip, 'minutes' => null];
            }
            $gap = (int) ($order->starts_at->gte($trip->ends_at)
                ? $trip->ends_at->diffInMinutes($order->starts_at)
                : $order->ends_at->diffInMinutes($trip->starts_at));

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
        [$first, $second] = [$a->starts_at, $b->starts_at];

        return $oneDay($a) && $oneDay($b) && $first !== null && $second !== null && ! $first->equalTo($second);
    }

    /** „Salzburg am 12.05.2027 bis 14.05.2027“, mit bekannten Zeiten „Ulm am 12.05.2027 08:00 bis 10:30 Uhr“ */
    public function describe(TripOrder $trip): string
    {
        [$from, $to] = [$trip->date_from->format('d.m.Y'), ($trip->date_to ?? $trip->date_from)->format('d.m.Y')];
        if ($trip->hasTimes()) {
            return "{$trip->title} am $from {$this->time($trip)} bis ".($from === $to ? '' : "$to ").$this->time($trip, $trip->ends_at).' Uhr';
        }

        return "{$trip->title} am $from".($from === $to ? '' : " bis $to");
    }

    /** „nur 15 Minuten Abstand zu Ulm am …“ @param array{state: string, trip: TripOrder, minutes: ?int} $hit */
    public function describeGap(array $hit): string
    {
        return ($hit['minutes'] === 0 ? 'keinen Abstand' : 'nur '.$hit['minutes'].($hit['minutes'] === 1 ? ' Minute' : ' Minuten').' Abstand')." zu {$this->describe($hit['trip'])}";
    }

    public function describeAbsence(DriverAbsence|VehicleBlock $a): string
    {
        return "{$a->type->label()} {$a->start_date->format('d.m.Y')} bis {$a->end_date->format('d.m.Y')}";
    }

    /** Uhrzeit in deutscher Zeit; ohne Angabe die des Beginns */
    public function time(TripOrder $trip, ?Carbon $moment = null): ?string
    {
        $moment = func_num_args() > 1 ? $moment : $trip->starts_at;

        return $moment?->copy()->setTimezone(self::TIMEZONE)->format('H:i');
    }

    /** @param array{state: string, trip: TripOrder, minutes: ?int} $hit */
    private function short(array $hit): string
    {
        return match ($hit['state']) {
            'tight' => $this->describeGap($hit),
            'same_day' => "am selben Tag auch um {$this->time($hit['trip'])}: {$hit['trip']->title}",
            default => $this->describe($hit['trip']),
        };
    }
}
