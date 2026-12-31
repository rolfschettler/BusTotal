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
use App\Routing\DrivingTimePlanner;
use App\Services\DocumentService;
use App\Services\RouteComparison;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Angebot von Hand, Strecke erst danach geplant: Preis und Reisetage bleiben, Abweichungen werden gezeigt. Nach der Zusage ist die Strecke fest. */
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

    /**
     * Ehingen – Villach vom 25. bis 27.05.2027 mit festem Preis, als Auftrag bestätigt.
     *
     * @param  ?bool  $back  Strecke vor der Zusage geplant: nur hin (false), hin und zurück (true), gar nicht (null)
     */
    private function byHand(bool $confirm = true, ?bool $back = null): Journey
    {
        $customer = Customer::factory()->create(['company_name' => 'Gymnasium', 'street' => 'Schulstr. 1', 'postal_code' => '89584', 'city' => 'Ehingen']);
        $id = $this->postJson('/api/documents', ['type' => 'angebot', 'customer_id' => $customer->id, 'subject' => 'Villach', 'service_date_from' => '2027-05-25', 'service_date_to' => '2027-05-27',
            'pickup_place' => 'Schule', 'destination' => 'Villach', 'lines' => [['title' => 'Fahrpreis', 'quantity' => 1, 'unit' => 'Stk', 'unit_price' => 600, 'tax_rate' => 19]]])->assertCreated()->json('id');
        if ($back !== null) {
            $this->plan(Journey::firstOrFail(), $back);
        }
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

    private function assertPromised(TestResponse $answer): void
    {
        $answer->assertUnprocessable()->assertJsonPath('errors.journey.0', fn ($m) => str_contains($m, '„Stornieren und neu“'));
    }

    private function checks(Journey $journey): array
    {
        return array_column($this->getJson("/api/journeys/{$journey->id}")->assertOk()->json('route_check'), 'kind');
    }

    public function test_strecke_nach_dem_angebot_aendert_weder_tage_noch_preis_und_ist_nach_der_zusage_fest(): void
    {
        $journey = $this->byHand(true, false);
        $detail = $this->getJson("/api/journeys/{$journey->id}")->assertOk()->json();
        // Die eintägige Hinfahrt verkürzt die Reise nicht
        $this->assertSame(['2027-05-25', '2027-05-27', '2027-05-25'], [$detail['date_from'], $detail['date_to'], $detail['sections'][0]['start_on']]);
        $this->assertSame(['von_hand', 0, 'restart'], [$detail['quote']['sections'][0]['state'], $detail['quote']['pending'], $detail['quote']['action']]);
        $this->assertSame(['rueckfahrt_fehlt'], array_column($detail['route_check'], 'kind'));

        // Acht Stunden mehr als nötig sind kein Widerspruch, die berechnete Ankunft steht am Feld im Fahrtauftrag
        $order = $this->times();
        $times = $this->getJson('/api/trip-orders/'.$order->id)->assertOk()->json('legs.0.route_times');
        $this->assertSame(['at' => '2027-05-25T10:00:00+00:00', 'state' => 'passt'], $times['arrival_at']);
        $this->assertSame(['reisebus', 288], [$order->vehicle_type->value, (int) $order->legs[0]->route['trip']['loaded_km']]);
        $this->assertSame('714.00', Document::where('type', 'auftragsbestaetigung')->sole()->gross_total);

        $url = "/api/journeys/{$journey->id}/sections/{$journey->sections()->value('id')}";
        $this->assertPromised($this->putJson($url, ['title' => 'Villach', 'start_on' => '2027-05-26', 'vehicles' => [['type' => 'reisebus', 'count' => 2]], 'tour' => $this->tour(true)]));
        $this->assertPromised($this->postJson("/api/journeys/{$journey->id}/sections", $this->excursion()));
        $this->assertPromised($this->postJson("/api/journeys/{$journey->id}/quote"));
        $this->assertStringContainsString('„Stornieren und neu“', $this->getJson($url)->assertOk()->json('locked'));
        $this->putJson("/api/journeys/{$journey->id}", ['title' => 'Villach', 'customer_id' => Customer::factory()->create()->id])->assertUnprocessable()->assertJsonValidationErrors('customer_id');
        $this->putJson("/api/journeys/{$journey->id}", ['title' => 'Villach im Mai'])->assertOk();
    }

    public function test_rueckfahrt_ergaenzen_oder_nur_hinfahrt(): void
    {
        $journey = $this->byHand(false);
        $this->assertSame(['nicht_geplant'], $this->checks($journey));
        $this->plan($journey, false);
        $section = "/api/journeys/{$journey->id}/sections/{$journey->sections()->value('id')}";
        $this->getJson($section)->assertOk()->assertJsonPath('order.return_expected', true)->assertJsonPath('order.by_hand', true)->assertJsonPath('locked', null);

        $this->putJson($section, ['one_way' => true])->assertOk()->assertJsonPath('route_check', []);
        $this->putJson($section, ['one_way' => false])->assertOk()->assertJsonPath('route_check.0.kind', 'rueckfahrt_fehlt');

        $detail = $this->plan($journey, true)->assertJsonPath('sections.0.kind_label', 'Hin und zurück')->json();
        $this->assertSame([], $detail['route_check']);
        $this->assertSame('2027-05-27', $detail['date_to']);
    }

    public function test_ohne_strecke_zugesagt_verlangt_der_abgleich_nichts_unmoegliches(): void
    {
        $this->assertSame([], $this->checks($this->byHand()));
    }

    public function test_zu_knappe_zeiten_stehen_auf_reise_und_im_fahrtauftrag(): void
    {
        $journey = $this->byHand(true, true);
        $this->assertTrue(TripOrder::with('legs')->sole()->legs[0]->isRoundTrip());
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

    public function test_pause_auf_der_leeren_heimfahrt_zaehlt_mit(): void
    {
        $drives = [6060, 2220, 2160, 6120];
        $dwell = [0, 297, 0, 0];
        $plan = array_map(fn (int $s, int $d) => ['drive_s' => $s, 'dwell_s' => $d * 60, 'driver_free' => false], $drives, $dwell);
        $elapsed = (new DrivingTimePlanner)->plan($plan, 0, 0)['summary']['elapsed_s'];
        $this->assertSame(array_sum($drives) + 297 * 60 + 45 * 60, $elapsed);
        $leg = (new TripOrderLeg)->forceFill(['from_depot' => true, 'to_depot' => true, 'route' => ['trip' => [
            'elapsed_s' => $elapsed, 'round_trip' => true, 'stops' => [['label' => 'Friedrichshafen', 'dwell_minutes' => 0], ['label' => 'Ravensburg', 'dwell_minutes' => 297]],
            'legs' => array_map(fn (int $s, int $i) => ['duration_s' => $s, 'empty' => in_array($i, [0, 3], true)], $drives, array_keys($drives)),
        ]], 'starts_at' => '2026-12-15T06:45:00Z', 'departure_at' => '2026-12-15T08:30:00Z', 'arrival_at' => '2026-12-15T09:05:00Z',
            'return_at' => '2026-12-15T14:00:00Z', 'return_arrival_at' => '2026-12-15T14:40:00Z', 'ends_at' => '2026-12-15T16:25:00Z']);
        // 1:42 Fahrt und 45 Minuten Pause: vor 17:10 Uhr (UTC) ist der Bus nicht zurück
        $end = app(RouteComparison::class)->legTimes($leg)['ends_at'];
        $this->assertSame(['zu_knapp', '17:10'], [$end['state'], $end['planned']->format('H:i')]);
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
        // „Stornieren und neu“ ohne Änderung: dieselben Busse und Strecken, als neue Fahrtaufträge
        $documents->finalize($documents->restart($order, 'Falscher Text'));
        $valid = TripOrder::whereNull('cancelled_at')->with('legs')->orderBy('bus_no')->get();
        $this->assertSame([1, 2], $valid->pluck('bus_no')->all());
        $this->assertTrue($valid[1]->legs[0]->isRoundTrip());
        $this->assertSame(4, TripOrder::count());
    }

    public function test_nach_der_rueckerfassung_geht_auch_stornieren_und_neu_nicht(): void
    {
        $journey = $this->byHand(true, true);
        $order = $this->times();
        $order->forceFill(['status' => 'erledigt'])->save();
        $quote = fn () => $this->getJson("/api/journeys/{$journey->id}")->assertOk()->json('quote');
        $this->assertNull($quote()['action']);
        $this->assertStringContainsString('Rückerfassung zurücknehmen', $quote()['locked']);
        $url = '/api/documents/'.Document::where('type', 'auftragsbestaetigung')->value('id').'/restart';
        $this->postJson($url, ['reason' => 'Anderer Tag'])->assertUnprocessable()->assertJsonPath('errors.document.0', fn ($m) => str_contains($m, 'Rückerfassung zurücknehmen'));

        // Rückerfassung zurückgenommen: Der Weg ist wieder frei
        $order->fresh()->forceFill(['status' => 'ausgegeben'])->save();
        $this->assertSame('restart', $quote()['action']);
        $this->postJson($url, ['reason' => 'Anderer Tag'])->assertCreated();
        $this->assertNull($quote()['locked']);
        $this->postJson("/api/journeys/{$journey->id}/sections", $this->excursion())->assertCreated();
    }

    public function test_ohne_kilometer_wird_nie_gerechnet_und_der_entwurf_aendert_den_stand_nicht(): void
    {
        $journey = $this->byHand(false);
        app(DocumentService::class)->finalize(Document::sole());
        $this->seedPrices();
        $this->postJson("/api/journeys/{$journey->id}/sections", $this->excursion())->assertCreated();
        $draft = $this->postJson("/api/journeys/{$journey->id}/quote")->assertSuccessful()->json('id');

        // Bis zum Festschreiben gilt das alte Angebot mit seinem Betrag
        $order = Document::where('status', 'festgeschrieben')->sole();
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

    public function test_nach_der_rechnung_ist_alles_gesperrt(): void
    {
        $journey = $this->byHand(true, true);
        $this->times();
        $documents = app(DocumentService::class);
        $order = Document::where('type', 'auftragsbestaetigung')->sole();
        $invoice = $documents->convert($order, DocumentType::Rechnung);

        // Schon der Entwurf der Rechnung zählt
        $quote = fn () => $this->getJson("/api/journeys/{$journey->id}")->assertOk()->json('quote');
        $this->assertStringContainsString('Rechnungsentwurf', $quote()['locked']);
        $this->assertNull($quote()['action']);
        $this->postJson("/api/journeys/{$journey->id}/sections", $this->excursion())->assertUnprocessable()->assertJsonPath('errors.journey.0', $quote()['locked']);
        $this->postJson("/api/documents/{$order->id}/restart", ['reason' => 'Anderer Tag'])->assertUnprocessable()->assertJsonPath('errors.document.0', $quote()['locked']);

        TripOrder::sole()->forceFill(['status' => 'erledigt'])->save();
        $documents->finalize($invoice);
        $this->assertStringContainsString('zuerst die Rechnung stornieren', $quote()['locked']);
        $this->postJson("/api/documents/{$order->id}/restart", ['reason' => 'Anderer Tag'])->assertUnprocessable()->assertJsonPath('errors.document.0', $quote()['locked']);
    }
}
