<?php

namespace Tests\Unit;

use App\Routing\Coordinate;
use App\Routing\GeocodeHit;
use App\Routing\PeliasHits;
use App\Services\PlaceMatch;
use App\Services\PlaceMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Die Regel „eindeutig, mehrdeutig, nicht gefunden“. Der erste Teil läuft mit echten Antworten des Ortsdienstes (20 Suchen vom
 * 2026-12-27, siehe docs/PLAN-ORTSSUCHE.md), der zweite mit erfundenen Treffern für Fälle, die nicht abgefragt wurden.
 */
class PlaceMatcherTest extends TestCase
{
    private static ?array $answers = null;

    /** @return list<GeocodeHit> */
    private static function real(string $query): array
    {
        self::$answers ??= json_decode(file_get_contents(__DIR__.'/../Fixtures/geocoding/pelias-2026-12-27.json'), true)['antworten'];

        return PeliasHits::toHits(PeliasHits::rows(self::$answers[$query]));
    }

    private function match(string $query, ?array $hits = null): PlaceMatch
    {
        return (new PlaceMatcher)->match($query, $hits ?? self::real($query));
    }

    private function hit(string $name, string $country, float $lat, float $lon, array $more = []): GeocodeHit
    {
        return new GeocodeHit(...$more + [
            'label' => $name.', '.$country, 'coordinate' => new Coordinate($lat, $lon), 'country' => $country, 'name' => $name, 'layer' => 'locality', 'city' => $name,
        ]);
    }

    // ---------- Echte Antworten ----------

    public static function unique(): array
    {
        return [
            ['Ulm', 'Ulm, BW, Deutschland', 48.3966],
            ['89075 Ulm', 'Ulm, BW, Deutschland', 48.3966],
            ['Dresden', 'Dresden, SN, Deutschland', 51.0556],
            ['Wien', 'Wien, Österreich', 48.1987],
            ['Ulm Hbf', 'Ulm Hauptbahnhof, Ulm, BW, Deutschland', 48.3996],
            ['Europa-Park Rust', 'Europa-Park, Rust, BW, Deutschland', 48.2648],
            ['In der Wanne 47, 89075 Ulm', 'In der Wanne 47, Ulm, BW, Deutschland', 48.4038],
            ['Otto Harzer Straße 2, 01156 Dresden-Cotta', 'Otto-Harzer-Straße 2, Dresden, SN, Deutschland', 51.0346],
            ['Hauptstraße 5, 91522 Ansbach', 'Hauptstraße 5, Ansbach, BY, Deutschland', 49.3154],
            ['Mietingen', 'Mietingen, BW, Deutschland', 48.1835],
            ['88487 Mietingen', 'Mietingen, BW, Deutschland', 48.1835],
            ['Laupheim', 'Laupheim, BW, Deutschland', 48.2289],
            ['Sattendorf', 'Sattendorf, KA, Österreich', 46.6686],
            ['88400 Biberach', 'Biberach an der Riß, BW, Deutschland', 48.0954],
            ['89250 Senden', 'Senden, BY, Deutschland', 48.3252],
        ];
    }

    #[DataProvider('unique')]
    public function test_eindeutige_eingaben(string $query, string $label, float $lat): void
    {
        $m = $this->match($query);

        $this->assertSame(PlaceMatch::UNIQUE, $m->status, $query);
        $this->assertSame($label, $m->place->label);
        $this->assertEqualsWithDelta($lat, $m->place->coordinate->lat, 0.0002);
        $this->assertSame([], $m->options);
    }

    public function test_neustadt_zeigt_die_sechs_deutschen_orte(): void
    {
        $m = $this->match('Neustadt');

        $this->assertSame(PlaceMatch::AMBIGUOUS, $m->status);
        $this->assertNull($m->place);
        $this->assertCount(6, $m->options);
        $this->assertSame(['DEU'], array_values(array_unique(array_map(fn ($h) => $h->country, $m->options))));
    }

    public function test_biberach_zeigt_vier_unterscheidbare_orte(): void
    {
        $m = $this->match('Biberach');

        $this->assertSame(PlaceMatch::AMBIGUOUS, $m->status);
        $this->assertCount(4, $m->options);
        $this->assertCount(4, array_unique(array_map(fn ($h) => $h->label, $m->options)));
    }

    public function test_unbekannte_hausnummer_fragt_nach_und_nennt_den_grund(): void
    {
        $m = $this->match('Hauptstraße 999, 91522 Ansbach');

        $this->assertSame(PlaceMatch::AMBIGUOUS, $m->status);
        $this->assertSame(PlaceMatch::HOUSE_NUMBER, $m->reason);
        $this->assertSame(['Hauptstraße, Ansbach, BY, Deutschland'], array_map(fn ($h) => $h->label, $m->options));
    }

