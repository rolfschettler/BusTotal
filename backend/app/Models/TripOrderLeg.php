<?php

namespace App\Models;

use App\Enums\SectionKind;
use App\Support\PlaceName;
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

    public const MOMENTS = ['starts_at', 'staging_at', 'departure_at', 'arrival_at', 'return_at', 'return_arrival_at', 'ends_at'];

    protected $fillable = ['pickup_place', 'destination', 'return_place', 'date_from', 'date_to', 'starts_at', 'staging_at', 'departure_at', 'arrival_at', 'return_at', 'return_arrival_at', 'ends_at'];

    protected $attributes = ['from_depot' => true, 'to_depot' => true, 'bus_no' => 1];

    protected $hidden = ['trip_order_id', 'vehicle_type', 'bus_no', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'route' => 'array', 'from_depot' => 'boolean', 'to_depot' => 'boolean', 'position' => 'integer', 'bus_no' => 'integer',
            'date_from' => 'date:Y-m-d', 'date_to' => 'date:Y-m-d',
            'starts_at' => 'datetime', 'staging_at' => 'datetime', 'departure_at' => 'datetime', 'arrival_at' => 'datetime', 'return_at' => 'datetime', 'return_arrival_at' => 'datetime', 'ends_at' => 'datetime',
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
        if ($this->isExcursion()) {
            return ['start' => 'Abfahrt vor Ort', 'end' => 'Rückkehr vor Ort', 'start_place' => $this->pickupText(), 'end_place' => $this->returnText()];
        }

        return [
            'start' => $out ? 'Abfahrt Betriebshof' : ($back ? 'Abfahrt am Ziel' : 'Abfahrt'),
            'end' => $back ? 'Rückkehr Betriebshof' : ($out ? 'Ankunft am Ziel' : 'Ende der Fahrt'),
            'start_place' => $out ? '' : (string) ($stops[0]['label'] ?? ''),
            // Ein Ausflug mit Rückweg endet wieder am ersten Halt
            'end_place' => $back || $stops === [] ? '' : (string) ($stops[$this->isRoundTrip() ? 0 : count($stops) - 1]['label'] ?? ''),
        ];
    }

    /**
     * Wohin die Fahrt geht. In `destination` steht nur, was von Hand eingetragen wurde; sonst gilt das Ziel der geplanten Strecke und
     * zieht mit, wenn sie neu geplant wird. Leer: noch nicht bekannt.
     */
    public function destinationText(): string
    {
        return filled($this->destination) ? $this->destination : $this->plannedDestination();
    }

    /** Der letzte Halt der geplanten Strecke. Ein Rückweg zum Start steht nicht unter den Halten. */
    public function plannedDestination(): string
    {
        $stops = array_values($this->route['trip']['stops'] ?? []);

        // Ohne Route gilt, was im Angebot von Hand oder in der Streckenplanung eingetragen wurde
        return $stops === [] ? (string) ($this->route['destination'] ?? '') : PlaceName::short((string) ($stops[count($stops) - 1]['label'] ?? ''));
    }

    /** Bereitstellungsort: wohin der Bus zum Einsteigen kommt. Von Hand eingetragen, sonst der erste Halt der geplanten Strecke. */
    public function pickupText(): string
    {
        return filled($this->pickup_place) ? $this->pickup_place : $this->plannedPickup();
    }

    /** Hat die Strecke nur einen Halt, ist er das Ziel. */
    public function plannedPickup(): string
    {
        $stops = array_values($this->route['trip']['stops'] ?? []);

        if ($stops === []) {
            return (string) ($this->route['pickup_place'] ?? '');
        }

        return count($stops) < 2 ? '' : PlaceName::short((string) ($stops[0]['label'] ?? ''));
    }

    /** Fahrt mit Festpreis: Abholort, Ziel und Reisetage sind mit dem Auftrag vereinbart. */
    public function isFixedPrice(): bool
    {
        return ($this->route['pricing'] ?? null) === 'fest';
    }

    /** Ausflug vor Ort in einer Reise: Er beginnt und endet dort, wo die Gäste wohnen. */
    public function isExcursion(): bool
    {
        return $this->isAgreed() && ($this->route['kind'] ?? null) === SectionKind::VorOrt->value;
    }

    /** Fahrt nach Strecke: Abgerechnet wird, was gefahren wurde. */
    public function isByRoute(): bool
    {
        return ($this->route['pricing'] ?? null) === 'strecke';
    }

    /** Orte und Reisetage stehen mit dem Auftrag fest. */
    public function isAgreed(): bool
    {
        return $this->isFixedPrice() || $this->isByRoute();
    }

    /** Kann derselbe Einsatz die Gäste auch zurückbringen? Bei einer reinen Hin- oder Rückfahrt nicht. */
    public function hasReturn(): bool
    {
        if ($this->isExcursion()) {
            return true;
        }
        if ($this->isFixedPrice() && ! empty($this->route['one_way'])) {
            return false;
        }
        if ($this->isByRoute()) {
            return ! empty($this->route['trip']) ? $this->isRoundTrip() : empty($this->route['one_way']);
        }

        return $this->isRoundTrip() || ($this->from_depot && $this->to_depot);
    }

    /** Geht der Einsatz nach der Ankunft am Ziel weiter? Sonst ist die Ankunft schon sein Ende (`ends_at`). */
    public function hasArrival(): bool
    {
        return $this->to_depot || $this->isRoundTrip() || $this->isExcursion();
    }

    /** Fährt der Bus nach dem Ausstieg der Gäste noch zum Betriebshof? Sonst ist ihre Ankunft schon das Ende (`ends_at`). */
    public function hasReturnArrival(): bool
    {
        return $this->hasReturn() && $this->to_depot;
    }

    /** Fahren die Gäste in diesem Einsatz wieder zurück? Bei Abfahrt und Rückkehr am Betriebshof allein ist das nicht sicher: Der Bus kann leer heimfahren. */
    public function guestsReturn(): bool
    {
        return $this->isRoundTrip() || $this->isExcursion() || ($this->hasReturn() && ($this->isFixedPrice() || $this->return_at !== null || $this->return_arrival_at !== null || filled($this->return_place)));
    }

    /** Wo die Gäste bei der Rückfahrt aussteigen: von Hand eingetragen, sonst dort, wo sie eingestiegen sind */
    public function returnText(): string
    {
        return filled($this->return_place) ? $this->return_place : $this->pickupText();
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
