<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\Document;
use App\Models\Driver;
use App\Models\NumberRange;
use App\Models\PricingSetting;
use App\Models\TripOrder;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\TripOrderBuilder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\Concerns\CreatesInvoiceDrafts;
use Tests\Concerns\PlansRides;
use Tests\TestCase;

/**
 * Mit der festgeschriebenen Auftragsbestätigung entsteht je Fahrt und Bus ein Fahrtauftrag. „Stornieren und neu“ legt sie neu an.
 */
class TripOrderCreateTest extends TestCase
{
    use CreatesInvoiceDrafts;
    use PlansRides;
    use RefreshDatabase;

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

    /** Festgeschriebenes Angebot: Wien vom 10. bis 12.05. mit einem Doppeldecker, sein Ausflug am 11.05., dazu eine Fahrt mit zwei Minibussen (Festpreis). */
    private function quote(): array
    {
        $customer = Customer::factory()->create(['company_name' => 'Reisebüro', 'street' => 'Hauptstr. 1', 'postal_code' => '80331', 'city' => 'München']);
        $this->as(Role::Disponent);
        $journey = $this->collection($customer->id, 'Wien');
        $main = $this->addRide($journey, ['date_to' => '2027-05-12'])->assertCreated()->json('ride.id');
        $this->saveSection($main, $this->figures(800, 36000, 3))->assertOk();
        $trip = $this->addExcursion($journey, '2027-05-11')->assertCreated()->json('ride.id');
        $this->saveSection($trip, $this->figures(60, 9000))->assertOk();
        $this->addRide($journey, ['destination' => 'Salzburg', 'date_from' => '2027-05-11', 'date_to' => '2027-05-11', 'new_buses' => 2, 'vehicle_type' => 'minibus', 'pricing' => 'fest', 'price' => 900])->assertCreated();
        $id = $this->postJson("/api/journeys/$journey/quote")->assertSuccessful()->json('id');

        return $this->as(Role::Buchhaltung)->postJson("/api/documents/$id/finalize")->assertOk()->json();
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
        return TripOrder::where('title', 'Wien: Fahrt nach Wien')->with('legs')->sole();
    }

    private function change(TripOrder $order, array $data)
    {
        return $this->as(Role::Disponent)->putJson("/api/trip-orders/{$order->id}", $data);
    }

    /** Ziel, Uhrzeiten, Bus und Fahrer eintragen */
    private function plan(TripOrder $order): TripOrder
    {
        $legs = [['id' => $order->legs()->sole()->id, 'starts_at' => '2027-05-10T05:00:00Z', 'ends_at' => '2027-05-12T18:00:00Z']];
        $this->change($order, ['vehicle_id' => Vehicle::factory()->create()->id, 'driver_id' => Driver::factory()->create()->id, 'legs' => $legs])
            ->assertOk()->assertJsonPath('status', 'disponiert');

        return $order->fresh('legs');
    }

    public function test_die_festgeschriebene_ab_erzeugt_je_fahrt_und_bus_einen_auftrag(): void
    {
        $ab = $this->confirmation($this->quote());

        $orders = TripOrder::with('legs')->orderBy('bus_no')->orderBy('date_from')->get();
        $this->assertSame([['Wien: Fahrt nach Wien', 1], ['Wien: Ausflug nach Ossiacher See', 1], ['Wien: Fahrt nach Salzburg', 2], ['Wien: Fahrt nach Salzburg', 3]], $orders->map(fn ($o) => [$o->title, $o->bus_no])->all());
        $this->assertSame([1, 1, 1, 1], $orders->map(fn ($o) => $o->legs->count())->all());
        $this->assertSame(['doppeldecker', 'doppeldecker', 'minibus', 'minibus'], $orders->map(fn ($o) => $o->vehicle_type->value)->all());
        [$order, $trip] = $orders;
        $this->assertSame(['entwurf', null, null, null, 'offen'], [$order->status->value, $order->number, $order->vehicle_id, $order->driver_id, $order->billing_status]);
        $this->assertSame([$ab['id'], $ab['customer_id'], $ab['journey_id']], [$order->document_id, $order->customer_id, $order->journey_id]);

        // Der Ausflug beginnt und endet am Ziel, der Bus ist schon dort
        $this->assertSame([[true, true], [false, false]], [[$order->legs[0]->from_depot, $order->legs[0]->to_depot], [$trip->legs[0]->from_depot, $trip->legs[0]->to_depot]]);
        $this->assertSame(['2027-05-10', '2027-05-12', '2027-05-11'], [$order->date_from->toDateString(), $order->date_to->toDateString(), $trip->date_from->toDateString()]);

        // Die Strecke steht ohne Preise und ohne Fahrzeugliste im Auftrag, mit den Orten der Fahrt
        $this->assertSame(60, $trip->legs[0]->route['own']['loaded_km']);
        $this->assertArrayNotHasKey('vehicles', $trip->legs[0]->route);
        $this->assertSame(['Hotel Post', 'Ossiacher See'], [$trip->legs[0]->pickupText(), $trip->legs[0]->destinationText()]);
        $this->as(Role::Disponent)->saveSection($trip->legs[0]->journey_section_id, ['destination' => 'Faaker See'])->assertUnprocessable()
            ->assertJsonPath('errors.journey.0', fn ($m) => str_contains($m, '„Stornieren und neu“'));
    }

