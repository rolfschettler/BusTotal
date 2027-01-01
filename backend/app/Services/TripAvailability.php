<?php

namespace App\Services;

use App\Models\DriverAbsence;
use App\Models\TripOrder;
use App\Models\TripOrderLeg;
use App\Models\VehicleBlock;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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
 * Bleibt der Bus am Ziel, sind er und seine Fahrer bis zur nächsten Fahrt des Einsatzes gebunden (TripOrder::$waitsFor).
 *
 * Kennen beide Fahrten Abfahrt und Rückkehr am Betriebshof, zählen die Uhrzeiten, sonst die Tage.
 */
class TripAvailability
{
    public const TIMEZONE = 'Europe/Berlin';

    /** So viele Minuten sollten zwischen Rückkehr und nächster Abfahrt liegen (Tanken, Reinigen, Fahrerwechsel). Annahme. */
    private const MIN_GAP = 30;

    /** Das Wichtigste zuerst: So zählt bei mehreren Fahrten die schlechteste Auskunft */
    private const STATES = ['blocked', 'absent', 'busy', 'tight', 'same_day'];

    public function __construct(private readonly SameBusTrips $sameBus) {}

    /** Fahrtaufträge, die den Zeitraum berühren und stattfinden, auch wenn der Bus darin nur am Ziel wartet. @return Collection<int, TripOrder> */
    public function trips(Carbon $from, Carbon $to): Collection
    {
        return TripOrder::whereNull('cancelled_at')->whereNotNull('date_from')
            ->where('date_from', '<=', $to->toDateString())
            ->where(fn ($w) => $w->whereRaw('COALESCE(date_to, date_from) >= ?', [$from->toDateString()])
                ->orWhereIn('id', $this->waiting($from)->where('o.date_from', '<=', $to->toDateString())->select('o.id')))
            ->orderBy('date_from')->orderByRaw('starts_at')->orderBy('id')->get()
            ->tap($this->link(...))->filter(fn (TripOrder $t) => ($t->waitsFor?->date_from ?? $t->date_from)->max($t->busyUntilDay())->toDateString() >= $from->toDateString())->values();
    }

    /** Fahrten, nach denen der Bus an diesem Tag oder später noch am Ziel wartet: Sie enden dort, und derselbe Bus fährt in der Reise später weiter. */
    private function waiting(Carbon $from): Builder
    {
        return DB::table('trip_orders as o')->whereNull('o.cancelled_at')->whereNotNull('o.journey_id')
            // Länger als ein Jahr steht kein Bus am Ziel; das hält die Suche klein
            ->where('o.date_from', '>=', $from->copy()->subYear()->toDateString())
            ->whereExists(fn ($q) => $q->from('trip_order_legs as l')->whereColumn('l.trip_order_id', 'o.id')->where('l.to_depot', false))
            ->whereExists(fn ($q) => $q->from('trip_orders as n')->whereColumn('n.journey_id', 'o.journey_id')->whereColumn('n.bus_no', 'o.bus_no')
                ->whereNull('n.cancelled_at')->where('n.date_from', '>=', $from->toDateString()));
    }

    /** Alle Fahrten, nach denen ab diesem Tag noch am Ziel gewartet wird. @return Collection<string, TripOrder> nach id */
    public function waitingTrips(Carbon $from): Collection
    {
        return TripOrder::whereIn('id', $this->waiting($from)->select('o.id'))->get()->tap($this->link(...))->filter(fn (TripOrder $t) => $t->waitsFor !== null)->keyBy('id');
    }

