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
use LogicException;

/**
 * Fahrtauftrag: ein Bus mit allen seinen Strecken einer Reise (oder eine regelmäßige Fahrt ohne Reise). Er entsteht aus der
 * festgeschriebenen Auftragsbestätigung (TripOrderBuilder); Bus, Fahrer und Zeiten trägt der Disponent ein. Mit dem ersten Ausgeben gibt es
 * eine Nummer (sie bleibt auch nach dem Zurücknehmen), ab der Abrechnung ist der Auftrag gesperrt. Das Modell setzt das durch, nicht nur die Schnittstelle.
 */
class TripOrder extends Model
{
    use Auditable, HasUuids;

    /** Nur diese Felder kommen aus Formularen. Alles andere setzt der TripOrderService. */
    protected $fillable = [
        'title', 'vehicle_id', 'external_company', 'external_plate', 'driver_id', 'driver2_id',
        'passengers', 'driver_note', 'notes', 'collective_only',
    ];

    protected function casts(): array
    {
        return [
            'status' => TripOrderStatus::class,
            'trip_kind' => TripKind::class,
            'vehicle_type' => VehicleType::class,
            'date_from' => 'date:Y-m-d',
            'date_to' => 'date:Y-m-d',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'changed_at' => 'datetime',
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

    /** Alle Strecken dieses Busses, in der Reihenfolge der Reise */
    public function legs(): HasMany
    {
        return $this->hasMany(TripOrderLeg::class)->orderBy('position');
    }

    public function journey(): BelongsTo
    {
        return $this->belongsTo(Journey::class);
    }

    /** Regelmäßige Fahrt ohne Reise (Werksverkehr) */
    public function isRegular(): bool
    {
        return $this->unit_price !== null;
    }

    /** Sind Beginn und Ende des ganzen Einsatzes mit Uhrzeit bekannt? Dann rechnet TripAvailability mit Uhrzeiten statt mit Tagen. */
    public function hasTimes(): bool
    {
        return $this->starts_at !== null && $this->ends_at !== null;
    }

    /** Tage und Zeiten des Auftrags folgen seinen Strecken. Listen, Plantafel und Abrechnung nutzen sie. */
    public function syncSpan(): static
    {
        $legs = $this->legs()->get();

        return $this->forceFill([
            'date_from' => $legs->pluck('date_from')->filter()->min()?->toDateString(),
            'date_to' => $legs->map(fn (TripOrderLeg $l) => $l->date_to ?? $l->date_from)->filter()->max()?->toDateString(),
            'starts_at' => $legs->first()?->starts_at,
            'ends_at' => $legs->last()?->ends_at,
        ]);
    }

    /**
     * Was für den Stand „Geplant“ noch fehlt: Bus, Fahrer (oder Fremdunternehmer) und die Uhrzeiten jeder Strecke.
     *
     * @return array{vehicle: bool, driver: bool, times: list<string>} times: Bezeichnungen der Strecken ohne Uhrzeiten
     */
    public function missing(): array
    {
        $own = blank($this->external_company);

        return [
            'vehicle' => $own && $this->vehicle_id === null,
            'driver' => $own && $this->driver_id === null,
            'times' => $this->legs->reject(fn (TripOrderLeg $l) => $l->hasTimes())->pluck('title')->values()->all(),
        ];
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
