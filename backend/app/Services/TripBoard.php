<?php

namespace App\Services;

use App\Enums\TripOrderStatus;
use App\Models\Driver;
use App\Models\DriverAbsence;
use App\Models\TripOrder;
use App\Models\TripOrderLeg;
use App\Models\Vehicle;
use App\Models\VehicleBlock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Die Plantafel: wer in einem Zeitraum womit unterwegs ist und welche Fahrten noch einzuteilen sind. */
class TripBoard
{
    private const WITH = ['customer', 'vehicle', 'driver', 'driver2', 'legs.section'];

    public function __construct(private readonly TripOrderService $orders, private readonly TripAvailability $availability, private readonly SameBusTrips $sameBus) {}

    /**
     * @param  bool  $withDrivers  Fahrer, Abwesenheiten und Hinweise sind Personendaten: nur für Administrator und Disponent
     * @return array<string, mixed>
     */
    public function build(Carbon $from, int $days, bool $withDrivers): array
    {
        $to = $from->copy()->addDays($days - 1);
        $trips = $this->availability->trips($from, $to)->load(self::WITH);
        // Ohne Datum steht eine Fahrt auf keinem Tag der Tafel: Sie bleibt in der Liste, auch wenn Bus und Fahrer schon feststehen
        $undated = $this->active()->where('status', '!=', TripOrderStatus::Erledigt->value)->whereNull('date_from')->with(self::WITH)->orderBy('created_at')->orderBy('id')->get();
        $absences = $withDrivers ? $this->availability->absences($from, $to) : collect();

        // Hinweise einmal für alle rechnen: Fahrten ragen über den Rand der Tafel hinaus, deshalb reicht der Vorrat bis zu ihren Enden
        $journeys = $withDrivers ? $this->orders->journeyTrips($trips->concat($undated)->pluck('journey_id')) : collect();
        $pool = null;
        if ($withDrivers && $trips->isNotEmpty()) {
            $first = $trips->min('date_from');
            $last = $trips->map(fn (TripOrder $t) => $t->busyUntilDay())->max();
            $pool = $this->availability->pool($first, $last) + ['journeys' => $journeys];
        }

        $later = $this->open()->where('date_from', '>', $to->toDateString());
        $earlier = $this->open()->whereRaw('COALESCE(date_to, date_from) < ?', [$from->toDateString()]);

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'vehicles' => $this->vehicles($trips),
            'drivers' => $withDrivers ? $this->drivers($trips) : null,
            'absences' => $absences->map(fn (DriverAbsence $a) => [
                'driver_id' => $a->driver_id, 'label' => $a->type->label(),
                'start_date' => $a->start_date->toDateString(), 'end_date' => $a->end_date->toDateString(),
            ])->values(),
            // Werkstatt und andere Sperren der Busse: keine Personendaten, auch die Buchhaltung sieht sie
            'blocks' => $this->availability->blocks($from, $to)->map(fn (VehicleBlock $b) => [
                'vehicle_id' => $b->vehicle_id, 'label' => $b->type->label(),
                'start_date' => $b->start_date->toDateString(), 'end_date' => $b->end_date->toDateString(),
            ])->values(),
            'trips' => $trips->concat($undated)->map(fn (TripOrder $t) => $this->trip($t, $withDrivers, $pool) + [
                // Bleibt der Bus am Ziel, gelten Bus und Fahrer für alle Fahrten des Einsatzes
                'stay' => $withDrivers ? $this->sameBus->summary($t, $journeys[$t->journey_id ?? ''] ?? collect()) : null,
            ])->values(),
            // Offene Fahrten vor und nach dem Zeitraum gehen nicht vergessen: Anzahl und der nächstgelegene Tag
            'earlier' => ['count' => $earlier->count(), 'date' => $this->day($earlier->max('date_from'))],
            'later' => ['count' => $later->count(), 'date' => $this->day($later->min('date_from'))],
        ];
    }

    /** Noch einzuteilen: Bus oder Fahrer fehlt, egal wie weit der Auftrag ist. Fehlende Uhrzeiten stehen im Balken. */
    private function open(): Builder
    {
        return $this->active()->where('status', '!=', TripOrderStatus::Erledigt->value)
            ->where(fn ($q) => $q->whereNull('external_company')->orWhere('external_company', ''))
            ->where(fn ($q) => $q->whereNull('vehicle_id')->orWhereNull('driver_id'));
    }

    private function active(): Builder
    {
        return TripOrder::whereNull('cancelled_at')->where('billing_status', '!=', 'abgerechnet');
    }

    private function day(?string $date): ?string
    {
        return $date === null ? null : Carbon::parse($date)->toDateString();
    }

    /** Aktive Fahrzeuge und archivierte, die im Zeitraum noch eingeteilt sind: Eine Fahrt darf nie unsichtbar werden. */
    private function vehicles(Collection $trips): Collection
    {
        $used = $trips->pluck('vehicle_id')->filter()->unique()->all();

        return Vehicle::withTrashed()->where(fn ($q) => $q->whereNull('deleted_at')->orWhereIn('id', $used))->orderBy('fleet_number')->get()
            ->map(fn (Vehicle $v) => [
                'id' => $v->id, 'name' => $v->display_name, 'archived' => $v->trashed(),
                'detail' => implode(', ', array_filter([$v->type?->label(), $v->seats ? "{$v->seats} Plätze" : null])),
            ])->values();
    }

    private function drivers(Collection $trips): Collection
    {
        $used = $trips->pluck('driver_id')->merge($trips->pluck('driver2_id'))->filter()->unique()->all();

        return Driver::withTrashed()->where(fn ($q) => $q->whereNull('deleted_at')->orWhereIn('id', $used))
            ->orderBy('last_name')->orderBy('first_name')->get()
            ->map(fn (Driver $d) => [
                'id' => $d->id, 'name' => $d->display_name, 'archived' => $d->trashed(),
                'detail' => implode(', ', (array) $d->license_classes),
            ])->values();
    }

    /** @param array{trips: Collection, absences: Collection, blocks: Collection, journeys: Collection}|null $pool @return array<string, mixed> */
    private function trip(TripOrder $t, bool $withWarnings, ?array $pool): array
    {
        $warnings = $withWarnings ? $this->orders->warnings($t, $pool) : [];
        // Eine erledigte Fahrt lässt sich nicht mehr umplanen, Hinweise dazu wären nur Lärm. Ausnahme: Die Sperre des Busses lässt sich berichtigen.
        if ($t->status === TripOrderStatus::Erledigt) {
            $warnings = array_values(array_filter($warnings, fn (array $w) => $w['code'] === 'vehicle_blocked'));
        }

        return [
            'id' => $t->id, 'number' => $t->number, 'title' => $t->title,
            'customer' => $t->customer?->display_name,
            'date_from' => $t->date_from?->toDateString(),
            'date_to' => ($t->date_to ?? $t->date_from)?->toDateString(),
            'time' => $this->availability->time($t),
            'time_to' => $this->availability->time($t, $t->ends_at),
            // Der Bus wartet danach am Ziel: bis zu diesem Beginn der nächsten Fahrt
            'waits' => $t->waitsFor === null ? null : ['date' => $t->waitsFor->date_from->toDateString(), 'time' => $this->availability->time($t->waitsFor)],
            'destination' => $t->destinationText(),
            'destination_missing' => $t->missing()['destination'] !== [],
            'times_missing' => $t->missing()['times'] !== [],
            // Tage ohne Strecke dazwischen sind Standtage am Ziel
            'legs' => $t->legs->map(fn (TripOrderLeg $l) => [
                'id' => $l->id, 'title' => $l->title, 'labels' => $l->labels(),
                'time' => $this->availability->time($t, $l->starts_at), 'time_to' => $this->availability->time($t, $l->ends_at),
                'date_from' => $l->date_from?->toDateString(), 'date_to' => ($l->date_to ?? $l->date_from)?->toDateString(),
            ])->all(),
            'starts_at' => $t->starts_at?->toIso8601String(),
            'ends_at' => $t->ends_at?->toIso8601String(),
            'passengers' => $t->passengers,
            'vehicle_type_label' => $t->vehicle_type?->label(),
            'status' => $t->status->value, 'status_label' => $t->status->label(),
            'locked' => $t->status === TripOrderStatus::Erledigt || $t->billing_status === 'abgerechnet',
            'vehicle_id' => $t->vehicle_id, 'vehicle' => $t->vehicle?->display_name,
            'driver_id' => $t->driver_id, 'driver' => $t->driver?->display_name,
            'driver2_id' => $t->driver2_id, 'driver2' => $t->driver2?->display_name,
            'external_company' => $t->external_company,
            'warnings' => [
                ...array_column($warnings, 'text'),
                ...($withWarnings && $t->changed_at !== null && $t->status === TripOrderStatus::Ausgegeben ? [TripAttention::CHANGED.'.'] : []),
            ],
            // Terminkonflikte einzeln, damit die Tafel sie von abgelaufenen Fristen und anderen Hinweisen unterscheidet
            'conflicts' => collect($warnings)->filter(fn (array $w) => isset($w['state']))
                ->map(fn (array $w) => [
                    'field' => $w['field'], 'state' => $w['state'], 'day' => $w['day'], 'other' => $w['other'],
                    'who' => $w['field'] === 'vehicle' ? $t->vehicle->fleet_number : $t->{$w['field']}->display_name,
                ])->values()->all(),
        ];
    }
}