    public function test_ortsteil_ohne_strasse_fragt_nach(): void
    {
        $m = $this->match('Dresden-Cotta');

        $this->assertSame(PlaceMatch::AMBIGUOUS, $m->status);
        $this->assertNull($m->reason);
        $this->assertSame('Dresden, SN, Deutschland', $m->options[0]->label);
    }

    public function test_geratene_treffer_gelten_als_nicht_gefunden(): void
    {
        $m = $this->match('Germanenstraße 4, 89250 Senden-Ay');

        $this->assertSame(PlaceMatch::NOT_FOUND, $m->status);
        $this->assertSame([], $m->options);
    }

    public function test_gleich_lautende_treffer_bekommen_den_kreis_dazu(): void
    {
        $labels = array_map(fn ($h) => $h->label, self::real('88400 Biberach'));

        $this->assertContains('Biberach (Ortenaukreis), BW, Deutschland', $labels);
        $this->assertContains('Biberach (Rastatt), BW, Deutschland', $labels);
        $this->assertSame($labels, array_values(array_unique($labels)));
    }

    /** „Ort suchen“ zeigt alle Treffer: die passenden zuerst, sonst stünde bei „Neustadt“ Baia Mare in Rumänien vorn. */
    public function test_in_der_liste_aller_treffer_stehen_die_passenden_vorn(): void
    {
        $m = $this->match('Neustadt');
        $this->assertCount(8, $m->hits);   // nichts fällt weg
        $this->assertSame($m->options, array_slice($m->hits, 0, 6));
        $this->assertSame(['Baia Mare, MM, Rumänien', 'Wejherowo, PM, Polen'], array_map(fn ($h) => $h->label, array_slice($m->hits, 6)));

        // Auch dahinter: deutsche Orte vor ausländischen, Landkreise ganz am Ende
        $this->assertSame(['DEU', 'DEU', 'DEU', 'USA', 'USA', 'USA', 'DEU', 'DEU'], array_map(fn ($h) => $h->country, $this->match('89075 Ulm')->hits));
        $this->assertSame('Stadtkreis Ulm, BW, Deutschland', $this->match('89075 Ulm')->hits[7]->label);

        $this->assertSame('Europa-Park, Rust, BW, Deutschland', $this->match('Europa-Park Rust')->hits[0]->label);
        $this->assertSame('Biberach an der Riß, BW, Deutschland', $this->match('88400 Biberach')->hits[0]->label);
    }

    // ---------- Echte Antworten mit Schwerpunkt Deutschland und nur Europa (so fragt das Programm) ----------

    public function test_antworten_mit_schwerpunkt_deutschland(): void
    {
        $answers = json_decode(file_get_contents(__DIR__.'/../Fixtures/geocoding/pelias-europa-2026-12-27.json'), true)['antworten'];
        $match = fn (string $q) => $this->match($q, PeliasHits::toHits(PeliasHits::rows($answers[$q])));

        foreach ([
            'Ulm' => 'Ulm, BW, Deutschland',   // geht vor dem Ortsteil Ulm in Greifenstein
            'Wien' => 'Wien, Österreich',
            'Villach' => 'Villach, KA, Österreich',
            'Europa-Park Rust' => 'Europa-Park, Rust, BW, Deutschland',
            'Hauptstraße 5, 91522 Ansbach' => 'Hauptstraße 5, Ansbach, BY, Deutschland',
        ] as $query => $label) {
            $this->assertSame($label, $match($query)->place?->label, $query);
        }

        $this->assertCount(7, $match('Neustadt')->options);
        $this->assertSame(['Rom, RM, Italien', 'Rom, MV, Deutschland'], array_map(fn ($h) => $h->label, $match('Rom')->options));

        // Der Ortsteil bleibt mit seiner Gemeinde erreichbar
        $this->assertSame('Ulm, Greifenstein, HE, Deutschland', $this->match('Ulm, Greifenstein', PeliasHits::toHits(PeliasHits::rows($answers['Ulm'])))->place?->label);
    }

    // ---------- Schreibweisen ----------

    public static function spellings(): array
    {
        return [
            ['Otto-Harzer-Str. 2, 01156 Dresden'], ['otto harzer str 2 Dresden'], ['01156 Dresden, Otto-Harzer-Straße 2'], ['Otto-Harzer-Strasse 2, Dresden'],
            ['Otto Harzer Straße 2, D-01156 Dresden, Deutschland'],
        ];
    }

    #[DataProvider('spellings')]
    public function test_andere_schreibweisen_derselben_adresse(string $query): void
    {
        $m = $this->match($query, self::real('Otto Harzer Straße 2, 01156 Dresden-Cotta'));

        $this->assertSame(PlaceMatch::UNIQUE, $m->status);
        $this->assertSame('2', $m->place->houseNumber);
    }

