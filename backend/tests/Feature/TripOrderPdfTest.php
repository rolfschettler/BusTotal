<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\TripOrderStatus;
use App\Models\AuditLog;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\TripOrder;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\TripOrderPdf;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesTripOrders;
use Tests\TestCase;

/** Etappe 2, Schritt 5: Fahrer-Fassung des Fahrtauftrags als PDF, ohne Preise, mit Erfassungsblatt. */
class TripOrderPdfTest extends TestCase
{
    use MakesTripOrders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(SettingsSeeder::class);
        CompanySetting::current()->update(['name' => 'Busreisen Muster GmbH', 'street' => 'Hafenstr. 5', 'postal_code' => '20457', 'city' => 'Hamburg']);
    }

    private function as(Role $role): static
    {
        return $this->actingAs(User::factory()->create(['role' => $role]), 'sanctum');
    }

    private function route(int $stops = 3): array
    {
        $labels = array_map(fn ($i) => "Haltestelle $i, Musterstadt", range(1, $stops));

        return [
            'section_id' => 'x', 'kind' => 'hinfahrt', 'kind_label' => 'Hinfahrt', 'title' => 'München – Wien',
            'trip' => [
                'title' => 'München – Wien', 'trip_kind' => 'gelegenheit', 'loaded_km' => 400.4, 'empty_km' => 12.0, 'drive_s' => 18000,
                'elapsed_s' => 30000, 'days' => 2, 'round_trip' => true,
                'stops' => array_map(fn ($l, $i) => ['label' => $l, 'dwell_minutes' => $i % 2 ? 30 : 0, 'driver_free' => false], $labels, array_keys($labels)),
                'legs' => array_map(fn ($i) => ['from' => $labels[$i], 'to' => $labels[$i + 1], 'distance_m' => 50000, 'duration_s' => 3600, 'empty' => $i === 0], range(0, $stops - 2)),
            ],
        ];
    }

    private function order(array $over = [], int $stops = 3): TripOrder
    {
        $customer = Customer::factory()->create(['company_name' => 'Reisebüro Sonnenschein', 'last_name' => null, 'first_name' => null]);

        return $this->makeTripOrder($over + [
            'status' => TripOrderStatus::Disponiert, 'date_from' => '2027-05-10', 'date_to' => '2027-05-12', 'customer_id' => $customer->id,
            'route' => $this->route($stops), 'passengers' => 42, 'driver_note' => 'Treffpunkt 6 Uhr am Busbahnhof',
        ]);
    }

    public function test_die_vorlage_zeigt_strecke_fahrzeug_fahrer_und_hinweise_aber_keine_preise(): void
    {
        $vehicle = Vehicle::factory()->create(['license_plate' => 'M-XY 123', 'seats' => 49]);
        $driver = Driver::factory()->create(['last_name' => 'Huber', 'first_name' => 'Anna']);
        $driver2 = Driver::factory()->create(['last_name' => 'Maier', 'first_name' => 'Karl']);
        $order = $this->order(['vehicle_id' => $vehicle->id, 'driver_id' => $driver->id, 'driver2_id' => $driver2->id]);

        $html = app(TripOrderPdf::class)->html($order);

        foreach (['Reisebüro Sonnenschein', '10.05.2027 – 12.05.2027', 'M-XY 123', '49 Sitzplätze', 'Huber, Anna', 'Maier, Karl', 'Treffpunkt 6 Uhr',
            'Haltestelle 1, Musterstadt', 'Haltestelle 2, Musterstadt', 'Leerfahrt', 'Erfassungsblatt', 'Grenzübertritte', 'Unterschrift Fahrer', 'NOCH NICHT AUSGEGEBEN'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        foreach (['€', 'Preis', 'Netto', 'MwSt', 'Betrag:'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, strip_tags(str_replace('Betrag</th>', '', $html)), "Preisangabe: $forbidden");
        }
    }

    public function test_reihenfolge_fahrzeug_und_fahrer_dann_fahrt_strecke_und_auftrag(): void
    {
        $order = $this->order(['starts_at' => '2027-05-10 03:15:00', 'departure_at' => '2027-05-10 04:00:00', 'ends_at' => '2027-05-12 17:45:00']);
        $text = preg_replace('/\s+/', ' ', strip_tags(str_replace('<', ' <', app(TripOrderPdf::class)->html($order))));

        $last = -1;
        foreach (['Fahrer 1', 'Ziel Haltestelle 3, Musterstadt', 'Abfahrt Betriebshof 10.05.2027 05:15 Uhr', 'Bereitstellung Haltestelle 1, Musterstadt', 'Abfahrt Kunde 10.05.2027 06:00 Uhr',
            'Rückfahrt der Gäste nach Haltestelle 1, Musterstadt', 'Rückkehr Betriebshof 12.05.2027 19:45 Uhr', 'Aufenthalt', 'Teilstrecken', 'Hinweise für den Fahrer', 'Auftraggeber'] as $part) {
            $at = strpos($text, $part);
            $this->assertNotFalse($at, $part);
            $this->assertGreaterThan($last, $at, $part);
            $last = $at;
        }

        // Betriebshof, Rückfahrt mit Uhrzeit und Ort, Ansprechpartner
        $order->forceFill(['depot_place' => 'Hof Süd', 'contact_name' => 'Max Roth', 'contact_phone' => '0170 5'])->save();
        $order->legs[0]->update(['arrival_at' => '2027-05-10 10:30:00', 'return_at' => '2027-05-12 14:00:00', 'return_arrival_at' => '2027-05-12 17:00:00', 'return_place' => 'Bahnhof']);
        $text = preg_replace('/\s+/', ' ', strip_tags(str_replace('<', ' <', app(TripOrderPdf::class)->html($order->fresh()))));
        foreach (['Abfahrt Betriebshof 10.05.2027 05:15 Uhr, Hof Süd', 'Ankunft am Ziel 10.05.2027 ca. 12:30 Uhr', 'Rückfahrt der Gäste 12.05.2027 16:00 Uhr, nach Bahnhof', 'Ankunft Rückfahrt 12.05.2027 ca. 19:00 Uhr, Bahnhof', 'Rückkehr Betriebshof 12.05.2027 19:45 Uhr, Hof Süd', 'Ansprechpartner Max Roth · Tel. 0170 5'] as $part) {
            $this->assertStringContainsString($part, $text);
        }
        $row = collect(app(TripOrderPdf::class)->eventRows($order->fresh()->legs[0]))->firstWhere('event', 'Abfahrt Rückreise');
        $this->assertSame(['Haltestelle 3, Musterstadt', '12.05.2027 16:00'], [$row['place'], $row['planned']]);

        // Fehlt das Ziel, sagt es das Blatt
        $open = $this->makeTripOrder(['destination' => null, 'date_from' => '2027-05-10']);
        $this->assertStringContainsString('noch nicht eingetragen', app(TripOrderPdf::class)->html($open));
    }

    public function test_das_erfassungsblatt_nennt_datum_und_ort_aber_keine_zeiten(): void
    {
        $route = $this->route(3);
        $route['trip']['stops'][0]['label'] = 'Mietingen, Landkreis Biberach, Baden-Württemberg, Deutschland';
        $route['trip']['stops'][2]['label'] = 'Villach, Kärnten, Österreich';
        $order = $this->order(['departure_at' => '2027-05-10 04:00:00', 'route' => $route]);

        $rows = collect(app(TripOrderPdf::class)->eventRows($order->legs[0]))->keyBy('event');

        $this->assertSame(['date' => '10.05.2027', 'place' => 'Mietingen'], ['date' => $rows['Abfahrt erster Halt']['date'], 'place' => $rows['Abfahrt erster Halt']['place']]);
        $this->assertSame(['date' => '12.05.2027', 'place' => 'Villach'], ['date' => $rows['Ankunft Ziel']['date'], 'place' => $rows['Ankunft Ziel']['place']]);
        $html = app(TripOrderPdf::class)->html($order);
        $this->assertStringContainsString('Mietingen', $html);
        $sheet = substr($html, (int) strpos($html, 'Erfassungsblatt'));
        $this->assertStringNotContainsString('06:00', $sheet);   // auf dem Erfassungsblatt ist keine Uhrzeit vorbelegt (im Kopf steht die Abfahrt)
        $this->assertStringNotContainsString('geplant', $sheet);
    }

    public function test_ohne_abfahrt_gilt_der_beginn_und_ohne_ende_die_zahl_der_tage(): void
    {
        $order = $this->order(['date_from' => '2027-05-10', 'date_to' => null]);   // Tour hat 2 Tage

        $rows = collect(app(TripOrderPdf::class)->eventRows($order->legs[0]))->keyBy('event');

        $this->assertSame('10.05.2027', $rows['Abfahrt erster Halt']['date']);
        $this->assertSame('11.05.2027', $rows['Ankunft Ziel']['date']);
    }

    public function test_betriebshof_nur_mit_leerfahrt_und_ohne_termin_bleibt_datum_leer(): void
    {
        $route = $this->route(3);
        $route['trip']['legs'][0]['from'] = 'Betriebshof Muster, Hauptstr. 1';
        $route['trip']['legs'][] = ['from' => 'x', 'to' => 'Betriebshof Muster, Hauptstr. 1', 'distance_m' => 1000, 'duration_s' => 600, 'empty' => true];
        $order = $this->order(['date_from' => null, 'date_to' => null, 'route' => $route]);

        $rows = collect(app(TripOrderPdf::class)->eventRows($order->legs[0]))->keyBy('event');

        $this->assertSame('Betriebshof Muster', $rows['Abfahrt Betriebshof']['place']);
        $this->assertSame('Betriebshof Muster', $rows['Ende am Betriebshof']['place']);
        $this->assertNull($rows['Abfahrt erster Halt']['date']);
        $this->assertNull($rows['Ankunft Ziel']['date']);

        // Strecke ohne Tour: nichts zu nennen
        $own = $this->order(['route' => ['title' => 'Ausflug', 'own' => ['loaded_km' => 60.0, 'drive_s' => 9000, 'days' => 1]]]);
        $this->assertSame('', collect(app(TripOrderPdf::class)->eventRows($own->legs[0]))->firstWhere('event', 'Ankunft Ziel')['place']);
    }

    public function test_pdf_nennt_bereitstellung_personen_als_text_zustiegsstellen_und_den_auftraggeber_auf_dem_erfassungsblatt(): void
    {
        $order = $this->order(['staging_at' => '2027-05-10 04:00:00', 'starts_at' => '2027-05-10 03:15:00', 'ends_at' => '2027-05-12 17:45:00', 'passengers' => 'ca. 20 Pers.']);
        $order->legs[0]->boardings()->create(['position' => 1, 'place' => 'Ulm Hbf', 'time' => '06:30', 'passengers' => '5']);
        $order->legs[0]->boardings()->create(['position' => 2, 'kind' => 'ausstieg', 'place' => 'Neu-Ulm Bahnhof', 'time' => null, 'passengers' => 'ca. 8 Pers.']);

        $html = app(TripOrderPdf::class)->html($order->fresh());

        foreach (['Abfahrt Betriebshof', '10.05.2027 05:15 Uhr', 'Rückkehr Betriebshof', '12.05.2027 19:45 Uhr', 'Bereitstellung', '10.05.2027 06:00 Uhr', 'ca. 20 Pers.', 'Zu- und Ausstiege', 'Zustieg', 'Ausstieg', 'Ulm Hbf', '06:30 Uhr', 'Neu-Ulm Bahnhof', 'ca. 8 Pers.'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        // Der Auftraggeber steht auch auf dem Erfassungsblatt (es wird getrennt vom Rest abgegeben)
        $sheet = substr($html, (int) strpos($html, 'Erfassungsblatt'));
        $this->assertStringContainsString('Reisebüro Sonnenschein', $sheet);
        // Tage sind vorbelegt, die geplanten Uhrzeiten stehen nur vorn
        $this->assertStringContainsString('Bereitstellung beim Kunden', $sheet);
        $this->assertStringNotContainsString('19:45', $sheet);

        // Ohne Zustiegsstellen kein Abschnitt; ohne Uhrzeit steht vorn nur der Bereitstellungsort, hinten keine Zeile dafür
        $plain = app(TripOrderPdf::class)->html($this->order());
        $this->assertStringNotContainsString('Zu- und Ausstiege', $plain);
        $this->assertStringNotContainsString('Bereitstellung beim Kunden', $plain);
        $this->assertStringNotContainsString('Zugang zum Bus', $plain);
    }

    public function test_ausgegeben_zeigt_die_nummer_ohne_entwurfshinweis_und_fremdunternehmer_steht_im_pdf(): void
    {
        $order = $this->order(['number' => 'FA-2027-00007', 'status' => TripOrderStatus::Ausgegeben, 'external_company' => 'Bus Huber GmbH', 'external_plate' => 'M-HU 123']);

        $html = app(TripOrderPdf::class)->html($order);

        $this->assertStringContainsString('FA-2027-00007', $html);
        $this->assertStringContainsString('Bus Huber GmbH', $html);
        $this->assertStringNotContainsString('NOCH NICHT AUSGEGEBEN', $html);
    }

    public function test_strecke_ohne_tour_nur_mit_eigenen_angaben(): void
    {
        $order = $this->order(['route' => ['title' => 'Ausflug', 'own' => ['loaded_km' => 60.0, 'drive_s' => 9000, 'days' => 1]]]);

        $this->assertStringContainsString('60,0 km', app(TripOrderPdf::class)->html($order));
    }

    public function test_schnittstelle_liefert_pdf_protokolliert_und_prueft_rechte(): void
    {
        $order = $this->order();

        $res = $this->as(Role::Disponent)->get("/api/trip-orders/{$order->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $res->getContent());
        $this->assertTrue(AuditLog::where('event', 'pdf_created')->where('auditable_id', $order->id)->exists());

        $this->as(Role::Buchhaltung)->get("/api/trip-orders/{$order->id}/pdf")->assertOk();
        $this->as(Role::Fahrer)->get("/api/trip-orders/{$order->id}/pdf")->assertForbidden();
    }

    // ---------- Seitenumbruch (braucht pdftotext, sonst übersprungen) ----------

    private function pdftotext(): ?string
    {
        foreach (['pdftotext', 'C:/msys64/mingw64/bin/pdftotext.exe'] as $bin) {
            $out = [];
            @exec(escapeshellarg($bin).' -v 2>&1', $out);
            if (str_contains(implode(' ', $out), 'pdftotext')) {
                return $bin;
            }
        }

        return null;
    }

    /** @return list<string> Text je Seite */
    private function pages(TripOrder $order): array
    {
        $file = tempnam(sys_get_temp_dir(), 'fa').'.pdf';
        file_put_contents($file, app(TripOrderPdf::class)->render($order));
        $text = (string) shell_exec(escapeshellarg($this->pdftotext()).' -enc UTF-8 -layout '.escapeshellarg($file).' - 2>&1');
        @unlink($file);
        $pages = explode("\f", $text);
        if (trim((string) end($pages)) === '') {
            array_pop($pages);
        }

        return $pages;
    }

    public function test_das_erfassungsblatt_steht_allein_auf_der_letzten_seite_bei_kurzer_und_langer_strecke(): void
    {
        if ($this->pdftotext() === null) {
            $this->markTestSkipped('pdftotext ist nicht installiert.');
        }

        foreach ([2, 12, 45] as $stops) {
            // Auch lange Adressen passen in ihre Zeile
            $route = $this->route($stops);
            $route['trip']['stops'][0]['label'] = 'Ritter-Heinrich-Straße 13, 89584 Ehingen (Donau)';
            $route['trip']['stops'][$stops - 1]['label'] = 'Alexander-von-Humboldt-Straße 113, 01936 Königsbrück';
            $pages = $this->pages($this->order(['route' => $route, 'number' => 'FA-2027-0000'.$stops, 'departure_at' => '2027-05-10 04:00:00', 'staging_at' => '2027-05-10 03:45:00',
                // alle Zeilen und eine lange Adresse: So voll wird das Erfassungsblatt höchstens bei einer Strecke
                'return_at' => '2027-05-12 14:00:00', 'return_arrival_at' => '2027-05-12 17:00:00', 'depot_place' => 'Bottenschein Ehingen, Ulmer Str. 34, 89584 Ehingen (Donau)'], $stops));
            $total = count($pages);

            $this->assertGreaterThanOrEqual(2, $total, "$stops Halte");
            foreach ($pages as $i => $text) {
                $this->assertMatchesRegularExpression('/Seite '.($i + 1).' von '.$total.'\b/', $text, "$stops Halte, Seite ".($i + 1));
                $this->assertStringContainsString('Busreisen Muster GmbH', $text);
            }
            // Das Erfassungsblatt ist genau die letzte Seite und passt auf eine Seite
            $this->assertStringContainsString('Erfassungsblatt', $pages[$total - 1]);
            $this->assertStringContainsString('Unterschrift Fahrer', $pages[$total - 1]);
            $this->assertStringNotContainsString('Erfassungsblatt', implode('', array_slice($pages, 0, $total - 1)));
            // Kein Halt steht auf dem Erfassungsblatt und kein Ausfüllfeld auf den Seiten davor
            $this->assertStringNotContainsString('Grenzübertritte', implode('', array_slice($pages, 0, $total - 1)));
        }
    }
}
