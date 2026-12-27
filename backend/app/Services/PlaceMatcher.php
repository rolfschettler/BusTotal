<?php

namespace App\Services;

use App\Routing\Coordinate;
use App\Routing\GeocodeHit;
use App\Routing\PeliasHits;
use Illuminate\Support\Str;

/**
 * Die eine Regel, ob ein eingegebener Ort eindeutig, mehrdeutig oder nicht gefunden ist (docs/PLAN-ORTSSUCHE.md). Rechnet nur mit den
 * Treffern der Ortssuche und fragt selbst keinen Dienst. Im Zweifel mehrdeutig: Nachfragen ist besser als eine falsche Strecke.
 */
class PlaceMatcher
{
    /** Gleichnamige Orte bis zu dieser Entfernung sind derselbe Ort. */
    private const SAME_TOWN_KM = 3.0;

    /** Dasselbe für Adressen, Straßen und Einrichtungen */
    private const SAME_SPOT_KM = 0.3;

    /** Völlig gleich benannte Treffer im selben Kreis: Auswählen könnte sie niemand. */
    private const SAME_LABEL_KM = 15.0;

    /** So weit darf ein Ort ohne eigene PLZ von der Mitte des PLZ-Gebiets liegen (99 % der deutschen Ortsnamen liegen näher). */
    private const POSTAL_CODE_KM = 15.0;

    private const TOWN_LAYERS = [null, 'locality', 'localadmin', 'neighbourhood', 'borough'];

    /** Gebiete statt Orte */
    private const AREA_LAYERS = ['county', 'macrocounty', 'region', 'macroregion', 'country', 'dependency', 'empire', 'continent', 'ocean', 'marinearea'];

    /** Wörter, die einen Namenszusatz einleiten: „Neustadt an der Weinstraße“ ist auch „Neustadt“. */
    private const LINK = '(?:an|am|auf|bei|im|in|ob|unter|vor|zu|zur|der|dem|den)';

    /** Ländernamen (angeglichene Schreibweise) */
    private const COUNTRIES = [
        'deutschland' => 'DEU', 'oesterreich' => 'AUT', 'austria' => 'AUT', 'schweiz' => 'CHE', 'liechtenstein' => 'LIE', 'italien' => 'ITA', 'frankreich' => 'FRA',
        'spanien' => 'ESP', 'portugal' => 'PRT', 'polen' => 'POL', 'tschechien' => 'CZE', 'slowakei' => 'SVK', 'ungarn' => 'HUN', 'slowenien' => 'SVN', 'kroatien' => 'HRV',
        'niederlande' => 'NLD', 'holland' => 'NLD', 'belgien' => 'BEL', 'luxemburg' => 'LUX', 'daenemark' => 'DNK', 'schweden' => 'SWE', 'norwegen' => 'NOR',
        'finnland' => 'FIN', 'grossbritannien' => 'GBR', 'england' => 'GBR', 'irland' => 'IRL', 'rumaenien' => 'ROU', 'bulgarien' => 'BGR', 'griechenland' => 'GRC', 'serbien' => 'SRB',
    ];

    /** Kürzel gelten nur zwischen Kommas. BE, LU, FR und andere fehlen: Sie sind auch Kantone oder Bundesländer. */
    private const COUNTRY_CODES = ['d' => 'DEU', 'de' => 'DEU', 'a' => 'AUT', 'at' => 'AUT', 'ch' => 'CHE', 'it' => 'ITA', 'pl' => 'POL', 'cz' => 'CZE', 'hu' => 'HUN', 'nl' => 'NLD', 'dk' => 'DNK', 'hr' => 'HRV'];

    private const EUROPE = [
        'DEU', 'AUT', 'CHE', 'LIE', 'ITA', 'FRA', 'ESP', 'PRT', 'POL', 'CZE', 'SVK', 'HUN', 'SVN', 'HRV', 'NLD', 'BEL', 'LUX', 'DNK', 'SWE', 'NOR', 'FIN', 'GBR', 'IRL', 'ROU',
        'BGR', 'GRC', 'SRB', 'BIH', 'MNE', 'MKD', 'ALB', 'EST', 'LVA', 'LTU', 'MCO', 'SMR', 'AND', 'VAT', 'MLT', 'CYP', 'ISL', 'UKR', 'MDA', 'XKX',
    ];