    /** Trägt ein, auf welche nächste Fahrt der Bus am Ziel wartet. Nur bei gleicher Einteilung: Sonst ist es nicht derselbe Bus. @param Collection<int, TripOrder> $trips */
    public function link(Collection $trips): void
    {
        $away = TripOrderLeg::whereIn('trip_order_id', $trips->whereNotNull('journey_id')->pluck('id'))->where('to_depot', false)->pluck('trip_order_id')->unique();
        if ($away->isEmpty()) {
            return;
        }
        $mine = $trips->whereIn('id', $away);
        $journeys = TripOrder::whereIn('journey_id', $mine->pluck('journey_id')->unique()->values())->whereNull('cancelled_at')->with('legs')->get()->toBase()->groupBy('journey_id');
        foreach ($mine as $trip) {
            $next = $this->sameBus->next($trip, $journeys[$trip->journey_id] ?? collect());
            $crew = $trip->only(TripOrder::CREW);
            $trip->waitsFor = $next !== null && array_filter($crew) !== [] && $crew === $next->only(TripOrder::CREW) ? $next : null;
        }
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
     * Wer ist nicht frei? Bleibt der Bus am Ziel, ist nur frei, wer in der ganzen Zeit frei ist, auch an den Tagen zwischen den Fahrten.
     *
     * @param  TripOrder  $planned  die Fahrt mit den Tagen und Zeiten, die gerade im Formular stehen
     * @return array{vehicles: array<string, array{state: string, text: string}>, drivers: array<string, array{state: string, text: string}>}
     */
    public function aroundStay(TripOrder $planned, ?TripOrder $saved): array
    {
        if ($saved === null) {
            return $this->around($planned);
        }
        $planned->waitsFor = $this->sameBus->next($saved);
        $found = $this->around($planned);
        foreach ($this->sameBus->others($saved) as $other) {
            $other->waitsFor = $this->sameBus->next($other);
            foreach ($this->around($other) as $kind => $hits) {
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
        $to = $order->busyUntilDay();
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
        $to = $order->busyUntilDay();

        return $absences->first(fn (DriverAbsence $a) => $a->driver_id === $driverId
            && $a->start_date->lte($to) && $a->end_date->gte($order->date_from));
    }

    /** @param Collection<int, VehicleBlock> $blocks */
    public function block(TripOrder $order, string $vehicleId, Collection $blocks): ?VehicleBlock
    {
        $to = $order->busyUntilDay();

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
        [$orderEnd, $tripEnd] = [$order->busyUntil(), $trip->busyUntil()];
        if ($order->starts_at !== null && $orderEnd !== null && $trip->starts_at !== null && $tripEnd !== null) {
            if ($order->starts_at->lt($tripEnd) && $trip->starts_at->lt($orderEnd)) {
                return ['state' => 'busy', 'trip' => $trip, 'minutes' => null];
            }
            $gap = (int) ($order->starts_at->gte($tripEnd) ? $tripEnd->diffInMinutes($order->starts_at) : $orderEnd->diffInMinutes($trip->starts_at));

            return $gap < self::MIN_GAP ? ['state' => 'tight', 'trip' => $trip, 'minutes' => $gap] : null;
        }
        if (! $this->overlaps($order, $trip)) {
            return null;
        }

        return ['state' => $this->onlySameDay($order, $trip) ? 'same_day' : 'busy', 'trip' => $trip, 'minutes' => null];
    }

    private function overlaps(TripOrder $a, TripOrder $b): bool
    {
        return $a->date_from->lte($b->busyUntilDay()) && $b->date_from->lte($a->busyUntilDay());
    }

    private function onlySameDay(TripOrder $a, TripOrder $b): bool
    {
        $oneDay = fn (TripOrder $t) => $t->busyUntilDay()->isSameDay($t->date_from);
        [$first, $second] = [$a->starts_at, $b->starts_at];

        return $oneDay($a) && $oneDay($b) && $first !== null && $second !== null && ! $first->equalTo($second);
    }

    /** „Salzburg am 12.05.2027 bis 14.05.2027“, mit bekannten Zeiten „Ulm am 12.05.2027 08:00 bis 10:30 Uhr“ */
    public function describe(TripOrder $trip): string
    {
        $waits = $trip->waitsFor === null ? '' : ", danach unterwegs bis {$trip->waitsFor->date_from->format('d.m.Y')}";
        [$from, $to] = [$trip->date_from->format('d.m.Y'), ($trip->date_to ?? $trip->date_from)->format('d.m.Y')];
        if ($trip->hasTimes()) {
            return "{$trip->title} am $from {$this->time($trip)} bis ".($from === $to ? '' : "$to ").$this->time($trip, $trip->ends_at).' Uhr'.$waits;
        }

        return "{$trip->title} am $from".($from === $to ? '' : " bis $to").$waits;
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
