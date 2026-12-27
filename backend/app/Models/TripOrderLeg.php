<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Eine Strecke im Fahrtauftrag, mit eigenen Tagen und Zeiten. `starts_at` und `ends_at` sind Beginn und Ende des Einsatzes auf dieser
 * Strecke: am Betriebshof, oder am Ziel der Reise, wenn der Bus dort steht (`from_depot`, `to_depot`).
 */
class TripOrderLeg extends Model
{
    use HasUuids;

    public const MOMENTS = ['starts_at', 'staging_at', 'departure_at', 'ends_at'];

    protected $fillable = ['starts_at', 'staging_at', 'departure_at', 'ends_at'];

    protected $attributes = ['from_depot' => true, 'to_depot' => true, 'bus_no' => 1];

    protected $hidden = ['trip_order_id', 'vehicle_type', 'bus_no', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'route' => 'array', 'from_depot' => 'boolean', 'to_depot' => 'boolean', 'position' => 'integer', 'bus_no' => 'integer',
            'date_from' => 'date:Y-m-d', 'date_to' => 'date:Y-m-d',
            'starts_at' => 'datetime', 'staging_at' => 'datetime', 'departure_at' => 'datetime', 'ends_at' => 'datetime',
        ];
    }

    /**
     * Bezeichnungen für Beginn und Ende. Formular, Plantafel und Fahrerblatt nutzen dieselben.
     *
     * @return array{start: string, end: string, start_place: string, end_place: string}
     */
    public function labels(): array
    {
        [$out, $back] = [$this->from_depot, $this->to_depot];
        $stops = array_values($this->route['trip']['stops'] ?? []);

        return [
            'start' => $out ? 'Abfahrt Betriebshof' : ($back ? 'Abfahrt am Ziel' : 'Abfahrt'),
            'end' => $back ? 'Rückkehr Betriebshof' : ($out ? 'Ankunft am Ziel' : 'Ende der Fahrt'),
            'start_place' => $out ? '' : (string) ($stops[0]['label'] ?? ''),
            // Ein Ausflug mit Rückweg endet wieder am ersten Halt
            'end_place' => $back || $stops === [] ? '' : (string) ($stops[$this->isRoundTrip() ? 0 : count($stops) - 1]['label'] ?? ''),
        ];
    }

    /** Führt die Strecke wieder zum ersten Halt zurück? Der Rückweg steht nicht unter den Halten. */
    public function isRoundTrip(): bool
    {
        return ! empty($this->route['trip']['round_trip']);
    }

    public function hasTimes(): bool
    {
        return $this->starts_at !== null && $this->ends_at !== null;
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(TripOrder::class, 'trip_order_id');
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(JourneySection::class, 'journey_section_id');
    }

    /** Zu- und Ausstiege in Reihenfolge der Abholung */
    public function boardings(): HasMany
    {
        return $this->hasMany(TripOrderBoarding::class)->orderBy('position');
    }

    /** Rückerfassung: Zeiten und Kilometer dieser Strecke */
    public function times(): HasMany
    {
        return $this->hasMany(TripOrderTime::class)->orderBy('position');
    }
}
