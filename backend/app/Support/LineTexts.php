<?php

namespace App\Support;

/**
 * Berechnete Positionen nennen, wie ihr Betrag entstanden ist („Anzahlung 30 %“, „Zuschlag 10 %“, „100 km mit Fahrgästen“). Ändert
 * jemand den Betrag, stimmt diese Angabe nicht mehr. Dann entfällt sie: Ein Beleg darf sich nie selbst widersprechen. Eigene Texte
 * bleiben unberührt.
 */
class LineTexts
{
    /** Positionen, auf die Zuschläge und Mindestpreis rechnen (StandardPriceCalculator) */
    private const BASE = ['Fahrstrecke', 'Fahrerzeit', 'Tagespauschale', 'Übernachtung Fahrer'];

    /** Angaben zur Menge */
    private const QUANTITY_NOTES = '/^([\d.,]+ km mit Fahrgästen, [\d.,]+ km Leerfahrt zu \d+ %|[\d.,]+ Std\. Lenkzeit laut Planung × \d+ Fahrer|\d+ Tage? je Bus, einschließlich Wartezeit|\d+ (?:Nacht|Nächte) × \d+ Fahrer|Nach gefahrenen Kilometern: .*)$/u';

    /**
     * „Anzahlung 30 % auf …“ nur, wenn der Betrag wirklich dieser Anteil am Auftrag ist.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  list<array{rate: string, net: string}>  $groups  Netto des Auftrags je Steuersatz
     * @return list<array<string, mixed>>
     */
    public static function advance(array $lines, array $groups): array
    {
        return array_map(function (array $line) use ($groups) {
            if (! preg_match('/^Anzahlung ([\d.,]+) % auf (.+)$/u', (string) $line['title'], $m)) {
                return $line;
            }
            $percent = (float) str_replace(',', '.', $m[1]);
            $group = collect($groups)->first(fn (array $g) => abs((float) $g['rate'] - (float) $line['tax_rate']) < 0.005);
            $share = $group === null ? null : (int) round((float) $group['net'] * $percent);

            return $share === self::cents($line) ? $line : ['title' => 'Anzahlung auf '.$m[2]] + $line;
        }, $lines);
    }

    /**
     * Angaben zur Berechnung, die nach einer Änderung nicht mehr gelten.
     *
     * @param  list<array<string, mixed>>  $before  bisherige Positionen
     * @param  list<array<string, mixed>>  $after  neue Positionen
     * @param  bool  $minimumCalculated  Der Ausgleich zum Mindestpreis ist schon neu berechnet
     * @return list<array<string, mixed>>
     */
    public static function calculated(array $before, array $after, bool $minimumCalculated = false): array
    {
        return array_map(function (array $line) use ($before, $after, $minimumCalculated) {
            $title = (string) $line['title'];
            $notes = explode(' · ', (string) ($line['description'] ?? ''));
            $same = array_filter($before, fn (array $b) => $b['title'] === $title && (string) $b['description'] === (string) ($line['description'] ?? ''));
            $changed = fn (callable $value) => $same !== [] && ! collect($same)->contains(fn (array $b) => abs($value($b) - $value($line)) < 0.0005);

            if ($changed(fn (array $l) => (float) $l['quantity'])) {
                $notes = preg_grep(self::QUANTITY_NOTES, $notes, PREG_GREP_INVERT);
            }
            // Aufgeteilt in Inland und Ausland: Der Anteil ergibt den geänderten Betrag nicht mehr. Nur bei dieser Position selbst,
            // das Aufteilen benennt die Grundpositionen um und sieht sonst wie eine Änderung aus.
            if ($changed(self::cents(...))) {
                $notes = preg_grep('/^Anteil (?:Inland|Ausland): .*, aus .* €$/u', $notes, PREG_GREP_INVERT);
            }
            // Zuschlag und Ausgleich hängen auch an den übrigen Positionen ihrer Strecke
            if ($changed(self::cents(...)) || self::base($before, $line) !== self::base($after, $line)) {
                if (preg_match('/^Zuschlag [\d.,]+ %$/u', $title)) {
                    $line['title'] = 'Zuschlag';
                }
                $notes = preg_replace('/, [\d.,]+ % auf den Tagesanteil$/u', '', $notes);
                if (! $minimumCalculated) {
                    $notes = preg_grep('/^Auf den Mindestpreis von .* aufgefüllt$/u', $notes, PREG_GREP_INVERT);
                }
            }

            $text = implode(' · ', $notes);

            return $text === (string) ($line['description'] ?? '') ? $line : ['description' => $text !== '' ? $text : null] + $line;
        }, $after);
    }

    /** Beschreibung ohne die Angabe, wie sich die Menge ergibt */
    public static function withoutQuantityNote(string $description): string
    {
        return implode(' · ', preg_grep(self::QUANTITY_NOTES, explode(' · ', $description), PREG_GREP_INVERT));
    }

    /** Summe, auf die Zuschlag und Mindestpreis dieser Position rechnen: dieselbe Strecke, derselbe Fahrzeugtyp */
    private static function base(array $lines, array $of): int
    {
        return array_sum(array_map(self::cents(...), array_filter($lines, fn (array $l) => in_array($l['title'], self::BASE, true)
            && ($l['journey_section_id'] ?? null) === ($of['journey_section_id'] ?? null) && ($l['vehicle_type'] ?? null) === ($of['vehicle_type'] ?? null))));
    }

    private static function cents(array $line): int
    {
        return (int) round((float) $line['quantity'] * (float) $line['unit_price'] * 100);
    }
}
