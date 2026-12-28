<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Vehicle;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\Document;
use App\Models\Driver;
use App\Models\NumberRange;
use App\Models\PricingSetting;
use App\Models\TripOrder;
use App\Models\User;
use App\Services\TripOrderBuilder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\Concerns\CreatesInvoiceDrafts;
use Tests\TestCase;

/**
 * Mit der festgeschriebenen Auftragsbestätigung entsteht je Bus ein Fahrtauftrag mit allen seinen Strecken. Abtrennen, Zusammenlegen und
 * eine geänderte Auftragsbestätigung passen die vorhandenen Aufträge an.
 */
class TripOrderCreateTest extends TestCase
{
    use RefreshDatabase;
    use CreatesInvoiceDrafts;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::fake();
        $this->seed(SettingsSeeder::class);
        PricingSetting::current()->update(['price_per_km' => 2, 'empty_km_percent' => 100, 'tax_rate' => 19, 'hourly_rate' => 0, 'day_rate' => 0, 'overnight_rate' => 0, 'minimum_price' => 0]);
        CompanySetting::current()->update([
            'name' => 'Busreisen Muster GmbH', 'street' => 'Hafenstr. 5', 'postal_code' => '20457',
            'city' => 'Hamburg', 'tax_number' => '12/345/67890', 'payment_term_days' => 14,
        ]);
    }

    private function as(Role $role): static
    {
        return $this->actingAs(User::factory()->create(['role' => $role]), 'sanctum');
    }

    /** Festgeschriebenes Angebot: Hinfahrt mit 1 Doppeldecker, dazu eine Fahrt vor Ort mit 1 Doppeldecker und 2 Kleinbussen. */
    private function quote(): array
    {
        $customer = Customer::factory()->create(['company_name' => 'Reisebüro', 'street' => 'Hauptstr. 1', 'postal_code' => '80331', 'city' => 'München']);
        $quote = $this->as(Role::Disponent)->postJson('/api/quotes/from-tour', [
            'loaded_km' => 400, 'empty_km' => 0, 'drive_s' => 18000, 'days' => 1, 'label' => 'München – Wien',
            'vehicle_type' => 'doppeldecker', 'vehicle_count' => 1,
        ])->assertCreated()->json();

        $this->as(Role::Disponent)->postJson("/api/journeys/{$quote['journey_id']}/sections", [
            'kind' => 'vor_ort', 'pickup_place' => 'Hotel Post', 'destination' => 'Ossiacher See',
            'own' => ['title' => 'Ausflug Ossiacher See', 'loaded_km' => 60, 'drive_minutes' => 150, 'days' => 1],
            'vehicles' => [['type' => 'doppeldecker', 'count' => 1], ['type' => 'minibus', 'count' => 2]],
        ])->assertCreated();
        $this->as(Role::Disponent)->postJson("/api/journeys/{$quote['journey_id']}/quote")->assertOk();
        $lines = $this->as(Role::Disponent)->getJson("/api/documents/{$quote['id']}")->assertOk()->json('lines');
        $lines = array_map(fn (array $l) => array_intersect_key($l, array_flip(['title', 'description', 'quantity', 'unit', 'trip_kind', 'unit_price', 'tax_rate', 'tax_note', 'journey_section_id', 'vehicle_type'])), $lines);
        $this->as(Role::Disponent)->putJson("/api/documents/{$quote['id']}", ['customer_id' => $customer->id, 'service_date_from' => '2027-05-10', 'service_date_to' => '2027-05-12', 'lines' => $lines])->assertOk();
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$quote['id']}/finalize")->assertOk();

        return $quote;
    }

    private function confirmation(array $quote, bool $finalize = true): array
    {
        $order = $this->as(Role::Buchhaltung)->postJson("/api/documents/{$quote['id']}/convert", ['type' => 'auftragsbestaetigung'])->assertCreated()->json();
        if ($finalize) {
            $this->as(Role::Buchhaltung)->postJson("/api/documents/{$order['id']}/finalize")->assertOk();
        }

        return $order;
    }

    public function test_die_migration_hat_den_nummernkreis_angelegt(): void
    {
        $this->assertSame('FA', NumberRange::where('type', 'fahrtauftrag')->firstOrFail()->prefix);
    }

    public function test_angebot_und_entwurf_der_ab_erzeugen_keine_fahrtauftraege(): void
    {
        $quote = $this->quote();
        $this->assertSame(0, TripOrder::count());

        $this->confirmation($quote, false);
        $this->assertSame(0, TripOrder::count());
    }

    private function coach(): TripOrder
    {
        return TripOrder::where('vehicle_type', 'doppeldecker')->with('legs')->sole();
    }

    private function change(TripOrder $order, array $data)
    {
        return $this->as(Role::Disponent)->putJson("/api/trip-orders/{$order->id}", $data);
    }

    /** Ziel, Uhrzeiten, Bus und Fahrer eintragen */
    private function plan(TripOrder $order): TripOrder
    {
        $times = [['2027-05-10T05:00:00Z', '2027-05-10T15:00:00Z'], ['2027-05-11T08:00:00Z', '2027-05-11T14:00:00Z'], ['2027-05-12T08:00:00Z', '2027-05-12T18:00:00Z']];
        $legs = $order->legs()->get()->map(fn ($l, $i) => ['id' => $l->id, 'destination' => 'Wien', 'starts_at' => $times[$i][0], 'ends_at' => $times[$i][1]])->all();
        $this->change($order, ['vehicle_id' => Vehicle::factory()->create()->id, 'driver_id' => Driver::factory()->create()->id, 'legs' => $legs])
            ->assertOk()->assertJsonPath('status', 'disponiert');

        return $order->fresh('legs');
    }

    public function test_die_festgeschriebene_ab_erzeugt_je_bus_einen_auftrag_mit_allen_strecken(): void
    {
        $ab = $this->confirmation($this->quote());

        // Der Doppeldecker fährt beide Strecken, die zwei Kleinbusse nur den Ausflug
        $this->assertSame(3, TripOrder::count());
        $order = $this->coach();
        $this->assertSame(['München – Wien', 'Ausflug Ossiacher See'], $order->legs->pluck('title')->all());
        $this->assertSame(['entwurf', null, null, null, 'offen'], [$order->status->value, $order->number, $order->vehicle_id, $order->driver_id, $order->billing_status]);
        $this->assertSame([$ab['id'], $ab['customer_id'], $ab['journey_id']], [$order->document_id, $order->customer_id, $order->journey_id]);

        // Der Bus bleibt nach der Hinfahrt am Ziel. Der Ausflug hat noch kein Datum.
        $this->assertSame([[true, false], [false, true]], $order->legs->map(fn ($l) => [$l->from_depot, $l->to_depot])->all());
        $this->assertSame(['2027-05-10', null], $order->legs->map(fn ($l) => $l->date_from?->toDateString())->all());

        $small = TripOrder::where('vehicle_type', 'minibus')->with('legs')->orderBy('bus_no')->get();
        $this->assertSame([1, 2], $small->pluck('bus_no')->all());
        $this->assertCount(1, $small[0]->legs);
        $this->assertStringContainsString('Ausflug Ossiacher See', $small[0]->title);

        // Die Strecke steht ohne Preise und ohne Fahrzeugliste im Auftrag
        $this->assertSame(60, $order->legs[1]->route['own']['loaded_km']);
        $this->assertArrayNotHasKey('vehicles', $order->legs[1]->route);
        // Orte einer Strecke ohne Route kommen aus der Streckenplanung
        $this->assertSame(['Hotel Post', 'Ossiacher See'], [$order->legs[1]->pickupText(), $order->legs[1]->destinationText()]);
        $section = $this->as(Role::Disponent)->getJson("/api/journeys/{$order->journey_id}/sections/{$order->legs[1]->journey_section_id}")->assertOk()->assertJsonPath('pickup_place', 'Hotel Post')->json();
        $this->putJson("/api/journeys/{$order->journey_id}/sections/{$section['id']}", ['title' => $section['title'], 'destination' => 'Faaker See'])->assertOk()
            ->assertJsonPath('sections.1.destination', 'Faaker See')->assertJsonPath('sections.1.pickup_place', 'Hotel Post');
    }

    public function test_erneutes_erzeugen_aendert_nichts(): void
    {
        $ab = $this->confirmation($this->quote());

        $this->assertSame([], app(TripOrderBuilder::class)->apply(Document::findOrFail($ab['id'])));
        $this->assertSame(3, TripOrder::count());
    }

    public function test_strecken_abtrennen_und_wieder_zusammenlegen(): void
    {
        $this->confirmation($this->quote());
        $order = $this->plan($this->coach());
        $url = "/api/trip-orders/{$order->id}";
        [$out, $trip] = $order->legs;

        $this->as(Role::Buchhaltung)->postJson("$url/split", ['legs' => [$trip->id], 'home' => false])->assertForbidden();
        $this->as(Role::Disponent)->postJson("$url/split", ['legs' => [$out->id, $trip->id], 'home' => false])->assertUnprocessable();

        // Der Bus bleibt am Ziel: Die Zeiten gelten weiter, für den Ausflug fehlen Bus und Fahrer
        $new = $this->postJson("$url/split", ['legs' => [$trip->id], 'home' => false])->assertSuccessful()->json();
        $this->assertSame([null, null, 'entwurf'], [$new['vehicle'] ?? null, $new['driver'] ?? null, $new['status']]);
        $this->assertSame($order->id, $new['siblings'][0]['id']);
        $this->assertSame(['disponiert', '2027-05-10'], [$order->fresh()->status->value, $order->fresh()->date_to->toDateString()]);

        // Wieder ein Auftrag: Bus und Fahrer von hier gelten für alle
        $this->postJson("$url/merge")->assertOk()->assertJsonCount(2, 'legs')->assertJsonPath('status', 'disponiert')->assertJsonPath('siblings', []);
        $this->assertSame(3, TripOrder::count());

        // Der Bus fährt dazwischen nach Hause: Rückkehr und neue Abfahrt am Betriebshof sind noch offen
        $new = $this->postJson("$url/split", ['legs' => [$trip->id], 'home' => true])->assertSuccessful()->json();
        $this->assertSame([true, true, null], [$new['legs'][0]['from_depot'], $new['legs'][0]['to_depot'], $new['legs'][0]['starts_at']]);
        $this->assertSame('2027-05-11T08:00:00.000000Z', $new['legs'][0]['departure_at']);
        $this->assertSame([true, null, 'entwurf'], [$out->fresh()->to_depot, $out->fresh()->ends_at, $order->fresh()->status->value]);
    }

    public function test_ein_ausgegebener_auftrag_laesst_sich_nicht_aufteilen(): void
    {
        $this->confirmation($this->quote());
        $order = $this->plan($this->coach());
        $url = "/api/trip-orders/{$order->id}";
        $this->as(Role::Disponent)->postJson("$url/issue")->assertOk();

        $this->postJson("$url/split", ['legs' => [$order->legs[1]->id], 'home' => false])->assertUnprocessable()->assertJsonValidationErrors(['assignment']);
        $this->postJson("$url/merge")->assertUnprocessable();
    }

    /** Der Kunde bucht nach der Auftragsbestätigung eine Rückfahrt dazu, die Kleinbusse fallen weg. */
    public function test_auftrag_aendern_passt_die_fahrtauftraege_an_und_behaelt_bus_und_fahrer(): void
    {
        $ab = $this->confirmation($this->quote());
        $order = $this->plan($this->coach());
        $journey = "/api/journeys/{$ab['journey_id']}";
        $this->as(Role::Disponent)->postJson("/api/trip-orders/{$order->id}/issue")->assertOk();

        $this->assertSame('change_order', $this->getJson("$journey/quote-status")->json('action'));
        $this->postJson("$journey/sections", ['kind' => 'rueckfahrt', 'start_on' => '2027-05-12', 'own' => ['title' => 'Wien – München', 'loaded_km' => 400, 'drive_minutes' => 300, 'days' => 1],
            'vehicles' => [['type' => 'doppeldecker', 'count' => 1]]])->assertCreated();
        $trip = $order->legs[1]->journey_section_id;
        $this->putJson("$journey/sections/$trip", ['vehicles' => [['type' => 'doppeldecker', 'count' => 1]]])->assertOk();
        // Bis die geänderte Auftragsbestätigung fest ist, gilt die alte
        $this->assertCount(2, $order->fresh()->legs);

        $draft = $this->postJson("$journey/quote")->assertSuccessful()->json('id');
        $this->assertNotSame($ab['id'], $draft);
        $this->postJson("/api/documents/$draft/finalize")->assertOk();

        $order = $order->fresh('legs');
        $this->assertSame(['München – Wien', 'Ausflug Ossiacher See', 'Wien – München'], $order->legs->pluck('title')->all());
        $this->assertSame([false, false, true], $order->legs->pluck('to_depot')->all());
        $this->assertNotNull($order->vehicle_id);
        $this->assertNotNull($order->changed_at);        // der Fahrer hat noch den alten Ausdruck
        $this->assertSame('entwurf', $order->status->value);        // die Uhrzeiten der Rückfahrt fehlen
        $this->assertSame($draft, $order->document_id);
        $this->assertSame(1, TripOrder::count());

        // Die alte Auftragsbestätigung ist ersetzt und nennt die neue
        $this->getJson("/api/documents/{$ab['id']}")->assertJsonPath('replaced_by.id', $draft);
        $this->assertSame([$ab['id']], collect($this->getJson($journey)->json('documents'))->where('replaced', true)->pluck('id')->values()->all());
    }

    public function test_neues_angebot_ersetzt_das_alte(): void
    {
        $quote = $this->quote();
        $journey = "/api/journeys/{$quote['journey_id']}";
        $this->as(Role::Disponent)->postJson("$journey/sections", ['kind' => 'rueckfahrt', 'own' => ['title' => 'Zurück', 'loaded_km' => 400, 'drive_minutes' => 300, 'days' => 1],
            'vehicles' => [['type' => 'doppeldecker', 'count' => 1]]])->assertCreated();

        $new = $this->postJson("$journey/quote")->assertSuccessful()->json('id');
        $this->assertNotSame($quote['id'], $new);
        $this->postJson("/api/documents/$new/finalize")->assertOk();

        $this->getJson("/api/documents/{$quote['id']}")->assertJsonPath('replaced_by.id', $new)->assertJsonPath('status', 'festgeschrieben');
        $this->postJson("/api/documents/{$quote['id']}/convert", ['type' => 'auftragsbestaetigung'])->assertUnprocessable();
        $this->postJson("/api/documents/$new/convert", ['type' => 'auftragsbestaetigung'])->assertCreated();
    }

    public function test_die_reise_nennt_je_auftrag_stand_und_naechsten_schritt(): void
    {
        $quote = $this->quote();
        $empty = ['count' => 0, 'to_plan' => 0, 'planned' => 0, 'issued' => 0, 'done' => 0, 'cancelled' => 0];
        $url = "/api/journeys/{$quote['journey_id']}";
        $this->as(Role::Disponent)->getJson($url)->assertOk()->assertJsonPath('trip_orders', $empty);

        $ab = $this->confirmation($quote);
        $this->as(Role::Disponent)->getJson($url)->assertJsonPath('trip_orders', ['count' => 3, 'to_plan' => 3] + $empty)
            ->assertJsonCount(3, 'trip_order_list')->assertJsonPath('trip_order_list.0.next_step.step', 'einteilen');
        // dieselbe Zusammenfassung im Beleg
        $this->getJson("/api/documents/{$ab['id']}")->assertJsonPath('journey.trip_orders.count', 3);

        $this->plan($this->coach());
        $this->getJson($url)->assertJsonPath('trip_orders.planned', 1)->assertJsonPath('trip_orders.to_plan', 2);
    }

    public function test_fahrerauswahl_nur_fuer_admin_und_disponent(): void
    {
        Driver::factory()->create(['last_name' => 'Huber', 'first_name' => 'Anna', 'license_classes' => ['D']]);

        $this->as(Role::Disponent)->getJson('/api/drivers/choices')->assertOk()
            ->assertJsonPath('0.display_name', 'Huber, Anna')->assertJsonPath('0.license_classes', ['D']);
        $this->as(Role::Buchhaltung)->getJson('/api/drivers/choices')->assertForbidden();
    }

    public function test_eine_rechnung_erzeugt_keine_fahrtauftraege(): void
    {
        $quote = $this->quote();
        $this->confirmation($quote);
        TripOrder::query()->delete();

        $invoice = $this->invoiceDraftFrom($quote['id']);
        $lines = array_map(fn (array $l) => array_intersect_key($l, array_flip(['title', 'description', 'quantity', 'unit', 'trip_kind', 'unit_price', 'tax_rate', 'tax_note', 'journey_section_id', 'vehicle_type'])), $invoice['lines']);
        $this->as(Role::Buchhaltung)->putJson("/api/documents/{$invoice['id']}", ['service_date_from' => '2027-05-10', 'service_date_to' => '2027-05-10', 'lines' => $lines])->assertOk();
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$invoice['id']}/finalize")->assertOk();

        $this->assertSame(0, TripOrder::count());
    }

    public function test_ausgegebene_und_abgerechnete_auftraege_sind_im_modell_gesperrt(): void
    {
        $this->confirmation($this->quote());
        $order = TripOrder::firstOrFail();

        $order->forceFill(['number' => 'FA-2027-00001'])->save();
        try {
            $order->delete();
            $this->fail('Ein ausgegebener Fahrtauftrag darf nicht gelöscht werden.');
        } catch (LogicException) {
            $this->assertDatabaseHas('trip_orders', ['id' => $order->id]);
        }

        $order->forceFill(['billing_status' => 'abgerechnet'])->save();
        $this->expectException(LogicException::class);
        $order->fill(['driver_note' => 'zu spät'])->save();
    }
}
