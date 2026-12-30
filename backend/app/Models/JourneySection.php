<?php

namespace App\Models;

use App\Enums\SectionKind;
use App\Support\JourneySearchTerms;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Abschnitt eines Reisevorhabens (Hinfahrt, Fahrt vor Ort, Rückfahrt): entweder mit einer Tour aus dem Archiv oder mit eigenen
 * Angaben (Kilometer, Fahrzeit, Tage) ohne Route, zum Beispiel für eine Fahrt vor Ort.
 */
class JourneySection extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = ['journey_id', 'position', 'kind', 'title', 'pickup_place', 'destination', 'one_way', 'trip_id', 'tour_data', 'plan', 'loaded_km', 'drive_s', 'days', 'start_on', 'surcharge_percent', 'pricing', 'abroad', 'bus_no'];

    protected function casts(): array
    {
        // tour_data: eigene Kopie der Tour, wie sie beim Anlegen der Strecke war (siehe TourSnapshotService::tripData)
        return ['kind' => SectionKind::class, 'tour_data' => 'array', 'plan' => 'array', 'one_way' => 'boolean', 'abroad' => 'boolean', 'start_on' => 'date:Y-m-d', 'surcharge_percent' => 'float', 'loaded_km' => 'float', 'drive_s' => 'integer', 'days' => 'integer', 'bus_no' => 'integer'];
    }

    // Der Plan (mit Kartenlinie) gehört nur in den Einzelabruf der Strecke.
    protected $hidden = ['plan'];

    /** Titel und Orte der Strecke gehören zu den Suchwörtern der Reise. */
    protected static function booted(): void
    {
        static::saved(function (JourneySection $section) {
            if ($section->wasRecentlyCreated || $section->wasChanged(['title', 'tour_data'])) {
                JourneySearchTerms::refresh($section->journey_id);
            }
        });
        static::deleted(fn (JourneySection $section) => JourneySearchTerms::refresh($section->journey_id));
    }

    /** Eigene Angaben der Strecke ohne Tour, sonst null. @return array{loaded_km: float, drive_s: int, days: int}|null */
    public function ownFigures(): ?array
    {
        return $this->tour_data === null && $this->loaded_km !== null
            ? ['loaded_km' => $this->loaded_km, 'drive_s' => (int) $this->drive_s, 'days' => max(1, (int) $this->days)]
            : null;
    }

    /** Festpreis: Der Preis ist vereinbart, einen geplanten Weg gibt es nicht (docs/fachlich/ablauf-fahrten.md). */
    public function isFixedPrice(): bool
    {
        return $this->pricing === 'fest';
    }

    /** Einzelne Fahrt nach Strecke: Jeder Bus hat seine eigene Strecke (`bus_no`), abgerechnet wird nach gefahrenen Kilometern. */
    public function isByRoute(): bool
    {
        return $this->pricing === 'strecke';
    }

    /** Der letzte Tag der Strecke, mit Übernachtungen und Standzeiten am Ziel */
    public function endsOn(): ?Carbon
    {
        if ($this->start_on === null) {
            return null;
        }
        $end = $this->start_on->copy()->addDays(max(1, (int) ($this->tour_data['days'] ?? $this->days ?? 1)) - 1);
        $start = $this->plan['start_at'] ?? null;
        if (! $this->isByRoute() || $start === null) {
            return $end;
        }
        // Der Tag kann nach der Planung geändert worden sein, die Uhrzeit gilt weiter
        $time = Carbon::parse($start)->setTimezone('Europe/Berlin')->format('H:i');
        $home = Carbon::parse($this->start_on->toDateString()." $time", 'Europe/Berlin')->addSeconds((int) ($this->tour_data['elapsed_s'] ?? 0));

        return $end->max(Carbon::parse($home->toDateString()));
    }

    /** Entstand mit einem Angebot oder Auftrag von Hand: Es gibt keine Route und keine Kilometer, die Preise stehen nur im Beleg. */
    public function isByHand(): bool
    {
        return $this->tour_data === null && $this->loaded_km === null;
    }

    /**
     * Art der Strecke für die Anzeige: Führt sie wieder zum Start, sind es Hin- und Rückfahrt in einem. Eine Fahrt von Hand hat immer
     * eine Rückkehr; sie ist Hin- und Rückfahrt, solange die Reise keine eigene Rückfahrt hat.
     */
    public function kindLabel(): string
    {
        if (($this->isFixedPrice() || ($this->isByRoute() && $this->tour_data === null)) && $this->kind === SectionKind::Hinfahrt) {
            return $this->one_way ? 'Nur Hinfahrt' : 'Hin und zurück';
        }
        $both = $this->kind === SectionKind::Hinfahrt && (! empty($this->tour_data['round_trip'])
            || ($this->isByHand() && ! self::where('journey_id', $this->journey_id)->where('kind', SectionKind::Rueckfahrt)->exists()));

        return $both ? 'Hin und zurück' : $this->kind->label();
    }

    public function journey(): BelongsTo
    {
        return $this->belongsTo(Journey::class);
    }

    public function vehicles(): HasMany
    {
        return $this->hasMany(JourneySectionVehicle::class);
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }
}