    /** @var array<string, array<string, array{float, float}>>|null  Land => PLZ => Mitte des Gebiets */
    private static ?array $postalCodes = null;

    /** @param  list<GeocodeHit>  $hits  in der Reihenfolge des Dienstes, ohne geratene Treffer */
    public function match(string $query, array $hits): PlaceMatch
    {
        $usable = array_values(array_filter($hits, fn (GeocodeHit $h) => ! $this->isDistrictHit($h)));
        if ($usable === []) {
            return new PlaceMatch(PlaceMatch::NOT_FOUND, hits: $hits);
        }

        [$parts, $code, $country] = $this->parse($query);

        $named = array_values(array_filter($usable, fn (GeocodeHit $h) => $this->nameFits($parts, $h)));
        $fits = array_values(array_filter($named, fn (GeocodeHit $h) => $country === null || $h->country === null || $h->country === $country));
        $fits = $this->byPostalCode($fits, $code, $country);

        $options = $this->townFirst($this->distinct($this->preferNear($fits)));
        if (count($options) === 1) {
            return new PlaceMatch(PlaceMatch::UNIQUE, $options[0], hits: $this->first($options, $hits));
        }
        if ($options !== []) {
            return new PlaceMatch(PlaceMatch::AMBIGUOUS, options: $options, hits: $this->first($options, $hits));
        }

        $options = $this->distinct($this->preferNear($named ?: $usable));

        return new PlaceMatch(PlaceMatch::AMBIGUOUS,
            options: $options,
            reason: $named === [] && $this->unknownHouseNumber($parts, $usable) ? PlaceMatch::HOUSE_NUMBER : null,
            hits: $this->first($options, $hits));
    }

    /**
     * Alle Treffer, die passenden zuerst. Die übrigen bleiben dahinter wählbar: deutsche, europäische, andere, zuletzt Landkreise.
     *
     * @param  list<GeocodeHit>  $fitting
     * @param  list<GeocodeHit>  $hits
     * @return list<GeocodeHit>
     */
    private function first(array $fitting, array $hits): array
    {
        $rest = array_values(array_filter($hits, fn (GeocodeHit $h) => ! in_array($h, $fitting, true)));
        $rank = fn (GeocodeHit $h): int => match (true) {
            $this->isDistrictHit($h) => 3,
            $h->country === 'DEU' => 0,
            in_array($h->country, self::EUROPE, true) => 1,
            default => 2,
        };
        usort($rest, fn (GeocodeHit $a, GeocodeHit $b) => $rank($a) <=> $rank($b));

        return [...$fitting, ...$rest];
    }

    // ---------- Eingabe zerlegen ----------

    /**
     * Teile zwischen den Kommas in angeglichener Schreibweise, dazu Postleitzahl und genanntes Land.
     *
     * @return array{list<string>, ?string, ?string}
     */
    private function parse(string $query): array
    {
        $code = $country = null;
        // Fünfstellig (Deutschland) oder vierstellig vor einem Ortsnamen (Österreich, Schweiz), auch „D-89075“ und „A-6020“
        $pattern = '/(?<![\p{L}\d])(?:(DE?|AT?|CH)[-\s]\s?)?(\d{5}(?![\d\p{L}])|\d{4}(?=\s+\p{L}))/u';
        if (preg_match($pattern, $query, $m)) {
            $code = $m[2];
            $country = $m[1] === '' ? null : self::COUNTRY_CODES[strtolower($m[1])];
            $query = preg_replace($pattern, ' ', $query, 1);
        }

        $parts = array_values(array_filter(array_map(fn (string $p) => $this->normalize($p), explode(',', $query)), fn (string $p) => $p !== ''));

        // Land am Ende: eigener Teil („Villach, AT“) oder letztes Wort („Villach Österreich“). Nie der ganze Text („Luxemburg“).
        $last = array_key_last($parts);
        if ($last !== null) {
            $words = explode(' ', $parts[$last]);
            if ($last > 0 && $named = self::COUNTRIES[$parts[$last]] ?? self::COUNTRY_CODES[$parts[$last]] ?? null) {
                $country = $named;
                array_pop($parts);
            } elseif (count($words) > 1 && $named = self::COUNTRIES[end($words)] ?? null) {
                $country = $named;
                $parts[$last] = implode(' ', array_slice($words, 0, -1));
            }
        }

        return [$parts, $code, $country];
    }