    public function test_erneutes_erzeugen_aendert_nichts(): void
    {
        $ab = $this->confirmation($this->quote());

        $this->assertSame([], app(TripOrderBuilder::class)->apply(Document::findOrFail($ab['id'])));
        $this->assertSame(4, TripOrder::count());
    }

    public function test_stornieren_und_neu_gibt_die_busse_frei_und_legt_neue_fahrtauftraege_an(): void
    {
        $ab = $this->confirmation($this->quote());
        $order = $this->plan($this->coach());
        $journey = "/api/journeys/{$ab['journey_id']}";
        $this->as(Role::Disponent)->postJson("/api/trip-orders/{$order->id}/issue")->assertOk();

        $this->assertSame('restart', $this->getJson("$journey/quote-status")->json('action'));
        $draft = $this->postJson("/api/documents/{$ab['id']}/restart", ['reason' => 'Rückfahrt dazu'])->assertCreated()->json('id');
        $this->assertSame(4, TripOrder::whereNotNull('cancelled_at')->count());

        // Im neuen Entwurf ist alles frei: Der Ausflug geht jetzt woanders hin
        $this->saveSection(TripOrder::where('title', 'like', '%Ausflug%')->sole()->legs()->sole()->journey_section_id, ['title' => 'Ausflug nach Villach', 'destination' => 'Villach'] + $this->figures(90))->assertOk();
        $this->assertSame($draft, $this->postJson("$journey/quote")->assertSuccessful()->json('id'));
        $this->postJson("/api/documents/$draft/finalize")->assertOk();

        // Der alte Fahrtauftrag bleibt, wie er war, der neue wird neu eingeteilt
        $this->assertNotNull($order->fresh()->vehicle_id);
        $new = TripOrder::whereNull('cancelled_at')->with('legs')->orderBy('bus_no')->orderBy('date_from')->get();
        $this->assertSame([4, 'Villach'], [$new->count(), $new[1]->legs[0]->destinationText()]);
        $this->assertSame([null, 'entwurf', $draft], [$new[0]->vehicle_id, $new[0]->status->value, $new[0]->document_id]);
    }

    public function test_neues_angebot_ersetzt_das_alte(): void
    {
        $quote = $this->quote();
        $journey = "/api/journeys/{$quote['journey_id']}";
        $this->as(Role::Disponent)->addRide($quote['journey_id'], ['destination' => 'Linz', 'date_from' => '2027-05-20', 'date_to' => '2027-05-20', 'pricing' => 'fest', 'price' => 500])->assertCreated();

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
        $this->as(Role::Disponent)->getJson($url)->assertJsonPath('trip_orders', ['count' => 4, 'to_plan' => 4] + $empty)
            ->assertJsonCount(4, 'trip_order_list')->assertJsonPath('trip_order_list.0.next_step.step', 'einteilen');
        // dieselbe Zusammenfassung im Beleg
        $this->getJson("/api/documents/{$ab['id']}")->assertJsonPath('journey.trip_orders.count', 4);

        $this->plan($this->coach());
        $this->getJson($url)->assertJsonPath('trip_orders.planned', 1)->assertJsonPath('trip_orders.to_plan', 3);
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
