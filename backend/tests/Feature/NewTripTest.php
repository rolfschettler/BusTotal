<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Customer;
use App\Models\Document;
use App\Models\Journey;
use App\Models\PricingSetting;
use App\Models\TripOrder;
use App\Models\User;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** „Neue Fahrt“: eine einzelne Fahrt in einem Schritt, als Angebot oder gleich als Auftrag mit Fahrtaufträgen. */
class NewTripTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(SettingsSeeder::class);
        PricingSetting::current()->update(['tax_rate' => 19, 'tax_rate_school' => 7]);
        $this->customer = Customer::factory()->create(['company_name' => 'Realschule Mitte']);
    }

    private function create(array $over = [], Role $role = Role::Disponent): TestResponse
    {
        return $this->actingAs(User::factory()->create(['role' => $role]), 'sanctum')->postJson('/api/new-trip', $over + [
            'customer_id' => $this->customer->id, 'pickup_place' => 'Schulhof', 'destination' => 'Ulm', 'date_from' => '2027-02-10', 'date_to' => '2027-02-11',
            'buses' => 1, 'price' => '1450.50', 'trip_kind' => 'gelegenheit', 'confirmed' => true,
        ]);
    }

    public function test_zugesagt_auftrag_ist_festgeschrieben_und_je_bus_gibt_es_einen_fahrtauftrag(): void
    {
        $answer = $this->create(['buses' => 2])->assertCreated()->json();

        $order = Document::with('lines')->findOrFail($answer['document_id']);
        $this->assertSame(['auftragsbestaetigung', 'festgeschrieben'], [$order->type->value, $order->status->value]);
        $this->assertSame($answer['number'], $order->number);
        $this->assertNotNull($order->number);
        // Der Preis gilt für alle Busse zusammen, nicht je Bus
        $this->assertEquals(1450.50, $order->net_total);
        $this->assertSame('2 Busse', $order->lines[0]->description);

        $trips = TripOrder::with('legs')->whereIn('id', $answer['trip_order_ids'])->orderBy('bus_no')->get();
        $this->assertSame([1, 2], $trips->pluck('bus_no')->all());
        foreach ($trips as $trip) {
            $this->assertSame('entwurf', $trip->status->value);
            $this->assertSame($this->customer->id, $trip->customer_id);
            $this->assertSame(['Schulhof', 'Ulm'], [$trip->legs[0]->pickupText(), $trip->legs[0]->destinationText()]);
            $this->assertSame(['2027-02-10', '2027-02-11'], [$trip->date_from->toDateString(), $trip->date_to->toDateString()]);
        }
        $this->assertSame('Fahrt nach Ulm', Journey::sole()->title);

        // Die Rückkehr gehört dazu; erst eine eigene Rückfahrt macht daraus eine reine Hinfahrt
        $section = Journey::sole()->sections()->sole();
        $this->assertSame('Hin und zurück', $section->kindLabel());
        $section->journey->sections()->create(['position' => 2, 'kind' => 'rueckfahrt', 'title' => 'Zurück']);
        $this->assertSame('Hinfahrt', $section->kindLabel());
    }

    /** Weitere Strecke zu einer Fahrt von Hand, bis zum festgeschriebenen geänderten Auftrag. */
    private function addSection(string $journey, array $vehicles): string
    {
        PricingSetting::current()->update(['price_per_km' => 2]);
        $this->actingAs(User::factory()->create(['role' => Role::Admin]), 'sanctum');
        $id = $this->postJson("/api/journeys/$journey/sections", [
            'kind' => 'vor_ort', 'start_on' => '2027-02-10', 'pickup_place' => 'Ulm', 'destination' => 'Blaubeuren',
            'own' => ['title' => 'Ausflug', 'loaded_km' => 60, 'drive_minutes' => 90, 'days' => 1], 'vehicles' => $vehicles,
        ])->assertCreated()->json('id');
        $this->change($journey);

        return (string) $id;
    }

    private function change(string $journey): void
    {
        $draft = $this->postJson("/api/journeys/$journey/quote")->assertSuccessful()->json('id');
        $this->postJson("/api/documents/$draft/finalize")->assertOk();
    }

    /** @return list<array{string, int, list<string>}> Typ, Nummer und Strecken je Bus */
    private function buses(): array
    {
        return TripOrder::with('legs')->whereNull('cancelled_at')->get()
            ->map(fn (TripOrder $o) => [(string) $o->vehicle_type?->value, $o->bus_no, $o->legs->pluck('title')->all()])->sort()->values()->all();
    }

    public function test_weitere_strecke_mit_fahrzeugtyp_faehrt_derselbe_bus(): void
    {
        $ids = $this->create(['buses' => 2])->assertCreated()->json('trip_order_ids');
        $driver = \App\Models\Driver::factory()->create();
        TripOrder::findOrFail($ids[0])->forceFill(['driver_id' => $driver->id])->save();
        $journey = Journey::sole()->id;

        $this->addSection($journey, [['type' => 'reisebus', 'count' => 2]]);
        $both = ['Fahrt nach Ulm', 'Ausflug'];
        $this->assertSame([['reisebus', 1, $both], ['reisebus', 2, $both]], $this->buses());
        $this->assertEqualsCanonicalizing($ids, TripOrder::pluck('id')->all());
        $this->assertSame($driver->id, TripOrder::findOrFail($ids[0])->driver_id);

        // Die Heimfahrt der Gäste geht nicht verloren
        $order = TripOrder::findOrFail($ids[0]);
        $this->assertSame('Schulhof', $order->homewardText());
        $this->assertStringContainsString('Rückfahrt der Gäste nach Schulhof', app(\App\Services\TripOrderPdf::class)->html($order));

        // Fällt der Ausflug wieder weg, bleiben es dieselben zwei Aufträge
        $section = Journey::sole()->sections()->where('title', 'Ausflug')->sole();
        $this->deleteJson("/api/journeys/$journey/sections/{$section->id}")->assertSuccessful();
        $this->change($journey);
        $this->assertSame([['reisebus', 1, ['Fahrt nach Ulm']], ['reisebus', 2, ['Fahrt nach Ulm']]], $this->buses());
        $this->assertEqualsCanonicalizing($ids, TripOrder::pluck('id')->all());
    }

    public function test_weitere_strecke_mit_weniger_oder_mehr_bussen(): void
    {
        $this->create(['buses' => 2])->assertCreated();
        $this->addSection(Journey::sole()->id, [['type' => 'reisebus', 'count' => 1]]);
        $this->assertSame([['', 2, ['Fahrt nach Ulm']], ['reisebus', 1, ['Fahrt nach Ulm', 'Ausflug']]], $this->buses());
    }

    public function test_weitere_strecke_mit_zusaetzlichem_bus(): void
    {
        $this->create(['buses' => 1])->assertCreated();
        $this->addSection(Journey::sole()->id, [['type' => 'reisebus', 'count' => 2]]);
        $this->assertSame([['reisebus', 1, ['Fahrt nach Ulm', 'Ausflug']], ['reisebus', 2, ['Ausflug']]], $this->buses());
    }

    public function test_beleg_nennt_abholort_ziel_und_zahl_der_busse(): void
    {
        $order = Document::findOrFail($this->create(['buses' => 2])->assertCreated()->json('document_id'));
        $html = app(\App\Services\DocumentPdf::class)->html($order);
        $this->assertStringContainsString('Abholort: Schulhof · Ziel: Ulm', $html);
        $this->assertStringContainsString('2 Busse', $html);
        $this->assertStringNotContainsString('× Fahrzeug', $html);
    }

    public function test_noch_nicht_zugesagt_angebot_als_entwurf_ohne_fahrtauftrag(): void
    {
        $answer = $this->create(['confirmed' => false])->assertCreated()->assertJson(['number' => null, 'trip_order_ids' => []])->json();

        $quote = Document::findOrFail($answer['document_id']);
        $this->assertSame(['angebot', 'entwurf'], [$quote->type->value, $quote->status->value]);
        $this->assertSame(0, TripOrder::count());
    }

    public function test_die_busse_des_angebots_kommen_nach_der_zusage_in_die_fahrtauftraege(): void
    {
        $id = $this->create(['confirmed' => false, 'buses' => 3])->json('document_id');
        $this->postJson("/api/documents/$id/finalize")->assertOk();
        $order = $this->postJson("/api/documents/$id/convert", ['type' => 'auftragsbestaetigung'])->assertCreated()->json('id');
        $this->postJson("/api/documents/$order/finalize")->assertOk();

        $this->assertSame([1, 2, 3], TripOrder::orderBy('bus_no')->pluck('bus_no')->all());
    }

    public function test_angebot_ohne_preis_geht_laesst_sich_so_aber_nicht_festschreiben(): void
    {
        $id = $this->create(['confirmed' => false, 'price' => null])->assertCreated()->json('document_id');

        $this->postJson("/api/documents/$id/finalize")->assertUnprocessable()->assertJsonPath('errors.document', ['Bitte den Preis eintragen.']);
    }

    public function test_auftrag_ohne_preis_wird_abgelehnt_und_nichts_entsteht(): void
    {
        $this->create(['price' => null])->assertUnprocessable()->assertJsonPath('errors.price.0', 'Bitte den vereinbarten Preis angeben.');
        $this->create(['price' => 0])->assertUnprocessable()->assertJsonValidationErrors('price');

        $this->assertSame([0, 0], [Journey::count(), Document::count()]);
    }

    public function test_pflichtangaben_und_reihenfolge_der_tage(): void
    {
        $this->create(['customer_id' => null, 'destination' => '', 'date_from' => null, 'date_to' => null, 'buses' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors(['customer_id', 'destination', 'date_from', 'date_to', 'buses']);
        $this->create(['date_to' => '2027-02-09'])->assertUnprocessable()->assertJsonPath('errors.date_to.0', 'Die Rückkehr liegt vor der Abreise.');
    }

    public function test_die_fahrtart_bestimmt_den_steuersatz(): void
    {
        $id = $this->create(['trip_kind' => 'schule'])->assertCreated()->json('document_id');

        $this->assertEquals(7, Document::with('lines')->findOrFail($id)->lines[0]->tax_rate);
    }

    public function test_rechte(): void
    {
        $this->create([], Role::Buchhaltung)->assertCreated();
        $this->create([], Role::Fahrer)->assertForbidden();
    }
}
