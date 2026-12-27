<?php

namespace Tests\Unit;

use App\Support\PlaceName;
use PHPUnit\Framework\TestCase;

class PlaceNameTest extends TestCase
{
    public function test_bei_einer_strasse_zaehlt_der_ort(): void
    {
        foreach ([
            'Messering 6, 01067 Dresden' => 'Dresden', 'In der Wanne 47, Ulm, genauer Treffer' => 'Ulm', 'Haydnstraße 8/10, 9500 Villach, Österreich' => 'Villach',
            'Eisenbahnstraße,88471 Laupheim' => 'Laupheim', 'Ulmer Straße 34, Ehingen (Donau), BW, Deutschland' => 'Ehingen (Donau)', 'Riedweg, Baustetten' => 'Baustetten',
            '88487 Mietingen' => 'Mietingen', 'Bregenz, AT' => 'Bregenz', 'Mietingen, Landkreis Biberach' => 'Mietingen', 'Kobarid, Slo' => 'Kobarid', 'Ulm, Baden-Württemberg' => 'Ulm', 'Dresden' => 'Dresden',
            'Dom, Regensburg,BY' => 'Dom, Regensburg', 'Zoo, Berlin' => 'Zoo, Berlin', 'München Hbf, München' => 'München Hbf', 'Betriebshof Muster, Hauptstr. 1' => 'Betriebshof Muster', 'Messering 6' => 'Messering 6',
        ] as $label => $town) {
            $this->assertSame($town, PlaceName::town($label), $label);
        }
        $this->assertSame('Messering 6, Dresden', PlaceName::short('Messering 6, 01067 Dresden'));
        $this->assertSame('Bregenz', PlaceName::short('Bregenz, AT'));
    }

    public function test_bezeichnung_bekommt_den_ort_und_eigene_namen_bleiben(): void
    {
        $stops = fn (string ...$l) => array_map(fn ($x) => ['label' => $x], $l);

        $this->assertSame('Dresden – Königsbrück', PlaceName::improve('Messering 6 – Am Schloßpark 19', $stops('Messering 6, 01067 Dresden', 'Am Schloßpark 19, 01936 Königsbrück')));
        $this->assertSame('Ulm – Dresden', PlaceName::improve('In d. Wanne 47 – Dresden', $stops('In der Wanne 47, Ulm', 'Messering 6, 01067 Dresden-Altstadt')));
        $this->assertSame('Messering 6 – Hauptstraße 1, Dresden', PlaceName::improve('Messering 6 – Hauptstraße 1', $stops('Messering 6, 01067 Dresden', 'Hauptstraße 1, 01097 Dresden')));
        $this->assertSame('Bregenz – Bregenz', PlaceName::improve('Bregenz – Bregenz', $stops('Bregenz', 'Bezau')));
        $this->assertSame('Stadtrundfahrt', PlaceName::improve('Stadtrundfahrt', $stops('Messering 6, 01067 Dresden', 'Dresden')));
    }
}
