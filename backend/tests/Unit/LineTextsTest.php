<?php

namespace Tests\Unit;

use App\Support\LineTexts;
use PHPUnit\Framework\TestCase;

/** Angaben zur Berechnung in den Positionen dürfen dem Betrag nie widersprechen. */
class LineTextsTest extends TestCase
{
    private function lines(): array
    {
        $line = fn (string $title, ?string $note, string $quantity, string $price) => ['title' => $title, 'description' => trim('Hinfahrt: Ulm · Bus 1'.($note ? " · $note" : '')),
            'quantity' => $quantity, 'unit_price' => $price, 'journey_section_id' => 's1', 'vehicle_type' => 'reisebus'];

        return [
            $line('Fahrstrecke', '300 km mit Fahrgästen, 40 km Leerfahrt zu 50 %', '320.000', '2.00'),
            $line('Fahrerzeit', '5,00 Std. Lenkzeit laut Planung × 1 Fahrer', '5.000', '30.00'),
            $line('Mindestpreis-Ausgleich', 'Auf den Mindestpreis von 900,00 € aufgefüllt', '1.000', '110.00'),
            $line('Zuschlag Sonntag', '1 von 2 Tagen (So 14.02.), 50 % auf den Tagesanteil', '1.000', '225.00'),
            $line('Zuschlag 10 %', null, '1.000', '90.00'),
        ];
    }

    private function change(int $index, array $values, bool $minimum = false): array
    {
        $after = $this->lines();
        $after[$index] = $values + $after[$index];

        return LineTexts::calculated($this->lines(), $after, $minimum);
    }

    public function test_ohne_aenderung_bleibt_alles(): void
    {
        // Das Formular schickt Zahlen ohne Nachkommastellen
        $this->assertSame($this->lines()[0]['description'], $this->change(0, ['quantity' => 320, 'unit_price' => '2'])[0]['description']);
        $this->assertSame($this->lines(), LineTexts::calculated($this->lines(), $this->lines()));
    }

    public function test_geaenderte_kilometer_nehmen_alle_angaben_mit_die_darauf_beruhen(): void
    {
        $lines = $this->change(0, ['quantity' => '400']);

        $this->assertSame('Hinfahrt: Ulm · Bus 1', $lines[0]['description']);
        $this->assertSame('Hinfahrt: Ulm · Bus 1 · 5,00 Std. Lenkzeit laut Planung × 1 Fahrer', $lines[1]['description']);
        $this->assertSame('Hinfahrt: Ulm · Bus 1', $lines[2]['description']);
        $this->assertSame('Hinfahrt: Ulm · Bus 1 · 1 von 2 Tagen (So 14.02.)', $lines[3]['description']);
        $this->assertSame('Zuschlag', $lines[4]['title']);
    }

    public function test_von_hand_geaenderte_menge_nimmt_ihre_zusammensetzung_mit(): void
    {
        foreach (['5,94 Std. Lenkzeit laut Planung × 2 Fahrer', '1 Tag je Bus, einschließlich Wartezeit', '3 Tage je Bus, einschließlich Wartezeit', '1 Nacht × 1 Fahrer', '2 Nächte × 2 Fahrer'] as $note) {
            $before = [['title' => 'X', 'description' => "$note · Fahrt nach Ulm · Bus 1", 'quantity' => '4', 'unit_price' => '60']];
            $this->assertSame('Fahrt nach Ulm · Bus 1', LineTexts::calculated($before, [['quantity' => '3'] + $before[0]])[0]['description'], $note);
        }
    }

    public function test_geaenderter_betrag_nimmt_die_aufteilung_ins_ausland_mit(): void
    {
        $before = [['title' => 'Fahrstrecke (Inland)', 'description' => 'Anteil Inland: 204 von 366 km mit Fahrgästen, aus 730 km × 4,00 € = 2.920,00 € · Bus 1', 'quantity' => '1', 'unit_price' => '1627.54']];
        $this->assertSame('Bus 1', LineTexts::calculated($before, [['unit_price' => '1600'] + $before[0]])[0]['description']);
        $this->assertSame($before, LineTexts::calculated($before, $before));
    }

    public function test_geaenderter_zuschlag_betrifft_nur_sich_selbst(): void
    {
        $lines = $this->change(4, ['unit_price' => '50.00']);

        $this->assertSame('Zuschlag', $lines[4]['title']);
        $this->assertSame(array_slice($this->lines(), 0, 4), array_slice($lines, 0, 4));
    }

    public function test_gefahrene_kilometer_lassen_den_neu_berechneten_mindestpreis_stehen(): void
    {
        $lines = $this->change(0, ['quantity' => '340', 'description' => $this->lines()[0]['description'].' · Nach gefahrenen Kilometern: 340 km statt 320 km'], true);

        $this->assertStringContainsString('340 km statt 320 km', $lines[0]['description']);
        $this->assertSame($this->lines()[2], $lines[2]);
        $this->assertSame('Zuschlag', $lines[4]['title']);
    }

    public function test_eigene_texte_bleiben(): void
    {
        $own = [['title' => 'Zuschlag für Gepäck', 'description' => 'Wie besprochen', 'quantity' => '1', 'unit_price' => '20']];
        $new = [['unit_price' => '30'] + $own[0]];
        $this->assertSame($new, LineTexts::calculated($own, $new));
    }
}
