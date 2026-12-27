<?php

namespace App\Support;

/**
 * Kurze Ortsnamen aus einer Adresse. Bei einer Straße zählt der Ort, sonst erkennt niemand, wohin die Fahrt geht:
 * „Messering 6, 01067 Dresden“ → „Dresden“. Dieselbe Regel steht im Frontend (route-planning-view.ts, `cityOf` und `routeTitle`).
 */
final class PlaceName
{
    private const REGION = '/^((Landkreis|Kreis|Bezirk) .+|[A-Z]{2,3}|Slo|Deutschland|Österreich|Schweiz|Italien|Slowenien|Frankreich|Tschechien|Polen|Niederlande|Belgien|Luxemburg|Dänemark|Ungarn|Kroatien'
        .'|Baden-Württemberg|Bayern|Brandenburg|Hessen|Mecklenburg-Vorpommern|Niedersachsen|Nordrhein-Westfalen|Rheinland-Pfalz|Saarland|Sachsen|Sachsen-Anhalt|Schleswig-Holstein|Thüringen'
        .'|Vorarlberg|Tirol|Kärnten|Steiermark|Oberösterreich|Niederösterreich|Burgenland)$/u';

    private const ZIP = '/^(?:[A-Z]{1,2}-)?\d{4,5}\s+(?=\D)/u';

    /** Ort, bei einem Ziel ohne Straße mit seinem Namen: „Dom, Regensburg,BY“ → „Dom, Regensburg“ */
    public static function town(string $label): string
    {
        $parts = self::parts($label);
        $first = $parts[0] ?? '';
        if (preg_match(self::ZIP, $first)) {
            return preg_replace(self::ZIP, '', $first);
        }
        $rest = array_slice($parts, 1);
        $zip = array_values(preg_grep(self::ZIP, $rest))[0] ?? null;
        $town = $zip !== null ? preg_replace(self::ZIP, '', $zip) : ($rest[0] ?? '');
        if (self::isStreet($first)) {
            return $town !== '' ? $town : $first;
        }
        if ($town === '' || ($zip === null && preg_match(self::REGION, $town)) || self::isStreet($town) || str_contains(mb_strtolower($first), mb_strtolower($town))) {
            return $first;
        }

        return "$first, $town";
    }

    /** Für den Fahrer: Straße und Ort, ohne Postleitzahl und Land */
    public static function short(string $label): string
    {
        $first = self::parts($label)[0] ?? '';
        $town = self::town($label);

        return self::isStreet($first) && $town !== $first ? "$first, $town" : $town;
    }

    /**
     * Steht in einer Bezeichnung „Von – Nach“ nur die Straße, kommt der Ort aus den Halten dafür hinein. Eigene Namen bleiben.
     *
     * @param  list<array{label: string}>  $stops  Halte der Tour; ein Rückweg zum Start steht nicht darin
     */
    public static function improve(string $title, array $stops): string
    {
        $sides = explode(' – ', $title);
        if (count($sides) !== 2 || count($stops) < 2) {
            return $title;
        }
        $labels = [(string) $stops[0]['label'], (string) $stops[count($stops) - 1]['label']];
        $changed = false;
        foreach ($sides as $i => $side) {
            if (self::isStreet($side) || $side === (self::parts($labels[$i])[0] ?? '')) {
                $changed = $changed || self::town($labels[$i]) !== $side;
                $sides[$i] = self::town($labels[$i]);
            }
        }
        if (! $changed) {
            return $title;
        }

        return mb_substr($sides[0] === $sides[1] ? (self::parts($labels[0])[0]).' – '.(self::parts($labels[1])[0]).", $sides[0]" : implode(' – ', $sides), 0, 150);
    }

    private static function isStreet(string $part): bool
    {
        return preg_match('/\D\s*\d+\s*[a-z]?([\/-]\d+\s*[a-z]?)?$|(straße|strasse|str\.|weg|platz|allee|gasse)$/iu', $part) === 1;
    }

    /** @return list<string> */
    private static function parts(string $label): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $label)), fn (string $p) => $p !== ''));
    }
}
