<?php

namespace App\Services;

use App\Exceptions\AmbiguousPlaceException;
use App\Models\Place;
use App\Routing\GeocodeHit;
use App\Routing\RoutingException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * Macht aus einer Adresse einen gespeicherten Ort (places). DIE Stelle, die den Adressdienst für gespeicherte Datensätze anruft:
 * Eine Adresse, die schon einmal gesucht wurde (auch von einem anderen Datensatz), kostet keine Anfrage mehr. Das schont das
 * gemeinsame Kontingent des Dienstes (siehe docs/STRECKENPLANUNG.md).
 *
 * Nicht für Eingaben, die nicht gespeichert werden (Halte der Streckenplanung): Dort können Adressen von Privatpersonen stehen.
 */
class PlaceResolver
{
    public function __construct(private readonly PlaceFinder $finder) {}

    /**
     * Setzt den Ort eines Datensatzes (Modell mit `HasPlace`), wenn nötig. Speichern muss der Aufrufer.
     *
     * @param  string  $field  Feld, das bei "nicht gefunden" und "mehrdeutig" als fehlerhaft gemeldet wird
     * @param  array{query: string, lat: float, lon: float}|null  $choice  vom Benutzer gewählter Treffer, wenn die Adresse mehrdeutig war
     *
     * @throws ValidationException wenn zur Adresse kein Ort gefunden wird
     * @throws AmbiguousPlaceException wenn mehrere Orte passen oder keiner sicher
     * @throws RoutingException wenn der Dienst nicht antwortet, nicht eingerichtet ist oder sein Kontingent erreicht ist
     */
    public function assign(Model $record, string $field = 'address', ?array $choice = null): void
    {
        if ($choice === null && ! $record->needsPlace()) {
            return;
        }

        $query = trim((string) $record->placeQuery());
        // Adresse entfernt: Der alte Ort gehört nicht mehr dazu.
        $record->place_id = $query === '' ? null : ($choice ? $this->chosen($choice, $field) : $this->resolve($query, $field))->id;
        $record->unsetRelation('place');
    }

    /** Der Ort zu einer Adresse: aus der Datenbank, sonst einmal beim Dienst gesucht und gespeichert. */
    public function resolve(string $query, string $field = 'address'): Place
    {
        $key = $this->key($query);

        if ($known = Place::where('lookup_key', $key)->first()) {
            return $known;
        }

        $match = $this->finder->find($query);
        if ($match->status === PlaceMatch::NOT_FOUND) {
            throw ValidationException::withMessages([$field => [$match->message()]]);
        }
        if ($match->place === null) {
            throw new AmbiguousPlaceException($match, $field);
        }

        return $this->store($key, $query, $match->place);
    }

    /**
     * Der Treffer, den der Benutzer gewählt hat. Er gilt nur, wenn die eigene Suche des Servers ihn geliefert hat: Der Browser kann keine
     * beliebige Lage vorgeben. Der Schlüssel enthält die Koordinaten, damit die Wahl nicht still für andere Datensätze mit derselben
     * Adresse gilt.
     *
     * @param  array{query: string, lat: float, lon: float}  $choice
     */
    private function chosen(array $choice, string $field): Place
    {
        foreach ($this->finder->find($choice['query'])->hits as $hit) {
            if (abs($hit->coordinate->lat - $choice['lat']) < 1e-5 && abs($hit->coordinate->lon - $choice['lon']) < 1e-5) {
                return $this->store($this->spotKey($hit->label, $hit->coordinate->lat, $hit->coordinate->lon), $hit->label, $hit);
            }
        }

        throw ValidationException::withMessages([$field => ['Der gewählte Ort wurde nicht mehr gefunden. Bitte suchen Sie ihn noch einmal.']]);
    }

    private function store(string $key, string $query, GeocodeHit $hit): Place
    {
        if ($known = Place::where('lookup_key', $key)->first()) {
            return $known;
        }

        try {
            return Place::create([
                'lookup_key' => $key,
                'query' => mb_substr(trim($query), 0, 255),
                'label' => mb_substr($hit->label, 0, 255),
                'lat' => $hit->coordinate->lat,
                'lon' => $hit->coordinate->lon,
                'postal_code' => $hit->postalCode,
                'city' => $hit->city,
                'country' => $hit->country,
                'source' => $this->finder->source(),
                'geocoded_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Eine gleichzeitige Anfrage hat dieselbe Adresse gerade gespeichert: deren Ort nehmen.
            return Place::where('lookup_key', $key)->firstOrFail();
        }
    }

    /**
     * Speichert einen Ort, den die Oberfläche schon gefunden hat (Halt einer Tour), ohne den Dienst anzurufen.
     * Der Schlüssel enthält die Koordinaten: Ein Browser kann so keinen vorhandenen Ort ändern oder einem Betriebshof
     * unterschieben, gleiche Angaben ergeben denselben Ort.
     */
    public function remember(string $label, float $lat, float $lon): Place
    {
        $key = $this->spotKey($label, $lat, $lon);

        if ($known = Place::where('lookup_key', $key)->first()) {
            return $known;
        }

        try {
            return Place::create([
                'lookup_key' => $key,
                'query' => mb_substr(trim($label), 0, 255),
                'label' => mb_substr(trim($label), 0, 255),
                'lat' => $lat,
                'lon' => $lon,
                'source' => $this->finder->source(),
                'geocoded_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return Place::where('lookup_key', $key)->firstOrFail();
        }
    }

    /** Schlüssel eines Ortes mit fester Lage */
    private function spotKey(string $label, float $lat, float $lon): string
    {
        return sha1('stop:'.mb_strtolower(preg_replace('/\s+/u', ' ', trim($label))).'|'.round($lat, 5).'|'.round($lon, 5));
    }

    /** Gleiche Adressen mit anderer Groß- und Kleinschreibung oder zusätzlichen Leerzeichen sind derselbe Ort. */
    private function key(string $query): string
    {
        return sha1(mb_strtolower(preg_replace('/\s+/u', ' ', trim($query))));
    }
}