    /** Leerzeichen, Bindestrich oder zusammengeschrieben: Das ist beim Eingeben derselbe Name. */
    public static function hyphens(): array
    {
        $otto = 'Otto Harzer Straße 2, 01156 Dresden-Cotta';
        $haupt = 'Hauptstraße 5, 91522 Ansbach';

        return [
            ['Otto-Harzerstraße 2, Dresden', $otto], ['Ottoharzerstr. 2, Dresden', $otto], ['In-der-Wanne 47, Ulm', 'In der Wanne 47, 89075 Ulm'],
            ['Haupt-Straße 5, 91522 Ansbach', $haupt], ['Haupt Str. 5, 91522 Ansbach', $haupt], ['Europapark Rust', 'Europa-Park Rust'], ['Europa Park, Rust', 'Europa-Park Rust'],
        ];
    }

    #[DataProvider('hyphens')]
    public function test_bindestrich_leerzeichen_und_zusammenschreibung_sind_gleich(string $query, string $recorded): void
    {
        $m = $this->match($query, self::real($recorded));

        $this->assertSame(PlaceMatch::UNIQUE, $m->status);
        $this->assertSame($this->match($recorded)->place->label, $m->place->label);
    }

    public function test_zusammenschreibung_verwechselt_keine_anderen_strassen(): void
    {
        $hits = self::real('Hauptstraße 5, 91522 Ansbach');

        $this->assertSame(PlaceMatch::AMBIGUOUS, $this->match('Alte Hauptstraße 5, Ansbach', $hits)->status);
        $this->assertSame(PlaceMatch::AMBIGUOUS, $this->match('Althauptstraße 5, Ansbach', $hits)->status);
        $this->assertSame(PlaceMatch::AMBIGUOUS, $this->match('Hauptstraße 55, Ansbach', $hits)->status);
    }

    public static function neustadt(): array
    {
        return [
            ['Neustadt a. d. Weinstraße', 'Neustadt an der Weinstraße'], ['Neustadt/Weinstraße', 'Neustadt an der Weinstraße'], ['Neustadt bei Coburg', 'Neustadt b. Coburg'],
            ['Bad Neustadt', 'Bad Neustadt a.d. Saale'], ['Neustadt (Hessen)', 'Neustadt (Hessen)'], ['Neustadt, Ostholstein', 'Neustadt in Holstein'],
            ['Neustadt, SH', 'Neustadt in Holstein'], ['23730 Neustadt', 'Neustadt in Holstein'],
        ];
    }

    #[DataProvider('neustadt')]
    public function test_genauere_eingabe_macht_neustadt_eindeutig(string $query, string $name): void
    {
        $m = $this->match($query, self::real('Neustadt'));

        $this->assertSame(PlaceMatch::UNIQUE, $m->status);
        $this->assertSame($name, $m->place->name);
    }

    public function test_hausnummer_mit_leerzeichen_vor_dem_buchstaben(): void
    {
        $hits = self::real('Otto Harzer Straße 2, 01156 Dresden-Cotta');

        $this->assertSame('2a', $this->match('Otto-Harzer-Straße 2 a, Dresden', $hits)->place?->houseNumber);
    }

    public function test_ort_an_anderer_stelle_oder_nur_aehnlich_reicht_nicht(): void
    {
        $hits = self::real('In der Wanne 47, 89075 Ulm');

        $this->assertSame(PlaceMatch::UNIQUE, $this->match('In der Wanne 47, Ulm-Eselsberg', $hits)->status);
        $this->assertSame(PlaceMatch::UNIQUE, $this->match('In der Wanne 47', $hits)->status);
        $this->assertSame(PlaceMatch::AMBIGUOUS, $this->match('In der Wanne 47, Neu-Ulm', $hits)->status);
        $this->assertSame(PlaceMatch::AMBIGUOUS, $this->match('In der Wanne 47, Stuttgart', $hits)->status);
    }

    // ---------- Postleitzahl ----------

    public function test_falsche_plz_fragt_nach(): void
    {
        $m = $this->match('In der Wanne 47, 01156 Ulm', self::real('In der Wanne 47, 89075 Ulm'));
        $this->assertSame(PlaceMatch::AMBIGUOUS, $m->status);
        $this->assertNull($m->reason);

        $this->assertSame(PlaceMatch::AMBIGUOUS, $this->match('01156 Ulm', self::real('89075 Ulm'))->status);
    }

    public function test_unbekannte_plz_entscheidet_nichts(): void
    {
        $this->assertSame(PlaceMatch::UNIQUE, $this->match('00000 Laupheim', self::real('Laupheim'))->status);
        $this->assertSame(PlaceMatch::AMBIGUOUS, $this->match('00000 Ulm', self::real('89075 Ulm'))->status);
    }

