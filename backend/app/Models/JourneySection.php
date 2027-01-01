<?php

namespace App\Models;

use App\Enums\SectionKind;
use App\Enums\VehicleType;
use App\Support\JourneySearchTerms;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Abschnitt eines Reisevorhabens (Hinfahrt, Fahrt vor Ort, Rückfahrt): entweder mit einer Tour aus dem Archiv oder mit eigenen
 * Angaben (Kilometer, Fahrzeit, Tage) ohne Route, zum Beispiel für eine Fahrt vor Ort.
 */
class JourneySection extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = ['journey_id', 'position', 'kind', 'title', 'pickup_place', 'destination', 'one_way', 'trip_id', 'tour_data', 'plan', 'loaded_km', 'drive_s', 'days', 'start_on', 'surcharge_percent', 'pricing', 'abroad', 'bus_no', 'ride_id', 'buses', 'price', 'drivers'];

    protected function casts(): array
    {
        // tour_data: eigene Kopie der Tour, wie sie beim Anlegen der Strecke war (siehe TourSnapshotService::tripData)
        return ['kind' => SectionKind::class, 'tour_data' => 'array', 'plan' => 'array', 'one_way' => 'boolean', 'abroad' => 'boolean', 'start_on' => 'date:Y-m-d', 'surcharge_percent' => 'float', 'loaded_km' => 'float', 'drive_s' => 'integer', 'days' => 'integer', 'bus_no' => 'integer', 'buses' => 'array', 'price' => 'float', 'drivers' => 'integer'];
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

    // ---------- Fahrt einer Reise (RideService) ----------

    /** Gehört zu einer Reise, die aus einzelnen Fahrten besteht. Einzelne Fahrten selbst haben keine Kennung. */
    public function isCollected(): bool
    {
        return $this->ride_id !== null;
    }

    /** Busse dieser Fahrt, über die ganze Reise nummeriert; nach Strecke genau einer. @return array<int, ?string> Nummer => Fahrzeugtyp */
    public function busTypes(): array
    {
        return (array) $this->buses;
    }

    /** @return list<int> */
    public function busNumbers(): array
    {
        return array_map(intval(...), array_keys($this->busTypes()));
    }

    /** Hin- und Rückfahrt in einem: Der km-Stand läuft von Betriebshof bis Betriebshof durch. */
    public function returnsHome(): bool
    {
        return $this->isCollected() && $this->kind === SectionKind::Hinfahrt && ($this->tour_data !== null ? ! empty($this->tour_data['round_trip']) : ! $this->one_way);
    }

    /**
     * Wann dieser Bus am Reiseziel steht: während seiner Hin- und Rückfahrt (`home`), oder zwischen „Nur hin“ und „Nur zurück“.
     *
     * @param  iterable<self>  $sections  Fahrten der Reise
     * @return list<array{id: string, title: string, pricing: ?string, home: bool, date_from: string, date_to: ?string}>
     */
    public static function stays(iterable $sections, int $bus): array
    {
        $mine = collect($sections)->filter(fn (self $s) => $s->isCollected() && $s->start_on !== null && in_array($bus, $s->busNumbers(), true))->sortBy('start_on');

        return $mine->filter(fn (self $s) => $s->kind === SectionKind::Hinfahrt)->map(function (self $s) use ($mine) {
            $end = $s->returnsHome() ? $s : $mine->first(fn (self $r) => $r->kind === SectionKind::Rueckfahrt && $r->start_on->gte($s->start_on));

            return ['id' => $s->id, 'title' => $s->title, 'pricing' => $s->pricing, 'home' => $s->returnsHome(), 'date_from' => $s->start_on->toDateString(), 'date_to' => $end?->endsOn()?->toDateString()];
        })->values()->all();
    }

    /** Ausflug, den alle seine Busse auf ihrer Hin- und Rückfahrt machen: Er wird mit ihr abgerechnet und hat keinen eigenen Preis. */
    public function isIncluded(): bool
    {
        if (! $this->isCollected() || $this->kind !== SectionKind::VorOrt) {
            return false;
        }
        $home = $this->others()->filter(fn (self $s) => $s->pricing === $this->pricing && $s->isHomeOf($this))->flatMap(fn (self $s) => $s->busNumbers())->all();

        return array_diff($this->busNumbers(), $home) === [];
    }

    /** Ist ein Bus dieser Hin- und Rückfahrt am Tag des Ausflugs mit ihr unterwegs? */
    public function isHomeOf(self $trip): bool
    {
        return $this->returnsHome() && $trip->kind === SectionKind::VorOrt && array_intersect($trip->busNumbers(), $this->busNumbers()) !== []
            && $this->start_on !== null && $trip->start_on !== null && $trip->start_on->betweenIncluded($this->start_on, $this->endsOn());
    }

    /**
     * Beginnt und endet der Einsatz am Betriebshof? Vor Ort nicht. Fährt der Bus nur eine Richtung, bleibt er am Ziel, wenn dieselbe Reise
     * ihn auch zurückbringt; geplante Leerfahrten zum Betriebshof gehen vor.
     *
     * @return array{bool, bool}
     */
    public function depots(int $bus): array
    {
        if ($this->kind === SectionKind::VorOrt) {
            return [false, false];
        }
        if (! $this->one_way || $this->returnsHome()) {
            return [true, true];
        }
        $legs = array_values($this->tour_data['legs'] ?? []);
        $away = $this->others()->contains(fn (self $s) => $s->kind === ($this->kind === SectionKind::Hinfahrt ? SectionKind::Rueckfahrt : SectionKind::Hinfahrt) && ! $s->returnsHome() && in_array($bus, $s->busNumbers(), true));

        return $this->kind === SectionKind::Hinfahrt
            ? [true, $legs !== [] && ! empty(end($legs)['empty']) || ! $away]
            : [$legs !== [] && ! empty($legs[0]['empty']) || ! $away, true];
    }

    /** Die Ausflüge, die mit dieser Hin- und Rückfahrt abgerechnet werden. @return Collection<int, self> */
    public function excursions(): Collection
    {
        return $this->returnsHome()
            ? $this->others()->filter(fn (self $s) => $s->pricing === $this->pricing && $this->isHomeOf($s) && $s->isIncluded())->values()
            : new Collection;
    }

    /** @return Collection<int, self> */
    private function others(): Collection
    {
        return self::where('journey_id', $this->journey_id)->whereNotNull('ride_id')->where('id', '!=', $this->id)->orderBy('position')->get();
    }

    /** Fehlt noch, woraus der Preis entsteht: die geplante Strecke, oder bei Festpreis der Betrag? */
    public function isUnpriced(): bool
    {
        return $this->isCollected() && $this->isFixedPrice() ? $this->price === null && ! $this->isIncluded() : $this->isByHand();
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

    /** Art der Fahrt für die Anzeige. Geplant gilt die Route, vorher, was eingetragen ist. */
    public function kindLabel(): string
    {
        if ($this->kind === SectionKind::VorOrt) {
            return 'Ausflug vor Ort';
        }
        if ($this->kind === SectionKind::Hinfahrt && $this->tour_data === null) {
            return $this->one_way ? 'Nur Hinfahrt' : 'Hin und zurück';
        }

        return $this->kind === SectionKind::Hinfahrt && ! empty($this->tour_data['round_trip']) ? 'Hin und zurück' : $this->kind->label();
    }

    /** Art und Bezeichnung in einer Zeile. Nennt die Bezeichnung die Art schon („Rückfahrt nach Ulm“, „Ausflug nach Hall“), steht sie nicht doppelt da. */
    public static function heading(string $kind, string $title): string
    {
        return preg_match('/^(Rückfahrt|Ausflug) nach /u', $title) ? $title : trim("$kind: $title");
    }

    public function journey(): BelongsTo
    {
        return $this->belongsTo(Journey::class);
    }

    /** Fahrzeugbedarf: dieselben Busse, zusammengefasst nach Typ. @return list<array{type: ?string, label: ?string, count: int}> */
    public function vehicles(): array
    {
        return collect($this->busTypes())->countBy(fn (?string $type) => (string) $type)->sortKeys()
            ->map(fn (int $count, string $type) => ['type' => $type ?: null, 'label' => VehicleType::tryFrom($type)?->label(), 'count' => $count])->values()->all();
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }
}
