<?php

namespace Tests\Feature;

use App\Enums\DocumentType;
use App\Enums\Role;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\Document;
use App\Models\Journey;
use App\Models\PricingSetting;
use App\Models\TripOrder;
use App\Models\TripOrderLeg;
use App\Models\User;
use App\Services\DocumentService;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Angebot von Hand, Strecke erst danach geplant: Preis, Reisetage und Uhrzeiten bleiben, Abweichungen werden gezeigt statt überschrieben. */
class RouteComparisonTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::fake();
        $this->seed(SettingsSeeder::class);
        CompanySetting::current()->update(['name' => 'Busreisen Muster GmbH', 'street' => 'Hafenstr. 5', 'postal_code' => '20457', 'city' => 'Hamburg', 'tax_number' => '12/345/67890', 'payment_term_days' => 14]);
        $this->actingAs(User::factory()->create(['role' => Role::Admin]), 'sanctum');
    }

    /** Ehingen – Villach vom 25. bis 27.05.2027 mit festem Preis, als Auftrag bestätigt */
    private function byHand(bool $confirm = true): Journey
    {
        $customer = Customer::factory()->create(['company_name' => 'Gymnasium', 'street' => 'Schulstr. 1', 'postal_code' => '89584', 'city' => 'Ehingen']);
        $id = $this->postJson('/api/documents', ['type' => 'angebot', 'customer_id' => $customer->id, 'subject' => 'Villach', 'service_date_from' => '2027-05-25', 'service_date_to' => '2027-05-27',
            'pickup_place' => 'Schule', 'destination' => 'Villach', 'lines' => [['title' => 'Fahrpreis', 'quantity' => 1, 'unit' => 'Stk', 'unit_price' => 600, 'tax_rate' => 19]]])->assertCreated()->json('id');
        if ($confirm) {
            $documents = app(DocumentService::class);
            $documents->finalize($documents->convert($documents->finalize(Document::findOrFail($id)), DocumentType::Auftragsbestaetigung));
        }

        return Journey::firstOrFail();
    }

    /** Anfahrt 5 Minuten, je Richtung 4 Stunden mit Gästen; hin und zurück mit 38 Stunden Aufenthalt */
    private function tour(bool $back): array
    {
        $leg = fn (string $from, string $to, int $s, bool $empty = false) => ['from' => $from, 'to' => $to, 'distance_m' => $s * 20, 'duration_s' => $s, 'empty' => $empty];
        $legs = [$leg('Hof', 'Schule', 300, true), $leg('Schule', 'Villach', 14400)];
        $stay = 38 * 60;
        if ($back) {
            array_push($legs, $leg('Villach', 'Schule', 14400), $leg('Schule', 'Hof', 300, true));
        }

        // Rückweg: neuer Tag nach der Übernachtung, Anfahrt und Hinfahrt zusammen über der Grenze von 4,5 Stunden nicht
        return ['title' => 'Schule – Villach', 'trip_kind' => 'gelegenheit', 'loaded_km' => $back ? 576 : 288, 'empty_km' => $back ? 12 : 6,
            'drive_s' => $back ? 29400 : 14700, 'elapsed_s' => $back ? 29400 + $stay * 60 : 14700, 'days' => $back ? 2 : 1, 'round_trip' => $back,
            'stops' => [['label' => 'Schule', 'dwell_minutes' => 0, 'driver_free' => false], ['label' => 'Villach', 'dwell_minutes' => $back ? $stay : 0, 'driver_free' => $back]], 'legs' => $legs];
    }

    private function plan(Journey $journey, bool $back, array $over = [])
    {
        return $this->putJson("/api/journeys/{$journey->id}/sections/{$journey->sections()->value('id')}", $over + [
            'title' => 'Villach', 'start_on' => '2027-05-25', 'vehicles' => [['type' => 'reisebus', 'count' => 1]], 'tour' => $this->tour($back)])->assertOk();
    }

    private function times(array $over = []): TripOrder
    {
        $order = TripOrder::with('legs')->firstOrFail();
        $this->putJson("/api/trip-orders/{$order->id}", ['legs' => [$over + ['id' => $order->legs[0]->id,
            'starts_at' => '2027-05-25T04:00:00Z', 'staging_at' => '2027-05-25T05:00:00Z', 'departure_at' => '2027-05-25T06:00:00Z', 'arrival_at' => '2027-05-25T18:00:00Z',
            'return_at' => '2027-05-27T08:00:00Z', 'return_arrival_at' => '2027-05-27T12:00:00Z', 'ends_at' => '2027-05-27T12:30:00Z']]])->assertOk();

        return $order->fresh('legs');
    }

    private function checks(Journey $journey): array
    {
        return array_column($this->getJson("/api/journeys/{$journey->id}")->assertOk()->json('route_check'), 'kind');
    }

    public function test_strecke_nach_dem_auftrag_aendert_weder_tage_noch_preis_noch_uhrzeiten(): void
    {
        $journey = $this->byHand();
        $this->assertSame(['nicht_geplant'], $this->checks($journey));
        $before = $this->times();

        $detail = $this->plan($journey, false, ['start_on' => '2027-05-26'])->json();
        // Der Tag steht im Auftrag, die eintägige Hinfahrt verkürzt die Reise nicht
        $this->assertSame(['2027-05-25', '2027-05-27', '2027-05-25'], [$detail['date_from'], $detail['date_to'], $detail['sections'][0]['start_on']]);
        $this->assertSame(['von_hand', 0], [$detail['quote']['sections'][0]['state'], $detail['quote']['pending']]);
        $this->assertSame(['rueckfahrt_fehlt'], array_column($detail['route_check'], 'kind'));

        // Acht Stunden mehr als nötig sind kein Widerspruch, die berechnete Ankunft steht am Feld im Fahrtauftrag
        $times = $this->getJson('/api/trip-orders/'.$before->id)->assertOk()->json('legs.0.route_times');
        $this->assertSame(['at' => '2027-05-25T10:00:00+00:00', 'state' => 'passt'], $times['arrival_at']);

        // Derselbe Fahrtauftrag, jetzt mit Strecke und Fahrzeugtyp
        $order = TripOrder::with('legs')->sole();
        $this->assertSame([$before->id, 'reisebus'], [$order->id, $order->vehicle_type->value]);
        $this->assertSame(288, (int) $order->legs[0]->route['trip']['loaded_km']);
        foreach (TripOrderLeg::MOMENTS as $field) {
            $this->assertEquals($before->legs[0]->{$field}, $order->legs[0]->{$field}, $field);
        }
        $this->assertSame('714.00', Document::where('type', 'auftragsbestaetigung')->sole()->gross_total);
    }

    public function test_rueckfahrt_ergaenzen_oder_nur_hinfahrt(): void
    {
        $journey = $this->byHand();
        $this->times();
        $this->plan($journey, false);
        $section = "/api/journeys/{$journey->id}/sections/{$journey->sections()->value('id')}";

        // Die Planung kennt Abfahrt und Aufenthalt schon aus dem Fahrtauftrag
        $this->getJson($section)->assertOk()->assertJsonPath('order.return_expected', true)->assertJsonPath('order.by_hand', true)->assertJsonPath('order.date_fixed', true)
            ->assertJsonPath('order.depot_time', '06:00')->assertJsonPath('order.departure_at', '2027-05-25T06:00:00+00:00')->assertJsonPath('order.return_at', '2027-05-27T08:00:00+00:00');

        $this->putJson($section, ['one_way' => true])->assertOk()->assertJsonPath('route_check', []);
        $this->putJson($section, ['one_way' => false])->assertOk()->assertJsonPath('route_check.0.kind', 'rueckfahrt_fehlt');

        $detail = $this->plan($journey, true)->assertJsonPath('sections.0.kind_label', 'Hin und zurück')->json();
        $this->assertSame([], $detail['route_check']);
        $this->assertSame('2027-05-27', $detail['date_to']);
        $this->assertTrue(TripOrder::with('legs')->sole()->legs[0]->isRoundTrip());
    }

    public function test_zu_knappe_zeiten_stehen_auf_reise_und_im_fahrtauftrag(): void
    {
        $journey = $this->byHand();
        $this->plan($journey, true);
        // Vier Stunden Fahrt in zwei Stunden, und zurück nach drei
        $order = $this->times(['arrival_at' => '2027-05-25T08:00:00Z', 'return_arrival_at' => '2027-05-27T11:00:00Z']);

        $this->assertSame(['zu_knapp', 'zu_knapp'], $this->checks($journey));
        $data = $this->getJson("/api/trip-orders/{$order->id}")->assertOk()->json();
        $this->assertSame('zu_knapp', $data['legs'][0]['route_times']['arrival_at']['state']);
        $this->assertCount(2, array_filter($data['warnings'], fn ($w) => $w['code'] === 'route_times'));

        // Nur die Eckdaten: Hin und zurück in sechs Stunden geht nicht
        $this->times(['staging_at' => null, 'departure_at' => null, 'arrival_at' => null, 'return_at' => null, 'return_arrival_at' => null, 'ends_at' => '2027-05-25T10:00:00Z', 'date_to' => '2027-05-25']);
        $this->assertSame(['zu_knapp'], $this->checks($journey));
    }

    public function test_im_entwurf_bleibt_die_rueckkehr_und_mehrere_busse_bekommen_je_einen_auftrag(): void
    {
        $journey = $this->byHand(false);
        $this->plan($journey, true, ['start_on' => '2027-05-26', 'vehicles' => [['type' => 'reisebus', 'count' => 2]]]);
        $offer = Document::sole();
        $this->assertSame(['2027-05-26', '2027-05-28'], [$offer->service_date_from->toDateString(), $offer->service_date_to->toDateString()]);
        $this->assertSame('2027-05-28', $journey->fresh()->date_to->toDateString());

        $documents = app(DocumentService::class);
        $order = $documents->finalize($documents->convert($documents->finalize($offer), DocumentType::Auftragsbestaetigung));
        $this->assertSame(2, TripOrder::count());
        // „Auftrag ändern“ behält Busse und Strecke
        $ids = TripOrder::orderBy('bus_no')->pluck('id')->all();
        $documents->finalize($documents->revise($order));
        $this->assertSame($ids, TripOrder::orderBy('bus_no')->pluck('id')->all());
    }

    public function test_ausgegeben_muss_neu_gedruckt_werden_und_rueckerfasst_bleibt_unveraendert(): void
    {
        $journey = $this->byHand();
        $order = $this->times();
        $order->forceFill(['status' => 'ausgegeben', 'number' => 'FA-1'])->save();
        $this->plan($journey, false);
        $this->assertNotNull($order->fresh()->changed_at);

        $order->fresh()->forceFill(['status' => 'erledigt'])->save();
        $url = "/api/journeys/{$journey->id}/sections/{$journey->sections()->value('id')}";
        $this->putJson($url, ['title' => 'Villach', 'start_on' => '2027-05-25', 'vehicles' => [['type' => 'reisebus', 'count' => 1]], 'tour' => $this->tour(true)])
            ->assertUnprocessable()->assertJsonPath('errors.journey.0', fn ($m) => str_contains($m, 'Rückerfassung zurücknehmen'));
        $this->assertStringContainsString('Rückerfassung zurücknehmen', $this->getJson($url)->assertOk()->json('locked'));
        $this->assertFalse($order->fresh('legs')->legs[0]->isRoundTrip());

        // Hinzufügen und Entfernen gehen auch nicht, ein anderer Preis schon
        $this->postJson("/api/journeys/{$journey->id}/sections", $this->excursion())->assertUnprocessable()->assertJsonValidationErrors(['journey']);
        $this->deleteJson($url)->assertUnprocessable();
        $quote = $this->getJson("/api/journeys/{$journey->id}")->assertOk()->json('quote');
        $this->assertSame([false, 'change_order', null], [$quote['sections'][0]['editable'], $quote['action'], $quote['blocked']]);

        // Rückerfassung zurückgenommen: Alles geht wieder
        $order->fresh()->forceFill(['status' => 'ausgegeben'])->save();
        $this->getJson($url)->assertOk()->assertJsonPath('locked', null);
        $this->postJson("/api/journeys/{$journey->id}/sections", $this->excursion())->assertCreated();

        // Vor der Rückerfassung geändert, aber nicht mehr in den Auftrag übernommen: „Auftrag ändern“ führt nirgends hin und fehlt
        $order->fresh()->forceFill(['status' => 'erledigt'])->save();
        $quote = $this->getJson("/api/journeys/{$journey->id}")->assertOk()->json('quote');
        $this->assertSame([1, null], [$quote['pending'], $quote['action']]);
        $this->assertStringContainsString('Rückerfassung zurücknehmen', $quote['blocked']);
    }

    public function test_ohne_kilometer_wird_nie_gerechnet_und_der_entwurf_aendert_den_stand_nicht(): void
    {
        $journey = $this->byHand();
        $this->seedPrices();
        $this->postJson("/api/journeys/{$journey->id}/sections", $this->excursion())->assertCreated();
        $draft = $this->postJson("/api/journeys/{$journey->id}/quote")->assertSuccessful()->json('id');

        // Bis zum Festschreiben gilt der bestätigte Auftrag mit seinem Betrag
        $order = Document::where('type', 'auftragsbestaetigung')->where('status', 'festgeschrieben')->sole();
        $detail = fn () => $this->getJson("/api/journeys/{$journey->id}")->assertOk()->json();
        $this->assertSame([$order->id, '714.00', false], [$detail()['stage_document_id'], $detail()['amount'], $detail()['stage_draft']]);

        // Festpreis im Entwurf gelöscht: Aktualisieren erfindet keinen neuen
        $byHand = $journey->sections()->orderBy('position')->first();
        app(DocumentService::class)->removeSectionLines(Document::findOrFail($draft), $byHand->id);
        $before = Document::findOrFail($draft)->net_total;
        $this->assertSame(['ohne_preis', 'aktuell'], array_column($detail()['quote']['sections'], 'state'));
        $this->assertSame([0, null], [$detail()['quote']['pending'], $detail()['quote']['action']]);
        $this->postJson("/api/journeys/{$journey->id}/quote")->assertSuccessful();
        $this->assertSame($before, Document::findOrFail($draft)->net_total);

        // Geplant: jetzt lässt sie sich rechnen
        $this->plan($journey, true);
        $this->assertSame(['neu', 'sync'], [$detail()['quote']['sections'][0]['state'], $detail()['quote']['action']]);
        $this->postJson("/api/journeys/{$journey->id}/quote")->assertSuccessful();
        $this->assertSame(0, $detail()['quote']['pending']);
    }

    private function seedPrices(): void
    {
        PricingSetting::current()->update(['price_per_km' => 2, 'empty_km_percent' => 100, 'tax_rate' => 19, 'minimum_price' => 100]);
    }

    private function excursion(): array
    {
        return ['kind' => 'vor_ort', 'own' => ['title' => 'Ausflug', 'loaded_km' => 50, 'drive_minutes' => 60, 'days' => 1], 'vehicles' => [['type' => 'reisebus', 'count' => 1]]];
    }

    public function test_nach_der_rechnung_keine_neue_strecke_die_von_hand_berechnete_laesst_sich_noch_planen(): void
    {
        $journey = $this->byHand();
        $this->times();
        $documents = app(DocumentService::class);
        $invoice = $documents->convert(Document::where('type', 'auftragsbestaetigung')->sole(), DocumentType::Rechnung);

        // Schon der Entwurf der Rechnung zählt
        $quote = $this->getJson("/api/journeys/{$journey->id}")->assertOk()->json('quote');
        $this->assertStringContainsString('Rechnungsentwurf', $quote['locked']);
        $this->assertTrue($quote['sections'][0]['editable']);
        $this->postJson("/api/journeys/{$journey->id}/sections", $this->excursion())->assertUnprocessable()->assertJsonPath('errors.journey.0', $quote['locked']);
        $this->plan($journey, true);
        $this->assertTrue(TripOrder::with('legs')->sole()->legs[0]->isRoundTrip());

        TripOrder::sole()->forceFill(['status' => 'erledigt'])->save();
        $documents->finalize($invoice);
        $this->assertStringContainsString('zuerst die Rechnung stornieren', $this->getJson("/api/journeys/{$journey->id}")->json('quote.locked'));
        $this->assertFalse($this->getJson("/api/journeys/{$journey->id}")->json('quote.sections.0.editable'));
        $this->putJson("/api/journeys/{$journey->id}/sections/{$journey->sections()->value('id')}", ['one_way' => true])->assertOk();
    }
}
