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

/**
 * Die Plantafel: wer in einem Zeitraum womit unterwegs ist und welche Fahrten noch einzuteilen sind. Strecken einer Reise, die derselbe Bus mit denselben
 * Fahrern am Stück fährt, sind ein Eintrag (TripDeployments::units); jede andere Fahrt ist ein Eintrag für sich.
 */
class TripBoard
{
    private const WITH = ['customer', 'vehicle', 'driver', 'driver2'];

    public function __construct(private readonly TripOrderService $orders, private readonly TripAvailability $availability, private readonly TripDeployments $deployments) {}

    /**
     * @param  bool  $withDrivers  Fahrer, Abwesenheiten und Hinweise sind Personendaten: nur für Administrator und Disponent
     * @return array<string, mixed>
     */
    public function build(Carbon $from, int $days, bool $withDrivers): array
    {
        $to = $from->copy()->addDays($days - 1);
        $dated = $this->availability->trips($from, $to)->load([...self::WITH, 'section']);
        [$units, $lines] = $this->units($dated, $from, $to);
        $trips = $units->flatten(1);
        // Ohne Datum steht eine Fahrt auf keinem Tag der Tafel: Sie bleibt in der Liste, auch wenn Bus und Fahrer schon feststehen
        $undated = $this->active()->where('status', '!=', TripOrderStatus::Erledigt->value)->whereNull('date_from')->with(self::WITH)->orderBy('created_at')->orderBy('id')->get();
        $absences = $withDrivers ? $this->availability->absences($from, $to) : collect();

        // Hinweise einmal für alle rechnen: Fahrten ragen über den Rand der Tafel hinaus, deshalb reicht der Vorrat bis zu ihren Enden
        $pool = null;
        if ($withDrivers && $trips->isNotEmpty()) {
            $first = $trips->min('date_from');
            $last = $trips->map(fn (TripOrder $t) => $t->date_to ?? $t->date_from)->max();
            $pool = $this->availability->pool($first, $last);
        }

        // Strecken, die schon mit einem gezeigten Eintrag eingeteilt werden, zählen nicht noch einmal
        $shown = $trips->pluck('id')->all();
        $later = $this->open()->whereNotIn('id', $shown)->where('date_from', '>', $to->toDateString());
        $earlier = $this->open()->whereNotIn('id', $shown)->whereRaw('COALESCE(date_to, date_from) < ?', [$from->toDateString()]);

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'vehicles' => $this->vehicles($trips),
            'drivers' => $withDrivers ? $this->drivers($trips) : null,
            'absences' => $absences->map(fn (DriverAbsence $a) => [
                'driver_id' => $a->driver_id, 'label' => $a->type->label(),
                'start_date' => $a->start_date->toDateString(), 'end_date' => $a->end_date->toDateString(),
            ])->values(),
            'away' => $this->away($from, $to, $withDrivers, $units),
            'trips' => $units->map(fn (Collection $legs) => $this->unit($legs, $lines, $withDrivers, $pool))
                ->concat($undated->map(fn (TripOrder $t) => $this->trip($t, $withDrivers, $pool) + ['legs' => [], 'line' => null, 'needs_reason' => false]))->values(),
            // Offene Fahrten vor und nach dem Zeitraum gehen nicht vergessen: Anzahl und der nächstgelegene Tag
            'earlier' => ['count' => $earlier->count(), 'date' => $this->day($earlier->max('date_from'))],
            'later' => ['count' => $later->count(), 'date' => $this->day($later->min('date_from'))],
        ];
    }

    /**
     * Die Einträge des Zeitraums, früheste zuerst. Strecken außerhalb gehören dazu, wenn ihr Eintrag hineinragt: Sonst fehlte im Januar der Bus, der von
     * Dezember bis Februar am Ziel steht.
     *
     * @param  Collection<int, TripOrder>  $dated
     * @return array{Collection<int, Collection<int, TripOrder>>, Collection<string, Collection<int, TripOrder>>} Einträge, Busse der Reisen
     */
    private function units(Collection $dated, Carbon $from, Carbon $to): array
    {
        $dated = $dated->toBase();
        $around = $this->availability->journeysAround($from, $to);
        $lines = $this->deployments->lines($dated->map(fn (TripOrder $t) => $t->section?->journey_id)->filter()->merge($around)->unique()->values()->all());
        $inLine = $lines->flatten(1)->pluck('id')->flip();

        $units = $dated->reject(fn (TripOrder $t) => $inLine->has($t->id))->map(fn (TripOrder $t) => collect([$t]));
        foreach ($lines as $line) {
            foreach ($this->deployments->units($line) as $unit) {
                // Ohne Datum gibt es keinen Platz auf der Tafel: Diese Strecken stehen einzeln in der Liste
                $legs = $unit->filter(fn (TripOrder $t) => $t->date_from !== null)->values();
                $span = $this->deployments->span($legs);
                if ($span !== null && $span->date_from->lte($to) && $span->date_to->gte($from)) {
                    $units->push($legs);
                }
            }
        }

        return [$units->sortBy([
            fn (Collection $a, Collection $b) => $a[0]->date_from <=> $b[0]->date_from,
            fn (Collection $a, Collection $b) => $a[0]->startsAt() <=> $b[0]->startsAt(),
            fn (Collection $a, Collection $b) => $a[0]->id <=> $b[0]->id,
        ])->values(), $lines];
    }

    /**
     * Ein Eintrag der Tafel. Mehrere Strecken erscheinen wie eine Fahrt vom ersten bis zum letzten Tag; `id` ist die erste, die sich noch einteilen lässt.
     *
     * @param  Collection<int, TripOrder>  $legs
     * @return array<string, mixed>
     */
    private function unit(Collection $legs, Collection $lines, bool $withWarnings, ?array $pool): array
    {
        $rep = $legs->first(fn (TripOrder $t) => ! $this->deployments->isLocked($t)) ?? $legs[0];
        $journeyId = $rep->section?->journey_id;
        $line = $lines->first(fn (Collection $l) => $l->contains('id', $rep->id));
        $rows = $legs->map(fn (TripOrder $t) => $this->trip($t, $withWarnings, $pool));
        $out = $rows->firstWhere('id', $rep->id);
        $extra = [
            'legs' => $legs->count() < 2 ? [] : $rows->map(fn (array $r) => array_intersect_key($r, array_flip(['id', 'title', 'date_from', 'date_to', 'time', 'time_to'])))->all(),
            'line' => $line === null ? null : $this->deployments->describe($line, $rep),
            'needs_reason' => $legs->contains(fn (TripOrder $t) => $t->status === TripOrderStatus::Ausgegeben),
        ];
        if ($legs->count() < 2) {
            return $out + $extra;
        }

        [$first, $last] = [$rows->first(), $rows->last()];
        $buses = $lines->filter(fn (Collection $l) => $l[0]->section->journey_id === $journeyId)->count();
        // Der Eintrag ist erst fertig, wenn es jede Strecke ist
        $status = collect(TripOrderStatus::cases())->first(fn (TripOrderStatus $s) => $legs->contains('status', $s));

        return array_merge($out, [
            'title' => $rep->section->journey->title.($buses > 1 ? ", {$rep->vehicle_type?->label()} {$rep->bus_no}" : ''),
            'number' => null,
            'date_from' => $first['date_from'], 'date_to' => $last['date_to'], 'time' => $first['time'], 'time_to' => $last['time_to'],
            'depot_departure_at' => $first['depot_departure_at'], 'departure_at' => $first['departure_at'], 'depot_return_at' => $last['depot_return_at'],
            'times_missing' => $rows->contains('times_missing', true),
            'status' => $status->value, 'status_label' => $status->label(),
            'locked' => $rows->every('locked', true),
            // Fristen und Führerschein gelten für alle Strecken gleich: jeden Hinweis nur einmal
            'warnings' => $rows->pluck('warnings')->flatten()->unique()->values()->all(),
            'conflicts' => $rows->pluck('conflicts')->flatten(1)->unique(fn (array $c) => json_encode($c))->values()->all(),
        ], $extra);
    }

    /**
     * Volle Tage zwischen zwei Einträgen einer Reise, an denen Bus oder Fahrer am Ziel stehen. Innerhalb eines Eintrags zeigt sie sein Balken.
     *
     * @param  Collection<int, Collection<int, TripOrder>>  $units
     * @return list<array<string, string>>
     */
    private function away(Carbon $from, Carbon $to, bool $withDrivers, Collection $units): array
    {
        $out = [];
        foreach ($this->availability->stays($from, $to) as $s) {
            $start = ($s['after']->date_to ?? $s['after']->date_from)->copy()->addDay();
            $end = $s['before']->date_from->copy()->subDay();
            if ($units->contains(fn (Collection $u) => $u->contains('id', $s['after']->id) && $u->contains('id', $s['before']->id))) {
                continue;
            }
            if ($start->lte($end) && ($withDrivers || $s['field'] === 'vehicle')) {
                $out[] = ['field' => $s['field'], 'id' => $s['id'], 'label' => "unterwegs: {$s['title']}", 'start_date' => $start->toDateString(), 'end_date' => $end->toDateString()];
            }
        }

        return $out;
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

    /** @param array<string, mixed>|null $pool TripAvailability::pool() @return array<string, mixed> */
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
            'labels' => $t->labels(),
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
