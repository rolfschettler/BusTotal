<?php

namespace App\Models;

use App\Enums\SectionKind;
use App\Enums\TripKind;
use App\Enums\TripOrderStatus;
use App\Enums\VehicleType;
use App\Models\Concerns\Auditable;
use App\Support\PlaceName;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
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
        'passengers', 'depot_place', 'contact_name', 'contact_phone', 'driver_note', 'notes', 'collective_only',
    ];

    /** Bus und Besatzung: was die anderen Fahrten desselben Busses übernehmen können (SameBusTrips) */
    public const CREW = ['vehicle_id', 'external_company', 'external_plate', 'driver_id', 'driver2_id'];

    /** Der Bus bleibt danach am Ziel bis zu dieser nächsten Fahrt. Nur gesetzt, wo Belegungen geprüft werden (TripAvailability::link), nie gespeichert. */
    public ?TripOrder $waitsFor = null;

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
            'collective_only' => 'boolean', 'instruction_only' => 'boolean',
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

    /** Ausflug mit dem Bus einer Hin- und Rückfahrt: der Auftrag dieser Fahrt, in dem Zeiten und Kilometer erfasst werden */
    public function mainOrder(): ?self
    {
        return ! $this->instruction_only ? null : self::sameBus($this)->where('instruction_only', false)->where('date_from', '<=', $this->date_from)->where('date_to', '>=', $this->date_from)
            ->whereHas('legs', fn ($q) => $q->where('from_depot', true)->where('to_depot', true))->first();
    }

    /** Tag der Abfahrt beim Kunden. Bei einer Nachtschicht kann das der Tag nach der Abfahrt am Betriebshof sein. */
    public function serviceDate(): ?Carbon
    {
        return $this->legs->first()?->departure_at?->copy()->timezone('Europe/Berlin') ?? $this->date_from;
    }

    /** Die Ausflüge, die zu dieser Hin- und Rückfahrt gehören. @return Collection<int, self> */
    public function excursions(): Collection
    {
        return $this->instruction_only || $this->journey_id === null ? new Collection
            : self::sameBus($this)->where('instruction_only', true)->with('legs')->orderBy('date_from')->get()->filter(fn (self $o) => $o->mainOrder()?->id === $this->id)->values();
    }

    private static function sameBus(self $order): Builder
    {
        return self::where('journey_id', $order->journey_id)->whereNotNull('journey_id')->where('bus_no', $order->bus_no)->whereNull('cancelled_at')->whereKeyNot($order->id);
    }

    public function journey(): BelongsTo
    {
        return $this->belongsTo(Journey::class);
    }

    /** Wohin die Reise geht, für Liste und Plantafel: das Ziel der ersten Strecke. Leer, solange es nicht bekannt ist. */
    public function destinationText(): string
    {
        return (string) $this->legs->first()?->destinationText();
    }

    /**
     * Wohin die Gäste am Ende der Reise zurückfahren, wenn das keine Strecke sagt: Eine Fahrt von Hand geht hin und zurück. Kommt eine Fahrt
     * vor Ort dazu, endet ihre Strecke am Ziel, und die Heimfahrt folgt nach der letzten. Sonst leer.
     */
    public function homewardText(): string
    {
        $first = $this->legs->first();
        if ($this->legs->count() < 2 || $first->to_depot || ! $this->legs->last()->to_depot || ($first->route['kind'] ?? null) !== SectionKind::Hinfahrt->value
            || ! empty($first->route['trip']) || ! empty($first->route['own'])
            || $this->legs->contains(fn (TripOrderLeg $l) => ($l->route['kind'] ?? null) === SectionKind::Rueckfahrt->value)) {
            return '';
        }

        return $first->returnText();
    }

    /** Betriebshof, an dem der Bus losfährt und zu dem er zurückkehrt: von Hand eingetragen, sonst der geplante, sonst der Standard der Firma. */
    public function depotText(): string
    {
        return filled($this->depot_place) ? $this->depot_place : $this->plannedDepot();
    }

    public function plannedDepot(): string
    {
        $label = null;
        foreach ($this->legs as $leg) {
            $parts = array_values($leg->route['trip']['legs'] ?? []);
            $last = $parts === [] ? [] : $parts[count($parts) - 1];
            $label ??= $leg->from_depot && ! empty($parts[0]['empty']) ? $parts[0]['from'] ?? null : null;
            $label ??= $leg->to_depot && ! empty($last['empty']) ? $last['to'] ?? null : null;
        }
        $depot = $label === null ? Depot::where('is_default', true)->first() : Depot::where('name', $label)->first();

        return $depot !== null ? "{$depot->name}, {$depot->address}" : PlaceName::short((string) $label);
    }

    /**
     * Wen der Fahrer beim Kunden anruft: von Hand eingetragen, sonst der Ansprechpartner aus dem Kundenstamm, sonst der Kunde selbst.
     * Name und Telefon gehören zusammen: Zu einem eingetragenen Namen kommt nie die Nummer eines anderen.
     *
     * @return array{name: string, phone: string}
     */
    public function contact(): array
    {
        return filled($this->contact_name) || filled($this->contact_phone)
            ? ['name' => (string) $this->contact_name, 'phone' => (string) $this->contact_phone]
            : $this->customerContact();
    }

    /** @return array{name: string, phone: string} */
    public function customerContact(): array
    {
        $customer = $this->customer;
        $person = $customer?->contacts->first();
        $name = $person !== null ? trim("{$person->first_name} {$person->last_name}") : (blank($customer?->company_name) ? (string) $customer?->display_name : '');
        // Unterwegs zählt das Handy; ohne eigene Nummer gilt die des Kunden
        $phone = $person?->mobile ?: $person?->phone ?: $customer?->mobile ?: $customer?->phone;

        return ['name' => $name, 'phone' => (string) $phone];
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

    /** Letzter Tag, an dem Bus und Fahrer gebunden sind: das Ende der Fahrt oder der Tag vor der nächsten, zu der der Bus am Ziel wartet */
    public function busyUntilDay(): ?Carbon
    {
        $end = $this->date_to ?? $this->date_from;

        return $this->waitsFor === null ? $end : $end?->max($this->waitsFor->date_from->copy()->subDay());
    }

    /** Dasselbe mit Uhrzeit; null, wenn sie nicht bekannt ist */
    public function busyUntil(): ?Carbon
    {
        if ($this->waitsFor === null) {
            return $this->ends_at;
        }
        $next = $this->waitsFor->starts_at;

        // Beginnt die nächste laut Eintrag zu früh, zählt trotzdem die ganze eigene Fahrt
        return $next === null || $this->ends_at === null ? $next : $next->max($this->ends_at);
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
     * Was für den Stand „Geplant“ noch fehlt. Zwei verschiedene Dinge: die Eckdaten (Ziel, Uhrzeiten), ohne die niemand planen kann, und die
     * Einteilung (Bus und Fahrer, oder Fremdunternehmer), die erst die Dispo macht. Siehe docs/fachlich/fahrtauftrag.md.
     *
     * @return array{vehicle: bool, driver: bool, destination: list<string>, times: list<string>} Bezeichnungen der Strecken ohne Ziel und ohne Uhrzeiten
     */
    public function missing(): array
    {
        $own = blank($this->external_company);

        return [
            'vehicle' => $own && $this->vehicle_id === null,
            'driver' => $own && $this->driver_id === null,
            'destination' => $this->legs->filter(fn (TripOrderLeg $l) => $l->destinationText() === '')->pluck('title')->values()->all(),
            'times' => $this->legs->reject(fn (TripOrderLeg $l) => $l->hasTimes())->pluck('title')->values()->all(),
        ];
    }

    /**
     * Die fehlenden Eckdaten beim Namen, für Texte und Tasten: „Uhrzeiten“ => „Uhrzeiten (Abfahrt Betriebshof, Rückkehr Betriebshof)“.
     * Bei mehreren Strecken steht dabei, welche gemeint ist.
     *
     * @return array<string, string> kurz (für die Taste) => genau
     */
    public function missingFacts(): array
    {
        $for = fn (TripOrderLeg $l) => $this->legs->count() > 1 ? " für „{$l->title}“" : '';
        $places = $this->legs->filter(fn (TripOrderLeg $l) => $l->destinationText() === '')->map(fn (TripOrderLeg $l) => 'Ziel'.$for($l));
        $times = [];
        $open = 0;
        foreach ($this->legs as $leg) {
            $labels = $leg->labels();
            $names = array_keys(array_filter([$labels['start'] => $leg->starts_at === null, $labels['end'] => $leg->ends_at === null]));
            $open += count($names);
            if ($names !== []) {
                $times[] = (count($names) > 1 ? 'Uhrzeiten' : 'Uhrzeit').$for($leg).' ('.implode(', ', $names).')';
            }
        }

        return array_filter([
            'Datum' => $this->date_from === null ? 'Datum' : '',
            'Ziel' => $places->implode(', '),
            $open > 1 ? 'Uhrzeiten' : 'Uhrzeit' => implode(', ', $times),
        ]);
    }

    /** @return list<string> alles, was noch fehlt, in kurzen Worten: „Uhrzeiten“, „Bus“, „Fahrer“ */
    public function missingNames(): array
    {
        $m = $this->missing();

        return [...array_keys($this->missingFacts()), ...array_keys(array_filter(['Bus' => $m['vehicle'], 'Fahrer' => $m['driver']]))];
    }

    /** Mit der Reise abgesagt: wird nicht mehr disponiert, behält aber seinen Stand für den Fall, dass die Absage zurückgenommen wird. */
    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    /** Mit seinem Auftrag storniert („Stornieren und neu“), nicht mit der Reise abgesagt */
    public function isVoided(): bool
    {
        return $this->isCancelled() && $this->document?->cancel_reason !== null;
    }

    /** Ohne die Fahrtaufträge stornierter Aufträge: An ihre Stelle sind neue getreten */
    public function scopeNotVoided(Builder $query): void
    {
        $query->whereNot(fn ($w) => $w->whereNotNull('trip_orders.cancelled_at')->whereHas('document', fn ($d) => $d->whereNotNull('cancel_reason')));
    }

    public function statusLabel(): string
    {
        return match (true) {
            ! $this->isCancelled() => $this->status->label(),
            $this->isVoided() => 'Storniert',
            default => 'Abgesagt',
        };
    }

    /** Ist der Auftrag gerade an den Fahrer ausgegeben? Maßgeblich ist der Stand: Eine zurückgenommene Ausgabe behält ihre Nummer. */
    public function isIssued(): bool
    {
        return in_array($this->status, [TripOrderStatus::Ausgegeben, TripOrderStatus::Erledigt], true);
    }

    /** Lässt sich noch einteilen: nicht abgesagt, nicht rückerfasst, nicht abgerechnet */
    public function isOpen(): bool
    {
        return ! $this->isCancelled() && $this->status !== TripOrderStatus::Erledigt && $this->billing_status !== 'abgerechnet';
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
