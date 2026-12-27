<?php

namespace App\Routing;

/** Ein Treffer der Adresssuche. Die Angaben ab `name` braucht nur die Ortsregel (PlaceMatcher), sie gehen nicht an den Browser. */
final readonly class GeocodeHit
{
    public function __construct(
        public string $label,
        public Coordinate $coordinate,
        public ?string $postalCode = null,
        public ?string $city = null,
        public ?string $country = null,
        /** Name des Treffers ohne Ort und Land („Europa-Park“) */
        public ?string $name = null,
        /** Art beim Dienst: address, street, venue, locality, localadmin, neighbourhood, county … */
        public ?string $layer = null,
        public ?string $street = null,
        public ?string $houseNumber = null,
        /** Ortsteil und Stadtbezirk */
        public ?string $neighbourhood = null,
        public ?string $borough = null,
        /** Gemeinde, zu der der Ort gehört */
        public ?string $localAdmin = null,
        public ?string $county = null,
        public ?string $region = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['label' => $this->label, 'postal_code' => $this->postalCode, 'city' => $this->city, 'country' => $this->country] + $this->coordinate->toArray();
    }
}
