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
 * Die Reise Schritt für Schritt planen: anlegen, Strecken hinzufügen, ändern, entfernen, Angebot daraus erzeugen und abgleichen.
 * Positionen unveränderter Strecken bleiben mit allen Handänderungen unberührt.
 */
class JourneyPlanningTest extends TestCase
{
    use PlansRides;
    use RefreshDatabase;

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
    }

    private function as(Role $role = Role::Disponent): static
    {
        return $this->actingAs(User::factory()->create(['role' => $role]), 'sanctum');
    }

    private function customer(): Customer
    {
        return Customer::factory()->create(['company_name' => 'Reisebüro', 'street' => 'Hauptstr. 1', 'postal_code' => '80331', 'city' => 'München']);
    }

    private function journey(array $over = []): array
    {
        return $this->as()->postJson('/api/journeys', $over + ['title' => 'Villach-Reise'])->assertCreated()->json();
    }

    /** Geplante Fahrt: München – Wien am 10.05.2027, 400 km; liefert ihre ID */
    private function section(string $journeyId, array $over = [], float $km = 400): string
    {
        $id = $this->as()->addRide($journeyId, $over)->assertCreated()->json('ride.id');
        $this->saveSection($id, $this->figures($km))->assertOk();

        return $id;
    }

    private function quoteStatus(string $journeyId): array
    {
        return $this->as()->getJson("/api/journeys/$journeyId/quote-status")->assertOk()->json();
    }

    private function states(string $journeyId): array
    {
        return array_column($this->quoteStatus($journeyId)['sections'], 'state');
    }

    public function test_reise_von_hand_anlegen_und_aendern(): void
    {
        $customer = $this->customer();
        $res = $this->journey(['customer_id' => $customer->id]);

        $this->assertSame('Villach-Reise', $res['title']);
        $this->assertSame([], $res['sections']);
        $this->assertSame($customer->id, $res['customer']['id']);
        $this->assertNull($res['quote']['action']);   // noch keine Strecke
        $this->assertTrue(Journey::firstOrFail()->manual);

        $this->as()->putJson("/api/journeys/{$res['id']}", ['title' => 'Villach Pfingsten', 'customer_id' => null])->assertOk()
            ->assertJsonPath('title', 'Villach Pfingsten')->assertJsonPath('customer', null);
        $this->as()->postJson('/api/journeys', ['title' => ''])->assertUnprocessable()->assertJsonValidationErrors(['title']);
    }

    public function test_fahrten_stehen_nach_datum_und_geben_den_zeitraum_vor(): void
    {
        $j = $this->journey();
        $back = $this->section($j['id'], ['way' => 'rueck', 'date_from' => '2027-05-14', 'date_to' => '2027-05-14']);
        $out = $this->section($j['id'], ['way' => 'hin', 'bus_numbers' => [1], 'new_buses' => 0, 'vehicle_type' => null]);
        // Der Ausflug liegt zwischen Hin- und Rückfahrt, auch wenn er zuletzt dazukommt
        $trip = $this->addExcursion($j['id'], '2027-05-12', ['pricing' => 'strecke'])->assertCreated()->json('ride.id');

        $this->as()->getJson("/api/journeys/{$j['id']}")->assertOk()->assertJsonPath('date_from', '2027-05-10')->assertJsonPath('date_to', '2027-05-14');
        $this->assertSame([$out, $trip, $back], JourneySection::orderBy('position')->pluck('id')->all());
    }

    public function test_angebot_aus_der_reise_dann_abgleich_nur_geaenderter_strecken(): void
    {
        $customer = $this->customer();
        $j = $this->journey(['customer_id' => $customer->id]);
        $this->section($j['id']);
        $this->section($j['id'], ['destination' => 'Linz', 'date_from' => '2027-05-14', 'date_to' => '2027-05-14']);
        $this->assertSame('create', $this->quoteStatus($j['id'])['action']);
        $this->assertSame(['neu', 'neu'], $this->states($j['id']));

        // Angebot erstellen: Entwurf mit beiden Strecken (je 400 km × 2 €), Kunde und Titel aus der Reise
        $created = $this->as()->postJson("/api/journeys/{$j['id']}/quote")->assertCreated()->assertJsonPath('created', true)->json();
        $doc = $this->as()->getJson("/api/documents/{$created['id']}")->assertOk();
        $doc->assertJsonCount(2, 'lines')->assertJsonPath('net_total', '1600.00')->assertJsonPath('customer_id', $customer->id)->assertJsonPath('subject', 'Villach-Reise');
        $this->assertSame(['aktuell', 'aktuell'], $this->states($j['id']));
        $this->assertNull($this->quoteStatus($j['id'])['action']);

        // Der erste Preis wird von Hand geändert
        $lines = array_map(fn (array $l) => array_intersect_key($l, array_flip(['title', 'description', 'quantity', 'unit', 'trip_kind', 'unit_price', 'tax_rate', 'tax_note', 'journey_section_id', 'vehicle_type'])), $doc->json('lines'));
        $firstSection = $lines[0]['journey_section_id'];
        $lines[0]['unit_price'] = '999.00';
        $this->as()->putJson("/api/documents/{$created['id']}", ['service_date_from' => '2027-05-10', 'service_date_to' => '2027-05-10', 'lines' => $lines])->assertOk();

        // Nur die zweite Strecke ändert sich (Minibus zu 1 €/km): sie ist „geändert“, die erste bleibt „aktuell“
        $second = JourneySection::where('position', 2)->firstOrFail();
        $this->as()->putJson("/api/journeys/{$j['id']}/sections/{$second->id}", ['vehicle_type' => 'minibus'])->assertOk();
        $this->assertSame(['aktuell', 'geaendert'], $this->states($j['id']));
        $this->assertSame('sync', $this->quoteStatus($j['id'])['action']);

        $sync = $this->as()->postJson("/api/journeys/{$j['id']}/quote")->assertOk()->assertJsonPath('created', false)->json();
        $this->assertSame($created['id'], $sync['id']);
        $this->assertSame(['Fahrt nach Linz'], $sync['updated']);

        $after = $this->as()->getJson("/api/documents/{$created['id']}")->assertOk();
        $byType = collect($after->json('lines'));
        // Erste Strecke: Handänderung bleibt. Zweite Strecke: 400 km × 1 € mit Minibus.
        $this->assertSame('999.00', number_format((float) $byType->firstWhere('journey_section_id', $firstSection)['unit_price'], 2, '.', ''));
        $this->assertSame(['minibus'], $byType->where('journey_section_id', $second->id)->pluck('vehicle_type')->unique()->values()->all());
        $this->assertSame(['aktuell', 'aktuell'], $this->states($j['id']));

        // Neue Strecke: „neu“, nach dem Abgleich im Angebot; Entfernen nimmt die Positionen wieder heraus
        $third = $this->section($j['id'], ['date_from' => '2027-05-12', 'date_to' => '2027-05-12'], 50);
        $this->assertSame(['aktuell', 'neu', 'aktuell'], $this->states($j['id']));
        $this->as()->postJson("/api/journeys/{$j['id']}/quote")->assertOk();
        $this->assertSame([$firstSection, $third, $second->id], collect($this->as()->getJson("/api/documents/{$created['id']}")->json('lines'))->pluck('journey_section_id')->unique()->values()->all());
        $this->as()->deleteJson("/api/journeys/{$j['id']}/sections/$third")->assertOk()->assertJsonCount(2, 'sections');
        $this->assertNotContains($third, collect($this->as()->getJson("/api/documents/{$created['id']}")->json('lines'))->pluck('journey_section_id')->all());
    }

    public function test_ohne_strecke_ohne_preise_und_nach_dem_festschreiben_gibt_es_klare_meldungen(): void
    {
        $customer = $this->customer();
        $j = $this->journey(['customer_id' => $customer->id]);
        $this->as()->postJson("/api/journeys/{$j['id']}/quote")->assertUnprocessable()->assertJsonValidationErrors(['journey']);

        PricingSetting::current()->update(['price_per_km' => 0]);
        PricingVehicleRate::query()->delete();
        $this->section($j['id']);
        $this->as()->postJson("/api/journeys/{$j['id']}/quote")->assertUnprocessable()->assertJsonValidationErrors(['pricing']);
        $this->assertSame(0, Document::count());   // kein halbes Angebot

        PricingSetting::current()->update(['price_per_km' => 2]);
        $created = $this->as()->postJson("/api/journeys/{$j['id']}/quote")->assertCreated()->json();
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$created['id']}/finalize")->assertOk();
        $this->assertNotNull($this->quoteStatus($j['id'])['issued_id']);
        // Die Strecke steht im festgeschriebenen Angebot, also nicht „neu“; eine spätere schon, eine geänderte heißt „geändert“.
        $this->assertSame(['aktuell'], $this->states($j['id']));
        $this->section($j['id'], ['date_from' => '2027-05-14', 'date_to' => '2027-05-14']);
        $this->assertSame(['aktuell', 'neu'], $this->states($j['id']));
        $issuedSection = JourneySection::where('position', 1)->firstOrFail();
        $this->as()->putJson("/api/journeys/{$j['id']}/sections/{$issuedSection->id}", ['surcharge_percent' => 10])->assertOk();
        $this->assertSame(['geaendert', 'neu'], $this->states($j['id']));
        $this->assertSame(['new_offer', 2], [$this->quoteStatus($j['id'])['action'], $this->quoteStatus($j['id'])['pending']]);
        // Entfernen geht weiter, das festgeschriebene Angebot nennt die Strecke trotzdem noch
        $this->as()->deleteJson("/api/journeys/{$j['id']}/sections/{$issuedSection->id}")->assertOk()->assertJsonCount(1, 'sections');
        $this->assertCount(1, $this->as()->getJson("/api/documents/{$created['id']}")->json('lines'));
    }

    public function test_reise_von_hand_bleibt_ohne_entwurf_die_des_kurzwegs_nicht(): void
    {
        $j = $this->journey();
        $this->section($j['id']);
        $created = $this->as()->postJson("/api/journeys/{$j['id']}/quote")->assertCreated()->json();
        $this->as()->deleteJson("/api/documents/{$created['id']}")->assertOk();
        $this->assertSame(1, Journey::count());   // von Hand geplant: bleibt
        $this->as()->deleteJson("/api/journeys/{$j['id']}")->assertOk();   // ohne Belege löschbar
        $this->assertSame(0, Journey::count());

        // Kurzweg: Die Reise verschwindet mit ihrem einzigen Entwurf
        $quote = $this->as()->postJson('/api/quotes/from-tour', [
            'loaded_km' => 400, 'empty_km' => 0, 'drive_s' => 18000, 'days' => 1, 'label' => 'München – Wien', 'vehicle_type' => 'doppeldecker', 'vehicle_count' => 1,
        ])->assertCreated()->json();
        // Die Strecke des Kurzwegs ist gegenüber dem Angebot „aktuell“
        $this->assertSame(['aktuell'], $this->states($quote['journey_id']));
        $this->as()->deleteJson("/api/documents/{$quote['id']}")->assertOk();
        $this->assertSame(0, Journey::count());
    }

    public function test_reise_mit_entwurf_wird_samt_entwurf_geloescht(): void
    {
        $j = $this->journey();
        $this->section($j['id']);
        $this->as()->postJson("/api/journeys/{$j['id']}/quote")->assertCreated();

        $this->as()->deleteJson("/api/journeys/{$j['id']}")->assertOk();

        $this->assertSame(0, Journey::count());
        $this->assertSame(0, Document::count());
        $this->assertSame(0, JourneySection::count());
    }

    public function test_reise_mit_festgeschriebenem_beleg_laesst_sich_nicht_loeschen(): void
    {
        $j = $this->journey(['customer_id' => $this->customer()->id]);
        $this->section($j['id']);
        $created = $this->as()->postJson("/api/journeys/{$j['id']}/quote")->assertCreated()->json();
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$created['id']}/finalize")->assertOk();

        $this->as()->deleteJson("/api/journeys/{$j['id']}")->assertUnprocessable()->assertJsonValidationErrors(['journey']);

        $this->assertSame(1, Journey::count());
        $this->assertSame(1, Document::count());
    }

    public function test_eingaben_und_rechte(): void
    {
        $j = $this->journey();
        $this->as();
        $this->addRide($j['id'], ['vehicle_type' => null])->assertUnprocessable()->assertJsonValidationErrors(['vehicle_type']);
        $this->addRide($j['id'], ['way' => 'quatsch'])->assertUnprocessable()->assertJsonValidationErrors(['way']);
        $this->addRide($j['id'], ['date_to' => '2027-05-09'])->assertUnprocessable()->assertJsonValidationErrors(['date_to']);
        $this->addRide($j['id'], ['pricing' => 'fest'])->assertUnprocessable()->assertJsonValidationErrors(['price']);
        $this->assertSame(0, JourneySection::count());

        // Lesen: Buchhaltung ja; Planen: nur Admin und Disponent
        $this->as(Role::Buchhaltung)->getJson("/api/journeys/{$j['id']}")->assertOk();
        $this->as(Role::Buchhaltung)->postJson('/api/journeys', ['title' => 'X'])->assertForbidden();
        $this->as(Role::Buchhaltung)->addRide($j['id'])->assertForbidden();
        $this->as(Role::Buchhaltung)->postJson("/api/journeys/{$j['id']}/quote")->assertForbidden();
        $this->as(Role::Fahrer)->getJson("/api/journeys/{$j['id']}")->assertForbidden();
        $this->as(Role::Admin)->postJson('/api/journeys', ['title' => 'Admin-Reise'])->assertCreated();
    }
}
