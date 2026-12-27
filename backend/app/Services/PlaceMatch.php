<?php

namespace App\Services;

use App\Routing\GeocodeHit;

/** Ergebnis der Ortsregel (PlaceMatcher) zu einem eingegebenen Text. */
final readonly class PlaceMatch
{
    public const UNIQUE = 'unique';

    public const AMBIGUOUS = 'ambiguous';

    public const NOT_FOUND = 'not_found';

    /** Grund für „mehrdeutig“: Die Straße ist bekannt, die Hausnummer nicht. */
    public const HOUSE_NUMBER = 'house_number';

    /**
     * @param  GeocodeHit|null  $place  der Ort, nur bei „eindeutig“
     * @param  list<GeocodeHit>  $options  Treffer zur Wahl, nur bei „mehrdeutig“
     * @param  list<GeocodeHit>  $hits  alle Treffer der Suche, die passenden zuerst (für „Ort suchen“)
     */
    public function __construct(
        public string $status,
        public ?GeocodeHit $place = null,
        public array $options = [],
        public ?string $reason = null,
        public array $hits = [],
    ) {}

    /** Was der Benutzer tun soll (leer bei „eindeutig“). */
    public function message(): string
    {
        return match (true) {
            $this->status === self::NOT_FOUND => 'Zu dieser Adresse wurde kein Ort gefunden. Bitte anders schreiben, zum Beispiel mit Straße, Postleitzahl und Ort.',
            $this->reason === self::HOUSE_NUMBER => 'Die Hausnummer ist nicht bekannt. Bitte wählen Sie den passenden Treffer.',
            $this->status === self::AMBIGUOUS && count($this->options) === 1 => 'Der Ort ist nicht sicher erkannt. Bitte wählen Sie ihn aus oder suchen Sie anders.',
            $this->status === self::AMBIGUOUS => 'Mehrere Orte passen. Bitte wählen Sie den richtigen.',
            default => '',
        };
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'place' => $this->place?->toArray(),
            'options' => array_map(fn (GeocodeHit $h) => $h->toArray(), $this->options),
            'reason' => $this->reason,
            'message' => $this->message(),
        ];
    }
}
