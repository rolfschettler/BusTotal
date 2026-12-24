<?php

namespace App\Services;

use App\Enums\TripOrderStatus;
use App\Models\Driver;
use App\Models\DriverAbsence;
use App\Models\TripOrder;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Die Plantafel: wer in einem Zeitraum womit unterwegs ist und welche Fahrten noch einzuteilen sind. */
class TripBoard
{
    private const WITH = ['customer', 'vehicle', 'driver', 'driver2'];

    public function __construct(private readonly TripOrderService $orders, private readonly TripAvailability $availability) {}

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
        $pool = null;
        if ($withDrivers && $trips->isNotEmpty()) {
            $first = $trips->min('date_from');
            $last = $trips->map(fn (TripOrder $t) => $t->date_to ?? $t->date_from)->max();
            $pool = ['trips' => $this->availability->nearby($first, $last), 'absences' => $this->availability->absences($first, $last)];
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
            'trips' => $trips->concat($undated)->map(fn (TripOrder $t) => $this->trip($t, $withDrivers, $pool))->values(),
            // Offene Fahrten vor und nach dem Zeitraum gehen nicht vergessen: Anzahl und der nächstgelegene Tag
            'earlier' => ['count' => $earlier->count(), 'date' => $this->day($earlier->max('date_from'))],
            'later' => ['count' => $later->count(), 'date' => $this->day($later->min('date_from'))],
        ];
    }

    /** Noch einzuteilen. Auch ein ausgegebener Auftrag gehört dazu, wenn ihm Bus oder Fahrer wieder entzogen wurde. */
    private function open(): Builder
    {
        return $this->active()->where(fn ($q) => $q->where('status', TripOrderStatus::Entwurf->value)
            ->orWhere(fn ($q) => $q->where('status', TripOrderStatus::Ausgegeben->value)
                ->where(fn ($q) => $q->whereNull('external_company')->orWhere('external_company', ''))
                ->where(fn ($q) => $q->whereNull('vehicle_id')->orWhereNull('driver_id'))));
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

    /** @param array{trips: Collection, absences: Collection}|null $pool @return array<string, mixed> */
    private function trip(TripOrder $t, bool $withWarnings, ?array $pool): array
    {
        // Eine erledigte Fahrt lässt sich nicht mehr umplanen, Hinweise dazu wären nur Lärm
        $warnings = $withWarnings && $t->status !== TripOrderStatus::Erledigt ? $this->orders->warnings($t, $pool) : [];

        return [
            'id' => $t->id, 'number' => $t->number, 'title' => $t->title,
            'customer' => $t->customer?->display_name,
            'date_from' => $t->date_from?->toDateString(),
            'date_to' => ($t->date_to ?? $t->date_from)?->toDateString(),
            'time' => $this->availability->time($t),
            'time_to' => $this->availability->time($t, $t->depot_return_at),
            'times_missing' => ! $t->hasTimes(),
            'depot_departure_at' => $t->depot_departure_at?->toIso8601String(),
            'depot_return_at' => $t->depot_return_at?->toIso8601String(),
            'departure_at' => $t->departure_at?->toIso8601String(),
            'passengers' => $t->passengers,
            'vehicle_type_label' => $t->vehicle_type?->label(),
            'status' => $t->status->value, 'status_label' => $t->status->label(),
            'locked' => $t->status === TripOrderStatus::Erledigt || $t->billing_status === 'abgerechnet',
            'vehicle_id' => $t->vehicle_id, 'vehicle' => $t->vehicle?->display_name,
            'driver_id' => $t->driver_id, 'driver' => $t->driver?->display_name,
            'driver2_id' => $t->driver2_id, 'driver2' => $t->driver2?->display_name,
            'external_company' => $t->external_company,
            'warnings' => array_column($warnings, 'text'),
            // Terminkonflikte einzeln, damit die Tafel sie von abgelaufenen Fristen und anderen Hinweisen unterscheidet
            'conflicts' => collect($warnings)->filter(fn (array $w) => isset($w['state']))
                ->map(fn (array $w) => [
                    'field' => $w['field'], 'state' => $w['state'], 'day' => $w['day'], 'other' => $w['other'],
                    'who' => $w['field'] === 'vehicle' ? $t->vehicle->fleet_number : $t->{$w['field']}->display_name,
                ])->values()->all(),
        ];
    }
}