    /** Gleiche Schreibweise für Eingabe und Treffer: klein, ohne Umlaute und Satzzeichen, Abkürzungen ausgeschrieben. */
    private function normalize(string $text): string
    {
        $t = mb_strtolower(trim($text));
        $t = preg_replace(
            ['/\ba\.\s*d\.\s*/u', '/\bv\.\s*d\.\s*/u', '/\ba\.\s*m\.?(?=$|\s|,)/u', '/\bb\.\s*/u', '/\bst\.\s*/u', '/str(?:\.|\b)/u', '/\bhbf\b\.?/u', '/\bbhf\b\.?/u'],
            ['an der ', 'vor der ', 'am main', 'bei ', 'sankt ', 'strasse ', 'hauptbahnhof', 'bahnhof'], $t);
        $t = Str::ascii($t, 'de');
        $t = preg_replace(['~(?<!\d)/|/(?!\d)|[^a-z0-9/]+~', '/\s+/'], ' ', strtolower($t));

        // „2 a“ und „2a“ sind dieselbe Hausnummer
        return trim(preg_replace('/(\d) ([a-z])(?= |$)/', '$1$2', trim($t)));
    }

    // ---------- Name ----------

    private function nameOf(GeocodeHit $h): string
    {
        return $h->name ?? trim(explode(',', $h->label)[0]);
    }

    /** Ein Gebiet (Landkreis, Bundesland) statt eines Ortes */
    private function isDistrictHit(GeocodeHit $h): bool
    {
        return in_array($h->layer, self::AREA_LAYERS, true) || PeliasHits::isDistrict($this->nameOf($h));
    }

    /** Suchmuster für einen Namen, bei dem Leerzeichen fehlen oder zusätzlich stehen dürfen: „haupt strasse“ und „hauptstrasse“. */
    private function loose(string $name): string
    {
        return implode(' ?', array_map(fn (string $c) => preg_quote($c, '~'), str_split(str_replace(' ', '', $name))));
    }

    /** @param  list<string>  $parts */
    private function nameFits(array $parts, GeocodeHit $h): bool
    {
        if ($parts === []) {
            return false;
        }

        return ($h->layer === 'address' && $this->addressFits($parts, $h)) || $this->placeFits($parts, $h);
    }

    /**
     * Straße und Hausnummer stehen genau so im Text, und der übrige Text ist der Ort. Der Ort darf einen Ortsteil tragen („Dresden-Cotta“).
     *
     * @param  list<string>  $parts
     */
    private function addressFits(array $parts, GeocodeHit $h): bool
    {
        if ($h->street === null || $h->houseNumber === null) {
            return false;
        }
        $address = '~(?<= )'.$this->loose($this->normalize($h->street)).' '.preg_quote($this->normalize($h->houseNumber), '~').'(?= )~';

        foreach ($parts as $i => $part) {
            if (! preg_match($address, " $part ")) {
                continue;
            }
            $rest = array_filter([...array_slice($parts, 0, $i), trim(preg_replace(['~ +~', $address], [' ', ''], " $part ")), ...array_slice($parts, $i + 1)], fn (string $p) => $p !== '');

            return collect($rest)->every(fn (string $p) => $this->isArea($p, $h, true));
        }

        return false;
    }