    /** 6020 gibt es in Österreich (Innsbruck) und in der Schweiz (Emmenbrücke): Beide Länder werden geprüft, wenn keines genannt ist. */
    public function test_vierstellige_plz_wird_gegen_oesterreich_und_die_schweiz_geprueft(): void
    {
        $hits = [
            $this->hit('Musterdorf', 'DEU', 48.0, 11.0),
            $this->hit('Musterdorf', 'AUT', 47.25, 11.40, ['label' => 'Musterdorf, TR, Österreich']),
            $this->hit('Musterdorf', 'AUT', 48.20, 16.35, ['label' => 'Musterdorf, WI, Österreich']),
        ];
        $m = $this->match('6020 Musterdorf', $hits);
        $this->assertSame(PlaceMatch::UNIQUE, $m->status);
        $this->assertSame(47.25, $m->place->coordinate->lat);

        // Passt sie in beiden Ländern, wird gefragt; ein genanntes Land entscheidet.
        $hits[] = $this->hit('Musterdorf', 'CHE', 47.08, 8.28);
        $this->assertCount(2, $this->match('6020 Musterdorf', $hits)->options);
        $this->assertSame('CHE', $this->match('6020 Musterdorf, Schweiz', $hits)->place?->country);
        $this->assertSame('AUT', $this->match('A-6020 Musterdorf', $hits)->place?->country);
    }

    public function test_plz_ohne_deutschen_treffer_verhindert_auslandsziele_nicht(): void
    {
        // 37121 Verona: fünfstellig, aber italienisch. Die deutsche Liste darf den Treffer nicht verwerfen.
        $this->assertSame(PlaceMatch::UNIQUE, $this->match('37121 Verona', [$this->hit('Verona', 'ITA', 45.44, 10.99)])->status);
    }

    // ---------- Land ----------

    public function test_deutschland_geht_vor_ausser_ein_europaeischer_ort_steht_ganz_vorn(): void
    {
        $de = $this->hit('Rom', 'DEU', 53.4, 11.8);
        $it = $this->hit('Rom', 'ITA', 41.9, 12.5);
        $us = $this->hit('Rom', 'USA', 34.2, -85.2);

        $this->assertSame('DEU', $this->match('Rom', [$de, $it, $us])->place?->country);
        $this->assertSame('DEU', $this->match('Rom', [$us, $de, $it])->place?->country);
        $this->assertSame('ITA', $this->match('Rom', [$it, $us])->place?->country);

        $asked = $this->match('Rom', [$it, $us, $de]);
        $this->assertSame(PlaceMatch::AMBIGUOUS, $asked->status);
        $this->assertCount(2, $asked->options);
    }

    public function test_genanntes_land_geht_immer_vor(): void
    {
        $hits = [$this->hit('Villach', 'DEU', 50.0, 9.0), $this->hit('Villach', 'AUT', 46.61, 13.85)];

        foreach (['Villach, AT', 'Villach, Österreich', 'Villach Österreich'] as $q) {
            $this->assertSame('AUT', $this->match($q, $hits)->place?->country, $q);
        }
        // Im genannten Land gibt es keinen Treffer: nicht still ein anderes Land nehmen
        $this->assertSame(PlaceMatch::AMBIGUOUS, $this->match('Villach, Italien', $hits)->status);
    }

    // ---------- Nahe Treffer ----------

    public function test_nahe_treffer_gelten_als_ein_ort_entfernte_nicht(): void
    {
        $a = $this->hit('Testdorf', 'DEU', 48.000, 10.000, ['label' => 'Testdorf (A), DEU']);

        $this->assertSame(PlaceMatch::UNIQUE, $this->match('Testdorf', [$a, $this->hit('Testdorf', 'DEU', 48.020, 10.000, ['label' => 'Testdorf (B), DEU'])])->status);   // 2,2 km
        $this->assertSame(PlaceMatch::AMBIGUOUS, $this->match('Testdorf', [$a, $this->hit('Testdorf', 'DEU', 48.040, 10.000, ['label' => 'Testdorf (B), DEU'])])->status);   // 4,4 km
    }

    public function test_ohne_treffer_nicht_gefunden(): void
    {
        $this->assertSame(PlaceMatch::NOT_FOUND, $this->match('Xyzzy', [])->status);
    }

    /** Ein Treffer ohne nähere Angaben (nur Name und Lage) wird am Namen vor dem ersten Komma gemessen. */
    public function test_treffer_ohne_naehere_angaben(): void
    {
        $this->assertSame(PlaceMatch::UNIQUE, $this->match('Ulm Hbf', [new GeocodeHit('Ulm Hbf', new Coordinate(48.4, 9.98))])->status);
    }
}
