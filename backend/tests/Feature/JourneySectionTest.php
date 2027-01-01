<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\Document;
use App\Models\Journey;
use App\Models\JourneySection;
use App\Models\PricingSetting;
use App\Models\PricingVehicleRate;
use App\Models\User;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\PlansRides;
use Tests\TestCase;

/**
 * Die Strecke eines Busses: in der Streckenplanung öffnen und ändern, und was davon im Angebot steht. Jede Position kennt ihre Fahrt und
 * den Fahrzeugtyp, dessen Preise für sie gelten.
 */
class JourneySectionTest extends TestCase
{
    use PlansRides;
    use RefreshDatabase;

    private Customer $customer;

    private string $journey;

    /** Bus 1, Doppeldecker: München – Wien am 10.05., 400 km */
    private string $first;

    /** Bus 2, Minibus: am 14.05., 100 km */
    private string $second;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::fake();
        $this->seed(SettingsSeeder::class);
        PricingSetting::current()->update(['price_per_km' => 2, 'empty_km_percent' => 100, 'tax_rate' => 19, 'hourly_rate' => 0, 'day_rate' => 0, 'overnight_rate' => 0, 'minimum_price' => 0]);
        PricingVehicleRate::create(['vehicle_type' => 'minibus', 'price_per_km' => 1]);
        CompanySetting::current()->update([
            'name' => 'Busreisen Muster GmbH', 'street' => 'Hafenstr. 5', 'postal_code' => '20457',
            'city' => 'Hamburg', 'tax_number' => '12/345/67890', 'payment_term_days' => 14,
        ]);
        $this->customer = Customer::factory()->create(['company_name' => 'Reisebüro', 'street' => 'Hauptstr. 1', 'postal_code' => '80331', 'city' => 'München']);
        $this->as(Role::Disponent);
        $this->journey = $this->collection($this->customer->id);
        $this->first = $this->addRide($this->journey)->assertCreated()->json('ride.id');
        $this->second = $this->addRide($this->journey, ['destination' => 'Salzburg', 'date_from' => '2027-05-14', 'date_to' => '2027-05-14', 'vehicle_type' => 'minibus'])->assertCreated()->json('ride.id');
        $this->saveSection($this->first, $this->figures(400))->assertOk();
        $this->saveSection($this->second, $this->figures(100, 9000))->assertOk();
    }

    private function as(Role $role): static
    {
        return $this->actingAs(User::factory()->create(['role' => $role]), 'sanctum');
    }

    private function quote(): string
    {
        return $this->as(Role::Disponent)->postJson("/api/journeys/{$this->journey}/quote")->assertSuccessful()->json('id');
    }

    /** @return array<string, mixed> eine berechnete Tour mit Plan, wie sie die Streckenplanung schickt */
    private function planned(float $km = 80): array
    {
        return [
            'title' => 'Villach – Kobarid', 'loaded_km' => $km, 'empty_km' => 0, 'drive_s' => 5400, 'elapsed_s' => 5400, 'days' => 1,
            'stops' => [['label' => 'Villach'], ['label' => 'Kobarid']],
            'plan' => [
                'depot_id' => null, 'return_to_depot' => false,
                'stops' => [['label' => 'Villach', 'lat' => 46.61, 'lon' => 13.85], ['label' => 'Kobarid', 'lat' => 46.25, 'lon' => 13.58]],
                'route' => ['legs' => []], 'geometry' => [[46.61, 13.85], [46.25, 13.58]],
            ],
        ];
    }

    public function test_jede_strecke_wird_mit_den_preisen_ihres_fahrzeugtyps_gerechnet(): void
    {
        $doc = $this->getJson('/api/documents/'.$this->quote())->assertOk();

        // 400 km × 2 € (Doppeldecker) und 100 km × 1 € (Minibus)
        $doc->assertJsonCount(2, 'lines')->assertJsonPath('net_total', '900.00')
            ->assertJsonPath('lines.0.journey_section_id', $this->first)->assertJsonPath('lines.1.journey_section_id', $this->second)
            ->assertJsonPath('lines.0.vehicle_type', 'doppeldecker')->assertJsonPath('lines.1.vehicle_type', 'minibus')
            ->assertJsonPath('journey.sections.0.vehicles', [['type' => 'doppeldecker', 'label' => 'Doppeldeckerbus', 'count' => 1]])
            ->assertJsonPath('journey.sections.1.own.loaded_km', 100)->assertJsonPath('journey.sections.1.own.drive_s', 9000);
        $this->assertStringContainsString('Minibus / Kleinbus', $doc->json('lines.1.description'));
        $this->assertDatabaseCount('trips', 0);   // im Archiv entsteht nichts
    }

    public function test_eine_strecke_ohne_route_steht_festgeschrieben_in_der_fahrtbeschreibung(): void
    {
        $id = $this->quote();
        $doc = $this->as(Role::Buchhaltung)->postJson("/api/documents/$id/finalize")->assertOk();

        $own = $doc->json('tour_snapshot.sections.1');
        $this->assertNull($own['trip']);
        $this->assertSame(['loaded_km' => 100, 'drive_s' => 9000, 'days' => 1], $own['own']);
    }

    public function test_die_zuordnung_ueberlebt_speichern_und_folgebelege(): void
    {
        $id = $this->quote();
        $lines = $this->getJson("/api/documents/$id")->json('lines');
        $saved = $this->putJson("/api/documents/$id", ['customer_id' => $this->customer->id, 'service_date_from' => '2027-05-10', 'service_date_to' => '2027-05-14', 'lines' => $this->formLines($lines)])->assertOk()->json();
        $this->assertSame(array_column($lines, 'journey_section_id'), array_column($saved['lines'], 'journey_section_id'));

        $this->as(Role::Buchhaltung)->postJson("/api/documents/$id/finalize")->assertOk();
        $order = $this->postJson("/api/documents/$id/convert", ['type' => 'auftragsbestaetigung'])->assertCreated()->json();
        $this->assertSame(array_column($lines, 'journey_section_id'), array_column($order['lines'], 'journey_section_id'));
        $this->assertSame(array_column($lines, 'vehicle_type'), array_column($order['lines'], 'vehicle_type'));
    }

    public function test_strecken_einer_fremden_reise_werden_abgelehnt(): void
    {
        $id = $this->quote();
        $foreign = $this->addRide($this->collection())->assertCreated()->json('ride.id');

        $this->putJson("/api/documents/$id", ['service_date_from' => '2027-05-10', 'service_date_to' => '2027-05-10', 'lines' => [
            ['title' => 'X', 'quantity' => 1, 'unit' => 'Stk', 'unit_price' => '10', 'tax_rate' => 19, 'journey_section_id' => $foreign],
        ]])->assertUnprocessable()->assertJsonValidationErrors(['document']);
        $this->deleteJson("/api/journeys/{$this->journey}/sections/$foreign")->assertNotFound();
        $this->getJson("/api/journeys/{$this->journey}/sections/$foreign")->assertNotFound();
    }

    public function test_ohne_preise_bleibt_das_angebot_unveraendert(): void
    {
        $id = $this->quote();
        $this->saveSection($this->second, $this->figures(300))->assertOk();
        PricingSetting::current()->update(['price_per_km' => 0]);
        PricingVehicleRate::query()->delete();

        $this->postJson("/api/journeys/{$this->journey}/quote")->assertUnprocessable()->assertJsonValidationErrors(['pricing']);
        $this->getJson("/api/documents/$id")->assertJsonPath('net_total', '900.00');
        $this->getJson("/api/journeys/{$this->journey}/quote-status")->assertOk()->assertJsonPath('sections.1.state', 'geaendert');
    }

    public function test_fahrt_entfernen_nimmt_ihre_positionen_aus_dem_entwurf(): void
    {
        $id = $this->quote();
        $this->deleteJson("/api/journeys/{$this->journey}/sections/{$this->second}")->assertOk();

        $this->getJson("/api/documents/$id")->assertOk()->assertJsonCount(1, 'lines')->assertJsonPath('net_total', '800.00');
        $this->assertSame(1, JourneySection::count());
    }

    public function test_reise_loeschen_loescht_entwurf_und_strecken_mit(): void
    {
        $this->quote();
        $this->deleteJson("/api/journeys/{$this->journey}")->assertOk();

        $this->assertSame([0, 0], [Document::count(), Journey::count()]);
        $this->assertDatabaseCount('journey_sections', 0);
    }

    // ---------- Strecke in der Streckenplanung ändern ----------

    public function test_geplante_strecke_laesst_sich_mit_orten_und_linie_wieder_oeffnen(): void
    {
        $this->saveSection($this->second, ['title' => 'Villach – Kobarid', 'tour' => $this->planned()])->assertOk()->assertJsonPath('sections.1.own', null);

        $this->getJson($this->sectionUrl($this->second))->assertOk()
            ->assertJsonPath('title', 'Villach – Kobarid')->assertJsonPath('vehicle_type', 'minibus')->assertJsonPath('date_to', '2027-05-14')
            ->assertJsonPath('plan.stops.1.label', 'Kobarid')->assertJsonPath('plan.stops.1.lat', 46.25)->assertJsonPath('plan.geometry.0.0', 46.61)
            ->assertJsonPath('plan.calculated.loaded_km', 80)->assertJsonPath('figures.loaded_km', 80);
        // Die Lage der Halte steht nur in der Ortstabelle, und der Plan gelangt nie in die Fahrtbeschreibung.
        $section = JourneySection::findOrFail($this->second);
        $this->assertArrayNotHasKey('lat', $section->plan['stops'][0]);
        $this->assertArrayNotHasKey('plan', $section->tour_data);
    }

    public function test_werte_von_hand_gelten_und_der_berechnete_wert_bleibt_erhalten(): void
    {
        $this->saveSection($this->second, ['tour' => $this->planned()])->assertOk();
        $this->quote();

        $this->saveSection($this->second, ['figures' => ['loaded_km' => 150, 'empty_km' => 10, 'drive_s' => 7200, 'days' => 2]])
            ->assertOk()->assertJsonPath('sections.1.trip.loaded_km', 150)->assertJsonPath('sections.1.trip.days', 2)->assertJsonPath('quote.sections.1.state', 'geaendert');
        $this->getJson($this->sectionUrl($this->second))->assertJsonPath('figures.loaded_km', 150)->assertJsonPath('plan.calculated.loaded_km', 80);

        // Beides zusammen in einem Schritt
        $this->saveSection($this->second, ['tour' => $this->planned(90), 'figures' => ['loaded_km' => 120, 'empty_km' => 5, 'drive_s' => 7200, 'days' => 1]])->assertOk();
        $section = JourneySection::findOrFail($this->second);
        $this->assertEquals([120, 90], [$section->tour_data['loaded_km'], $section->plan['calculated']['loaded_km']]);
    }

    public function test_eingaben_werden_geprueft(): void
    {
        foreach (['loaded_km', 'drive_s', 'days'] as $field) {
            $body = $this->figures(75);
            $body['figures'][$field] = 0;
            $this->saveSection($this->second, $body)->assertUnprocessable()->assertJsonValidationErrors(["figures.$field"]);
        }
        $this->saveSection($this->second, ['vehicle_type' => 'ufo'])->assertUnprocessable()->assertJsonValidationErrors(['vehicle_type']);
        $this->saveSection($this->second, ['vehicle_type' => null])->assertUnprocessable()->assertJsonValidationErrors(['vehicle_type']);
        $this->saveSection($this->second, ['trip_kind' => 'quatsch'])->assertUnprocessable();
        $this->saveSection($this->second, ['trip_kind' => 'linie'])->assertOk();
    }

    /** Ein Bus hat in der ganzen Reise denselben Typ */
    public function test_anderer_fahrzeugtyp_gilt_fuer_den_bus_in_allen_fahrten(): void
    {
        $third = $this->addRide($this->journey, ['date_from' => '2027-05-18', 'date_to' => '2027-05-18', 'bus_numbers' => [2], 'new_buses' => 0, 'vehicle_type' => null])->assertCreated()->json('ride.id');
        $this->saveSection($this->second, ['vehicle_type' => 'reisebus'])->assertOk();

        $this->assertSame([[2 => 'reisebus'], [2 => 'reisebus'], [1 => 'doppeldecker']], array_map(fn ($id) => JourneySection::findOrFail($id)->busTypes(), [$this->second, $third, $this->first]));
    }

    public function test_einzelne_fahrt_aus_dem_archiv_bekommt_den_plan_der_tour(): void
    {
        $trip = $this->postJson('/api/trips', [
            'title' => 'Wien Rundfahrt', 'trip_kind' => 'gelegenheit', 'vehicle_count' => 1, 'loaded_km' => 100, 'empty_km' => 0, 'drive_s' => 3600, 'elapsed_s' => 7200, 'days' => 1,
            'stops' => [['label' => 'Wien Hbf', 'lat' => 48.18, 'lon' => 16.37], ['label' => 'Schönbrunn', 'lat' => 48.18, 'lon' => 16.31]],
        ])->assertCreated()->json('id');
        $quote = $this->postJson('/api/quotes/from-tour', ['trip_id' => $trip, 'loaded_km' => 100, 'empty_km' => 0, 'drive_s' => 3600, 'days' => 1, 'vehicle_type' => 'doppeldecker', 'vehicle_count' => 1])->assertCreated()->json();

        $this->getJson($this->sectionUrl(Journey::findOrFail($quote['journey_id'])->sections()->value('id')))->assertOk()
            ->assertJsonPath('plan.stops.0.label', 'Wien Hbf')->assertJsonPath('plan.stops.0.lat', 48.18);
    }

    public function test_rechte(): void
    {
        foreach ([Role::Fahrer, Role::Buchhaltung] as $role) {
            $this->as($role)->putJson($this->sectionUrl($this->second), $this->figures(75))->assertForbidden();
            $this->addRide($this->journey)->assertForbidden();
        }
    }
}
