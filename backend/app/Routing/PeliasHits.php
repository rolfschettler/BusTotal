<?php

namespace App\Routing;

/** Liest die Antwort der Ortssuche (Pelias): zuerst in einfache Zeilen für den Zwischenspeicher, daraus in Treffer. */
final class PeliasHits
{
    /** Treffer mit geringerer Sicherheit gelten als geraten und werden nicht angeboten. */
    private const MIN_CONFIDENCE = 0.5;

    /** Landkreise und Ähnliches stehen in den Daten zum Teil als Ort, gemeint ist aber fast immer die Stadt. */
    private const DISTRICT = '/^(Landkreis|Stadtkreis|Kreis|Kreisfreie Stadt|Regierungsbezirk|Bezirk)\s/u';

    public static function isDistrict(string $name): bool
    {
        return (bool) preg_match(self::DISTRICT, $name);
    }

    /**
     * Nur Arrays: Eigene Klassen lassen sich aus dem Zwischenspeicher nicht zurücklesen.
     *
     * @param  array<string, mixed>  $json
     * @return list<array<string, mixed>>
     */
    public static function rows(array $json): array
    {
        $rows = [];
        foreach ($json['features'] ?? [] as $f) {
            $coords = $f['geometry']['coordinates'] ?? null;
            $p = $f['properties'] ?? [];
            if (! is_array($coords) || count($coords) < 2 || ! isset($p['label'])) {
                continue;
            }
            $rows[] = [
                'label' => (string) $p['label'],
                'lat' => (float) $coords[1],
                'lon' => (float) $coords[0],
                'postal_code' => $p['postalcode'] ?? null,
                'city' => $p['locality'] ?? $p['localadmin'] ?? null,
                'country' => $p['country_a'] ?? null,
                'name' => $p['name'] ?? null,
                'layer' => $p['layer'] ?? null,
                'street' => $p['street'] ?? null,
                'house_number' => $p['housenumber'] ?? null,
                'neighbourhood' => $p['neighbourhood'] ?? null,
                'borough' => $p['borough'] ?? null,
                'local_admin' => $p['localadmin'] ?? null,
                'county' => $p['county'] ?? null,
                'region' => $p['region'] ?? null,
                // Wie sicher der Dienst ist (0 bis 1). Bei einer unbekannten Adresse rät er sonst irgendeinen Ort mit ähnlichem Namen.
                'confidence' => isset($p['confidence']) ? (float) $p['confidence'] : null,
            ];
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<GeocodeHit>
     */
    public static function toHits(array $rows): array
    {
        // Ratetreffer weglassen: Kennt der Dienst eine Adresse nicht ("Senden-Ay"), liefert er Gebiete wie "Irrawaddy, Myanmar" mit
        // Sicherheit 0,3. Besser "nichts gefunden" (der Nutzer schreibt genauer) als eine Strecke nach Myanmar. Ohne Angabe gilt ein Treffer.
        $rows = array_values(array_filter($rows, fn (array $r) => ($r['confidence'] ?? 1.0) >= self::MIN_CONFIDENCE));

        // Verwaltungsbezirke stehen bei "88400 Biberach" ganz oben. Sie rutschen ans Ende (bleiben wählbar), sonst bleibt die Reihenfolge des Dienstes.
        usort($rows, fn (array $a, array $b) => self::isDistrict($a['label']) <=> self::isDistrict($b['label']));

        $count = array_count_values(array_column($rows, 'label'));

        return array_map(function (array $r) use ($count) {
            // Gleich lautende Treffer („Biberach, BW, Deutschland“ gibt es dreimal) bekommen den Kreis dazu, sonst kann niemand wählen.
            $label = $count[$r['label']] > 1 && ! empty($r['county']) && $r['county'] !== $r['name']
                ? preg_replace_callback('/^[^,]+/u', fn ($m) => $m[0].' ('.$r['county'].')', $r['label'], 1)
                : $r['label'];

            return new GeocodeHit($label, new Coordinate($r['lat'], $r['lon']), $r['postal_code'], $r['city'], $r['country'], $r['name'], $r['layer'],
                $r['street'], $r['house_number'], $r['neighbourhood'], $r['borough'], $r['local_admin'], $r['county'], $r['region']);
        }, $rows);
    }
}