    /**
     * Ort, Straße oder Einrichtung: der Name allein, oder mit dem Ort dahinter („Europa-Park Rust“, „Neustadt, Ostholstein“).
     *
     * @param  list<string>  $parts
     */
    private function placeFits(array $parts, GeocodeHit $h): bool
    {
        $whole = implode(' ', $parts);
        $town = in_array($h->layer, self::TOWN_LAYERS, true);
        if ($this->sameName($whole, $this->nameOf($h), $town)) {
            return true;
        }
        if (count($parts) > 1 && $this->sameName($parts[0], $this->nameOf($h), $town) && collect(array_slice($parts, 1))->every(fn (string $p) => $this->isArea($p, $h))) {
            return true;
        }

        $name = $this->normalize($this->nameOf($h));
        if ($name !== '' && preg_match('~^'.$this->loose($name).' (.+)$~', $whole, $m) && $this->isArea($m[1], $h)) {
            return true;
        }

        // Andere Reihenfolge bei Einrichtungen: „Hauptbahnhof Ulm“, „Rust Europa-Park“
        $words = function (string $s): array {
            $w = explode(' ', $s);
            sort($w);

            return $w;
        };

        return ! $town && in_array($words($whole), [$words($name), $words($name.' '.$this->normalize((string) $h->city))], true);
    }

    /** Derselbe Name, bei Orten auch ohne Zusatz: „Neustadt“ meint „Neustadt an der Weinstraße“, „Neustadt (Hessen)“ und „Bad Neustadt“. */
    private function sameName(string $typed, string $name, bool $town): bool
    {
        $full = $this->normalize($name);
        if ($typed !== '' && str_replace(' ', '', $typed) === str_replace(' ', '', $full)) {
            return true;
        }
        if (! $town || $typed === '') {
            return false;
        }
        $bare = fn (string $s): string => trim(preg_replace('/\s+/', ' ', preg_replace('/\b'.self::LINK.'\b/', ' ', $s)));
        $base = $this->normalize(preg_replace('/\([^)]*\)/u', ' ', $name));

        return $typed === $base
            || ($bare($typed) !== '' && $bare($typed) === $bare($full))
            || (bool) preg_match('/^(bad )?'.preg_quote($typed, '/').'( '.self::LINK.' .+)?$/', $base);
    }

    /** Nennt der Text den Ort, die Gemeinde, den Kreis oder das Land des Treffers? $withDistrict: auch „Ort-Ortsteil“ */
    private function isArea(string $text, GeocodeHit $h, bool $withDistrict = false): bool
    {
        foreach (array_filter([$h->city, $h->localAdmin, $h->neighbourhood, $h->borough]) as $town) {
            $name = $this->normalize($town);
            if ($this->sameName($text, $town, true)
                || ($withDistrict && str_starts_with($text, "$name ") && ! preg_match('/^'.self::LINK.' /', substr($text, strlen($name) + 1)))) {
                return true;
            }
        }
        $county = fn (string $s): string => preg_replace('/^(landkreis|kreis|bezirk) /', '', $this->normalize($s));
        $areas = array_map($county, array_filter([$h->county, $h->region, ...array_slice(explode(',', $h->label), 1)]));

        return in_array($county($text), $areas, true);
    }

    /**
     * Kennt der Dienst die Straße, aber nicht die eingegebene Hausnummer?
     *
     * @param  list<string>  $parts
     * @param  list<GeocodeHit>  $hits
     */
    private function unknownHouseNumber(array $parts, array $hits): bool
    {
        $found = false;
        foreach ($hits as $h) {
            $street = $this->normalize((string) $h->street);
            if ($street === '' || ! preg_match('~(?:^| )'.$this->loose($street).' (\d\S*)~', implode(' ', $parts), $m)) {
                continue;
            }
            if ($h->houseNumber !== null && $this->normalize($h->houseNumber) === $m[1]) {
                return false;
            }
            $found = true;
        }

        return $found;
    }

    // ---------- Postleitzahl, Land, Entfernung ----------

    /**
     * Treffer mit widersprechender PLZ fallen weg. Wird einer durch die PLZ bestätigt, gelten nur noch die bestätigten.
     *
     * @param  list<GeocodeHit>  $hits
     * @return list<GeocodeHit>
     */
    private function byPostalCode(array $hits, ?string $code, ?string $country): array
    {
        if ($code === null) {
            return $hits;
        }
        $confirmed = $open = [];
        foreach ($hits as $h) {
            $fits = $this->postalCodeFits($h, $code, $country);
            if ($fits === true) {
                $confirmed[] = $h;
            } elseif ($fits === null) {
                $open[] = $h;
            }
        }

        return $confirmed ?: $open;
    }

