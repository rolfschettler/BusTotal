<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\Document;
use App\Models\Driver;
use App\Models\Journey;
use App\Models\JourneySection;
use App\Models\PricingSetting;
use App\Models\TripOrder;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Einzelne Fahrt nach Strecke: je Bus eine eigene Strecke, abgerechnet nach gefahrenen Kilometern (docs/fachlich/ablauf-fahrten.md). */
class RouteTripTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
        $this->seed(SettingsSeeder::class);
        PricingSetting::current()->update(['price_per_km' => 2, 'empty_km_percent' => 50, 'tax_rate' => 19, 'hourly_rate' => 0, 'day_rate' => 0, 'overnight_rate' => 0, 'minimum_price' => 0,
            'surcharge_saturday_percent' => 0, 'surcharge_sunday_percent' => 0, 'surcharge_holiday_percent' => 0]);
        CompanySetting::current()->update(['name' => 'Busbetrieb', 'street' => 'Weg 1', 'postal_code' => '89073', 'city' => 'Ulm', 'tax_number' => '12/345/67890']);
        $this->customer = Customer::factory()->create(['company_name' => 'Realschule Mitte', 'street' => 'Schulweg 1', 'postal_code' => '89073', 'city' => 'Ulm', 'einvoice' => false]);
        $this->travelTo(Carbon::parse('2027-02-01 10:00', 'Europe/Berlin'));
        $this->actingAs(User::factory()->create(['role' => Role::Admin]), 'sanctum');
    }

    /** „Neue Fahrt“ nach Strecke; liefert die Reise */
    private function start(array $over = []): string
    {
        return $this->postJson('/api/new-trip', $over + [
            'pricing' => 'strecke', 'customer_id' => $this->customer->id, 'pickup_place' => 'Ulm', 'destination' => 'München', 'date_from' => '2027-02-10', 'date_to' => '2027-02-10',
            'one_way' => false, 'abroad' => false, 'vehicle_type' => 'reisebus', 'buses' => 1,
        ])->assertCreated()->json('journey_id');
    }

    private function section(string $journey, int $bus): JourneySection
    {
        return JourneySection::where('journey_id', $journey)->where('bus_no', $bus)->sole();
    }

    /** Strecke eines Busses planen, wie die Streckenplanung sie speichert */
    private function plan(string $journey, int $bus, float $loaded = 300, float $empty = 40, array $body = [], array $tour = []): TestResponse
    {
        return $this->putJson("/api/journeys/$journey/sections/{$this->section($journey, $bus)->id}", $body + [
            'tour' => $tour + ['loaded_km' => $loaded, 'empty_km' => $empty, 'drive_s' => 18000, 'elapsed_s' => 36000, 'days' => 1, 'round_trip' => true,
                'stops' => [['label' => 'Ulm'], ['label' => 'München']],
                'plan' => ['from_depot' => true, 'return_to_depot' => true, 'start_at' => '2027-02-10T07:00:00+01:00', 'stops' => [['label' => 'Ulm', 'lat' => 48.4, 'lon' => 10], ['label' => 'München', 'lat' => 48.1, 'lon' => 11.6]]]],
        ]);
    }

    private function copy(string $journey, int $from, array $to, int $extra = 0): TestResponse
    {
        return $this->postJson("/api/journeys/$journey/sections/{$this->section($journey, $from)->id}/copy", ['sections' => array_map(fn ($b) => $this->section($journey, $b)->id, $to), 'extra' => $extra]);
    }

    /** Ohne Angebot bestätigen und festschreiben; liefert den Auftrag */
    private function confirm(string $journey): string
    {
        $this->postJson("/api/journeys/$journey/quote", ['type' => 'auftragsbestaetigung'])->assertSuccessful();
        $id = Document::where('journey_id', $journey)->latest('created_at')->firstOrFail()->id;
        $this->postJson("/api/documents/$id/finalize")->assertOk();

        return $id;
    }

    private function dispatchOrder(TripOrder $order, array $who = []): void
    {
        $this->putJson("/api/trip-orders/{$order->id}", ($who ?: ['vehicle_id' => Vehicle::factory()->create()->id, 'driver_id' => Driver::factory()->create()->id]) + [
            'legs' => [['id' => $order->legs()->sole()->id, 'starts_at' => '2027-02-10T06:00:00+01:00', 'ends_at' => '2027-02-10T20:00:00+01:00']],
        ])->assertOk();
        $this->postJson("/api/trip-orders/{$order->id}/issue")->assertOk();
    }

    /** km-Stände: Betriebshof 1000, Einstieg 1020, Ausstieg $end - 20, Betriebshof $end */
    private function report(TripOrder $order, ?int $end, array $over = []): TestResponse
    {
        $legs = array_map(function (array $leg) use ($end) {
            $km = $end === null ? [] : ['Abfahrt Betriebshof' => 1000, 'Abfahrt erster Halt' => 1020, 'Ankunft Rückreise' => $end - 20, 'Ankunft Betriebshof' => $end];
            foreach ($leg['times'] as $i => $row) {
                $leg['times'][$i]['km'] = $km[$row['event']] ?? null;
            }
            if ($end !== null) {
                $leg['times'][count($leg['times']) - 1]['km'] = $end;
            }

            return ['id' => $leg['id'], 'times' => $leg['times']];
        }, $this->getJson("/api/trip-orders/{$order->id}/report")->assertOk()->json('report.legs'));
        $this->putJson("/api/trip-orders/{$order->id}/report", $over + ['legs' => $legs, 'borders' => [], 'extras' => [], 'costs' => []])->assertOk();

        return $this->postJson("/api/trip-orders/{$order->id}/report/complete");
    }

    private function invoice(string $order): string
    {
        return $this->postJson("/api/documents/$order/convert", ['type' => 'rechnung'])->assertCreated()->json('id');
    }

    private function after(): void
    {
        $this->travelTo(Carbon::parse('2027-02-11 10:00', 'Europe/Berlin'));
    }

    public function test_anderes_ziel_in_der_streckenplanung_benennt_strecke_und_fahrt_um(): void
    {
        $journey = $this->start(['pickup_place' => 'Lübeck', 'destination' => 'Kiel']);
        $this->plan($journey, 1)->assertOk()->assertJsonPath('title', 'Fahrt nach München')->assertJsonPath('sections.0.title', 'Fahrt nach München');
        $section = $this->section($journey, 1);
        $this->assertSame(['Ulm', 'München', 'Fahrt nach München'], [$section->pickup_place, $section->destination, $section->tour_data['title']]);

        // Ein eigener Name bleibt
        $this->plan($journey, 1, body: ['title' => 'Museumstag'], tour: ['stops' => [['label' => 'Ulm'], ['label' => 'Augsburg']]])->assertOk()->assertJsonPath('sections.0.title', 'Museumstag');
    }

    public function test_ein_bus_bis_zur_rechnung_nach_gefahrenen_kilometern(): void
    {
        $journey = $this->start();
        $this->assertSame(0, Document::count());
        $this->postJson("/api/journeys/$journey/quote", ['type' => 'auftragsbestaetigung'])->assertUnprocessable();

        $this->plan($journey, 1)->assertOk();
        $order = $this->confirm($journey);
        // 300 km mit Gästen, 40 km leer zur Hälfte: 320 km × 2 €
        $this->getJson("/api/documents/$order")->assertJsonPath('net_total', '640.00')->assertJsonPath('price_mode', 'km')->assertJsonPath('by_route', true);
        $trip = TripOrder::sole();
        $this->assertSame('Fahrt nach München', $trip->title);
        $this->dispatchOrder($trip);

        $this->after();
        $open = $this->invoice($order);
        $this->postJson("/api/documents/$open/finalize", ['without_trip_values' => true])->assertUnprocessable();
        $this->deleteJson("/api/documents/$open")->assertSuccessful();

        // Gefahren: 400 km, davon 40 leer
        $this->report($trip, 1400)->assertOk();
        $invoice = $this->invoice($order);
        $this->getJson("/api/documents/$invoice")->assertJsonPath('net_total', '760.00');
        $this->postJson("/api/documents/$invoice/finalize")->assertOk()->assertJsonPath('net_total', '760.00');
        $this->assertSame('abgerechnet', $trip->fresh()->billing_status->value ?? $trip->fresh()->billing_status);
    }

    public function test_zwei_busse_kopierte_und_danach_geaenderte_strecke(): void
    {
        $journey = $this->start(['buses' => 2]);
        $this->copy($journey, 1, [2])->assertUnprocessable();
        $this->plan($journey, 1)->assertOk();
        // Bus 2 fehlt noch
        $this->postJson("/api/journeys/$journey/quote", ['type' => 'auftragsbestaetigung'])->assertUnprocessable();

        $this->copy($journey, 1, [2])->assertOk();
        Http::assertNothingSent();
        $this->assertEquals($this->section($journey, 1)->tour_data, $this->section($journey, 2)->tour_data);
        $this->plan($journey, 2, 340)->assertOk();
        $this->assertEquals(300, $this->section($journey, 1)->tour_data['loaded_km']);

        $order = $this->confirm($journey);
        $this->getJson("/api/documents/$order")->assertJsonPath('net_total', '1360.00');
        $trips = TripOrder::orderBy('bus_no')->get();
        $this->assertSame([1, 2], $trips->pluck('bus_no')->all());
        $this->assertSame([1, 1], $trips->map(fn ($t) => $t->legs()->count())->all());

        $trips->each(fn ($t) => $this->dispatchOrder($t));
        $this->after();
        $this->report($trips[0], 1350)->assertOk();
        // Der zweite Bus ist noch nicht erfasst
        $invoice = $this->invoice($order);
        $this->postJson("/api/documents/$invoice/finalize", ['without_trip_values' => true])->assertUnprocessable();
        $this->report($trips[1], 1500)->assertOk();
        // Mit dem Abschluss der letzten Rückerfassung stehen die Kilometer beider Busse im schon vorhandenen Entwurf
        $this->assertSame([], $this->getJson("/api/documents/$invoice")->json('trip_check.suggestions'));
        // Bus 1: 310 + 20 = 330 km, Bus 2: 460 + 20 = 480 km
        $this->postJson("/api/documents/$invoice/finalize")->assertOk()->assertJsonPath('net_total', '1620.00');
    }

    public function test_ausland_teilt_die_gefahrenen_kilometer(): void
    {
        $journey = $this->start(['abroad' => true, 'destination' => 'Salzburg']);
        $this->plan($journey, 1)->assertOk();
        $order = $this->confirm($journey);
        $trip = TripOrder::sole();
        $this->dispatchOrder($trip);
        $this->after();
        $this->report($trip, 1400)->assertUnprocessable()->assertJsonValidationErrors('borders.0.country');
        $this->report($trip, 1400, ['borders' => [['country' => 'Österreich', 'km_in' => 1100, 'km_out' => 1190, 'source' => 'fahrer']]])->assertOk();
        $invoice = $this->invoice($order);
        // Ein Viertel der 360 km mit Gästen liegt im Ausland, die Rechnung ist schon aufgeteilt
        $texts = Document::findOrFail($invoice)->lines->pluck('description', 'title');
        $this->assertStringStartsWith('Anteil Inland: 270 von 360 km mit Fahrgästen, aus ', $texts['Fahrstrecke (Inland)']);
        $this->assertStringStartsWith('Anteil Ausland: 90 von 360 km mit Fahrgästen, aus ', $texts['Fahrstrecke (Ausland)']);
        $this->postJson("/api/documents/$invoice/finalize")->assertOk()->assertJsonPath('net_total', '760.00')->assertJsonPath('gross_total', '868.30');
    }

    public function test_fremdunternehmer_braucht_die_gefahrenen_kilometer(): void
    {
        $journey = $this->start();
        $this->plan($journey, 1)->assertOk();
        $order = $this->confirm($journey);
        $trip = TripOrder::sole();
        $this->dispatchOrder($trip, ['external_company' => 'Reisen Huber']);
        $this->after();
        $this->report($trip, null)->assertUnprocessable()->assertJsonValidationErrors('driven_km');
        $this->report($trip, null, ['driven_km' => 380])->assertOk();
        // 340 mit Gästen, 40 leer zur Hälfte
        $invoice = $this->invoice($order);
        $this->postJson("/api/documents/$invoice/finalize")->assertOk()->assertJsonPath('net_total', '720.00');
    }

    public function test_die_abrechnungsart_laesst_sich_nicht_umstellen_und_es_gibt_keine_zweite_strecke(): void
    {
        $journey = $this->start();
        $this->plan($journey, 1)->assertOk();
        $this->postJson("/api/journeys/$journey/sections", [
            'kind' => 'vor_ort', 'own' => ['title' => 'Ausflug', 'loaded_km' => 50, 'drive_minutes' => 60, 'days' => 1], 'vehicles' => [['type' => 'reisebus', 'count' => 1]],
        ])->assertUnprocessable();
        $this->deleteJson("/api/journeys/$journey/sections/{$this->section($journey, 1)->id}")->assertUnprocessable();

        $this->postJson("/api/journeys/$journey/quote")->assertSuccessful();
        $quote = Document::sole();
        $lines = $quote->lines()->get()->map->only(['title', 'description', 'quantity', 'unit', 'unit_price', 'tax_rate', 'journey_section_id', 'vehicle_type'])->all();
        $this->putJson("/api/documents/{$quote->id}", ['customer_id' => $this->customer->id, 'service_date_from' => '2027-02-10', 'service_date_to' => '2027-02-10', 'price_mode' => 'fest', 'lines' => $lines])
            ->assertOk()->assertJsonPath('price_mode', 'km');
    }

    public function test_ein_bus_kommt_dazu_oder_entfaellt_vor_der_zusage(): void
    {
        $journey = $this->start(['buses' => 2]);
        $this->plan($journey, 1)->assertOk();
        $this->copy($journey, 1, [2], 1)->assertOk();
        $this->assertSame([1, 2, 3], JourneySection::orderBy('bus_no')->pluck('bus_no')->all());
        $this->deleteJson("/api/journeys/$journey/sections/{$this->section($journey, 2)->id}")->assertSuccessful();
        $this->assertSame([1, 2], JourneySection::orderBy('bus_no')->pluck('bus_no')->all());

        $this->confirm($journey);
        $this->assertSame(2, TripOrder::count());
        // Nach der Zusage steht die Anzahl fest
        $this->copy($journey, 1, [], 1)->assertUnprocessable();
        $this->plan($journey, 1, 500)->assertUnprocessable();
    }

    public function test_nach_dem_angebot_geaenderte_strecke_wird_vor_dem_festschreiben_abgeglichen(): void
    {
        $journey = $this->start();
        $this->plan($journey, 1)->assertOk();
        $this->postJson("/api/journeys/$journey/quote")->assertSuccessful();
        $quote = Document::sole()->id;
        $this->plan($journey, 1, 400)->assertOk();
        $this->postJson("/api/documents/$quote/finalize")->assertUnprocessable();
        $this->postJson("/api/journeys/$journey/quote")->assertSuccessful();
        $this->postJson("/api/documents/$quote/finalize")->assertOk()->assertJsonPath('net_total', '840.00');
    }

    public function test_stornieren_und_neu_macht_die_strecken_wieder_aenderbar(): void
    {
        $journey = $this->start(['buses' => 2]);
        $this->plan($journey, 1)->assertOk();
        $this->copy($journey, 1, [2])->assertOk();
        $order = $this->confirm($journey);
        $new = $this->postJson("/api/documents/$order/restart", ['reason' => 'Anderes Ziel'])->assertCreated()->json('id');
        $this->plan($journey, 2, 400)->assertOk();
        $this->postJson("/api/journeys/$journey/quote")->assertSuccessful();
        $this->postJson("/api/documents/$new/finalize")->assertOk()->assertJsonPath('net_total', '1480.00')->assertJsonPath('price_mode', 'km');
        $this->assertSame(2, TripOrder::whereNull('cancelled_at')->where('document_id', $new)->count());
    }

    public function test_der_letzte_tag_kommt_aus_der_geplanten_strecke(): void
    {
        $journey = $this->start(['date_to' => '2027-02-12']);
        $this->plan($journey, 1, tour: ['elapsed_s' => 2 * 86400 + 36000, 'days' => 2])->assertOk();
        $this->assertSame('2027-02-12', Journey::findOrFail($journey)->date_to->toDateString());
        $this->confirm($journey);
        $trip = TripOrder::sole();
        $this->assertSame(['2027-02-10', '2027-02-12'], [$trip->date_from->toDateString(), $trip->date_to->toDateString()]);
    }

    public function test_standtage_am_ziel_zaehlen_bei_tagespauschale_und_uebernachtung(): void
    {
        PricingSetting::current()->update(['day_rate' => 95, 'overnight_rate' => 60]);
        $journey = $this->start(['date_to' => '2027-02-12']);
        // Hinfahrt am 10., der Bus steht am 11., Rückfahrt am 12.: gefahren wird an zwei Tagen, unterwegs ist er drei
        $this->plan($journey, 1, tour: ['elapsed_s' => 2 * 86400 + 36000, 'days' => 2])->assertOk();
        $this->postJson("/api/journeys/$journey/quote")->assertSuccessful();
        $lines = Document::sole()->lines->pluck('quantity', 'title');
        $this->assertSame([3.0, 2.0], [(float) $lines['Tagespauschale'], (float) $lines['Übernachtung Fahrer']]);
    }

    public function test_ohne_preis_je_kilometer_gibt_es_keinen_auftrag(): void
    {
        PricingSetting::current()->update(['price_per_km' => 0, 'minimum_price' => 500]);
        $journey = $this->start();
        $this->plan($journey, 1)->assertOk();
        $this->postJson("/api/journeys/$journey/quote", ['type' => 'auftragsbestaetigung'])->assertUnprocessable();
    }

    public function test_mehr_kilometer_verkleinern_den_ausgleich_zum_mindestpreis(): void
    {
        PricingSetting::current()->update(['minimum_price' => 700]);
        $journey = $this->start();
        $this->plan($journey, 1)->assertOk();
        $order = $this->confirm($journey);
        $this->getJson("/api/documents/$order")->assertJsonPath('net_total', '700.00');
        $trip = TripOrder::sole();
        $this->dispatchOrder($trip);
        $this->after();
        // 340 km × 2 € = 680 €, es bleiben 20 € Ausgleich
        $this->report($trip, 1360)->assertOk();
        $this->getJson('/api/documents/'.$this->invoice($order))->assertJsonPath('net_total', '700.00');
    }

    public function test_nur_die_disposition_legt_eine_fahrt_nach_strecke_an(): void
    {
        $this->actingAs(User::factory()->create(['role' => Role::Buchhaltung]), 'sanctum');
        $this->postJson('/api/new-trip', ['pricing' => 'strecke', 'customer_id' => $this->customer->id, 'pickup_place' => 'Ulm', 'destination' => 'München', 'date_from' => '2027-02-10', 'date_to' => '2027-02-10',
            'one_way' => false, 'abroad' => false, 'vehicle_type' => 'reisebus', 'buses' => 1])->assertForbidden();
    }
}
