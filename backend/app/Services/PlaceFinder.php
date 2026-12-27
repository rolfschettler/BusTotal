<?php

namespace App\Services;

use App\Routing\GeocodingProvider;
use App\Routing\RoutingException;

/**
 * Sucht einen Ort und entscheidet, ob er eindeutig ist: DER Weg für alle Stellen (Streckenplanung, Betriebshof, später der Angebotsdienst).
 * Nie den ersten Treffer der Ortssuche direkt nehmen. Kostet höchstens eine Anfrage je Text, der Zwischenspeicher liegt beim Dienst.
 */
class PlaceFinder
{
    /** So viele Treffer wie möglich: Die Regel braucht Auswahl. Es bleibt bei einer Anfrage. */
    private const ALL = 10;

    public function __construct(private readonly GeocodingProvider $provider, private readonly PlaceMatcher $matcher) {}

    /** @throws RoutingException wenn der Dienst nicht antwortet, nicht eingerichtet ist oder sein Kontingent erreicht ist */
    public function find(string $query): PlaceMatch
    {
        return $this->matcher->match($query, $this->provider->search($query, self::ALL));
    }

    /** Kurzname des Dienstes für gespeicherte Orte */
    public function source(): string
    {
        return strtolower(class_basename($this->provider));
    }
}