    /** true: bestätigt, false: widerspricht, null: Die PLZ sagt nichts aus. */
    private function postalCodeFits(GeocodeHit $h, string $code, ?string $country): ?bool
    {
        if ($h->postalCode !== null) {
            return $h->postalCode === $code;
        }

        self::$postalCodes ??= require dirname(__DIR__, 2).'/resources/geo/postal-codes.php';
        $countries = strlen($code) === 5 ? ['DEU'] : ['AUT', 'CHE'];
        if ($country !== null) {
            $countries = array_intersect($countries, [$country]);
        }
        if (! collect($countries)->contains(fn (string $c) => isset(self::$postalCodes[$c][$code]))) {
            return null;
        }
        if (! in_array($h->country, $countries, true)) {
            // In den drei Ländern der Liste passt schon die Stellenzahl nicht; über andere Länder weiß die Liste nichts.
            return isset(self::$postalCodes[$h->country]) ? false : null;
        }
        $center = self::$postalCodes[$h->country][$code] ?? null;

        return $center !== null && $this->km(new Coordinate(...$center), $h->coordinate) <= self::POSTAL_CODE_KM;
    }

    /**
     * Deutsche Treffer vor europäischen vor allen anderen. Steht ein europäischer Ort beim Dienst vor allen deutschen, bleiben beide zur Wahl.
     *
     * @param  list<GeocodeHit>  $hits
     * @return list<GeocodeHit>
     */
    private function preferNear(array $hits): array
    {
        $german = array_values(array_filter($hits, fn (GeocodeHit $h) => $h->country === 'DEU'));
        $europe = array_values(array_filter($hits, fn (GeocodeHit $h) => in_array($h->country, self::EUROPE, true)));
        $foreignFirst = $europe !== [] && $hits[0] === $europe[0] && $hits[0]->country !== 'DEU';

        return ($german !== [] && ! $foreignFirst ? $german : $europe) ?: $hits;
    }

    /**
     * Passt genau eine Stadt oder Gemeinde und sonst nur gleichnamige Ortsteile anderer Gemeinden, ist die Stadt gemeint: „Ulm“ ist nicht der
     * Ortsteil Ulm in Greifenstein. Den Ortsteil findet man mit PLZ oder Gemeinde.
     *
     * @param  list<GeocodeHit>  $hits
     * @return list<GeocodeHit>
     */
    private function townFirst(array $hits): array
    {
        $towns = array_values(array_filter($hits, fn (GeocodeHit $h) => in_array($h->layer, ['locality', 'localadmin'], true)));
        $districts = array_filter($hits, fn (GeocodeHit $h) => in_array($h->layer, ['neighbourhood', 'borough'], true));

        return count($towns) === 1 && count($districts) === count($hits) - 1 ? $towns : $hits;
    }

    /**
     * Nahe gleichnamige Treffer zusammenfassen, der erste gilt.
     *
     * @param  list<GeocodeHit>  $hits
     * @return list<GeocodeHit>
     */
    private function distinct(array $hits): array
    {
        $out = [];
        foreach ($hits as $h) {
            foreach ($out as $known) {
                $km = $this->km($known->coordinate, $h->coordinate);
                $towns = in_array($h->layer, self::TOWN_LAYERS, true) && in_array($known->layer, self::TOWN_LAYERS, true);
                $sameName = $this->normalize($this->nameOf($known)) === $this->normalize($this->nameOf($h));
                if (($sameName && $km <= ($towns ? self::SAME_TOWN_KM : self::SAME_SPOT_KM)) || ($known->label === $h->label && $km <= self::SAME_LABEL_KM)) {
                    continue 2;
                }
            }
            $out[] = $h;
        }

        return $out;
    }

    private function km(Coordinate $a, Coordinate $b): float
    {
        $x = deg2rad($b->lon - $a->lon) * cos(deg2rad(($a->lat + $b->lat) / 2));
        $y = deg2rad($b->lat - $a->lat);

        return 6371 * sqrt($x * $x + $y * $y);
    }
}
