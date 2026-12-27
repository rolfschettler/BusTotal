<?php

namespace App\Models;

use App\Enums\TripKind;
use App\Enums\TripOrderStatus;
use App\Enums\VehicleType;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Fahrtauftrag: eine Strecke mit einem Bus. Entsteht als Entwurf aus der Auftragsbestätigung; Fahrzeug und Fahrer weist der Disponent zu.
 * Mit dem ersten Ausgeben gibt es eine Nummer (sie bleibt auch nach dem Zurücknehmen), ab der Abrechnung ist der Auftrag gesperrt. Das Modell setzt das durch, nicht nur die Schnittstelle.
 */
class TripOrder extends Model
{
    use Auditable, HasUuids;

    /** Nur diese Felder kommen aus Formularen. Alles andere setzt der TripOrderService. */
    protected $fillable = [
        'title', 'vehicle_id', 'external_company', 'external_plate', 'driver_id', 'driver2_id',
        'date_from', 'date_to', 'depot_departure_at', 'staging_at', 'departure_at', 'depot_return_at', 'passengers', 'driver_note', 'notes', 'collective_only',
    ];

    /** Wie in der Datenbank: ohne andere Angabe beginnt und endet der Einsatz am Betriebshof */
    protected $attributes = ['starts_at_depot' => true, 'ends_at_depot' => true];

    protected function casts(): array
    {
        return [
            'status' => TripOrderStatus::class,
            'trip_kind' => TripKind::class,
            'vehicle_type' => VehicleType::class,
            'route' => 'array',
            'date_from' => 'date:Y-m-d',
            'date_to' => 'date:Y-m-d',
            'starts_at_depot' => 'boolean',
            'ends_at_depot' => 'boolean',
            'depot_departure_at' => 'datetime',
            'staging_at' => 'datetime',
            'departure_at' => 'datetime',
            'depot_return_at' => 'datetime',
            'issued_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'completed_at' => 'datetime',
            'collective_only' => 'boolean',
            'bus_no' => 'integer',
            'unit_price' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        // Nach der Abrechnung ist nichts mehr änderbar, auch nicht am Modell vorbei (GoBD: Fahrtaufträge sind Aufbewahrungsunterlagen).
        static::updating(function (TripOrder $order) {
            // Nur der Storno der Rechnung gibt den Auftrag wieder frei (TripBillingService::release).
            $release = array_diff(array_keys($order->getDirty()), ['billing_status', 'billing_document_id', 'updated_at']) === [];
            if ($order->getRawOriginal('billing_status') === 'abgerechnet' && ! $release) {
                throw new LogicException('Ein abgerechneter Fahrtauftrag ist gesperrt.');
            }
        });

        static::deleting(function (TripOrder $order) {
            if ($order->number !== null) {
                throw new LogicException('Ein Fahrtauftrag mit Nummer darf nicht gelöscht werden.');
            }
        });
    }

    /**
     * Bezeichnungen für Beginn (`depot_departure_at`) und Ende (`depot_return_at`) des Einsatzes. Steht der Bus vorher oder nachher am
     * Ziel der Reise, sind das nicht die Zeiten am Betriebshof (App\Support\TripFrame). Formular, Plantafel und Fahrerblatt nutzen dieselben.
     *
     * @return array{start: string, end: string, start_place: string, end_place: string, missing: string}
     */
    public function labels(): array
    {
        [$out, $back] = [$this->starts_at_depot, $this->ends_at_depot];
        $stops = array_values($this->route['trip']['stops'] ?? []);
        $end = $back ? 'Rückkehr Betriebshof' : ($out ? 'Ankunft am Ziel' : 'Ende der Fahrt');

        return [
            'start' => $out ? 'Abfahrt Betriebshof' : ($back ? 'Abfahrt am Ziel' : 'Abfahrt'),
            'end' => $end,
            'start_place' => $out ? '' : (string) ($stops[0]['label'] ?? ''),
            // Ein Ausflug mit Rückweg endet wieder am ersten Halt
            'end_place' => $back || $stops === [] ? '' : (string) ($stops[$this->isRoundTrip() ? 0 : count($stops) - 1]['label'] ?? ''),
            // Für Sätze wie „Es fehlen noch …“
            'missing' => $out && $back ? 'Abfahrt und Rückkehr am Betriebshof' : ($out ? 'Abfahrt am Betriebshof und Ankunft am Ziel'
                : ($back ? 'Abfahrt am Ziel und Rückkehr zum Betriebshof' : 'Abfahrt und Ende der Fahrt')),
        ];
    }

    /** Führt die Strecke wieder zum ersten Halt zurück? Der Rückweg steht nicht unter den Halten. */
    public function isRoundTrip(): bool
    {
        return ! empty($this->route['trip']['round_trip']);
    }

    /** Beginn der Fahrt: ab Betriebshof, bei älteren Aufträgen ohne diese Angabe die Abfahrt beim Kunden */
    public function startsAt(): ?Carbon
    {
        return $this->depot_departure_at ?? $this->departure_at;
    }

    /** Sind Beginn und Ende des Einsatzes mit Uhrzeit bekannt (siehe labels())? Neue Aufträge aus einer Auftragsbestätigung haben sie noch nicht. */
    public function hasTimes(): bool
    {
        return $this->depot_departure_at !== null && $this->depot_return_at !== null;
    }

    /** Mit der Reise abgesagt: wird nicht mehr disponiert, behält aber seinen Stand für den Fall, dass die Absage zurückgenommen wird. */
    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    /** Ist der Auftrag gerade an den Fahrer ausgegeben? Maßgeblich ist der Stand: Eine zurückgenommene Ausgabe behält ihre Nummer. */
    public function isIssued(): bool
    {
        return in_array($this->status, [TripOrderStatus::Ausgegeben, TripOrderStatus::Erledigt], true);
    }

    public function isRevoked(): bool
    {
        return $this->number !== null && ! $this->isIssued();
    }

    /** Zustiegsstellen in Reihenfolge der Abholung */
    public function boardings(): HasMany
    {
        return $this->hasMany(TripOrderBoarding::class)->orderBy('position');
    }

    // ---------- Rückerfassung ----------

    public function times(): HasMany
    {
        return $this->hasMany(TripOrderTime::class)->orderBy('position');
    }

    public function borders(): HasMany
    {
        return $this->hasMany(TripOrderBorder::class)->orderBy('position');
    }

    public function extras(): HasMany
    {
        return $this->hasMany(TripOrderExtra::class)->orderBy('position');
    }

    public function costs(): HasMany
    {
        return $this->hasMany(TripOrderCost::class)->orderBy('position');
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(JourneySection::class, 'journey_section_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /** Die Rechnung, mit der dieser Auftrag abgerechnet ist (Etappe 4b). */
    public function billingDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'billing_document_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class)->withTrashed();
    }

    public function driver2(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'driver2_id')->withTrashed();
    }
}
