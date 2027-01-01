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
use Tests\Concerns\PlansRides;
use Tests\TestCase;

/** Strecke gegenüber den Uhrzeiten im Fahrtauftrag, und ab wann sie sich nicht mehr ändern lässt. */
class RouteComparisonTest extends TestCase
{
    use PlansRides;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::fake();
        $this->seed(SettingsSeeder::class);
        PricingSetting::current()->update(['price_per_km' => 2, 'empty_km_percent' => 100, 'tax_rate' => 19, 'minimum_price' => 100]);
        CompanySetting::current()->update(['name' => 'Busreisen Muster GmbH', 'street' => 'Hafenstr. 5', 'postal_code' => '20457', 'city' => 'Hamburg', 'tax_number' => '12/345/67890', 'payment_term_days' => 14]);
        $this->actingAs(User::factory()->create(['role' => Role::Admin]), 'sanctum');
    }

    /** Ehingen – Villach vom 25. bis 27.05.2027 nach Strecke, geplant und als Auftrag bestätigt */
    private function journey(bool $confirm = true): Journey
    {
        $customer = Customer::factory()->create(['company_name' => 'Gymnasium', 'street' => 'Schulstr. 1', 'postal_code' => '89584', 'city' => 'Ehingen']);
        $id = $this->postJson('/api/new-trip', ['pricing' => 'strecke', 'customer_id' => $customer->id, 'pickup_place' => 'Schule', 'destination' => 'Villach', 'date_from' => '2027-05-25', 'date_to' => '2027-05-27',
            'one_way' => false, 'abroad' => false, 'vehicle_type' => 'reisebus', 'buses' => 1])->assertCreated()->json('journey_id');
        $journey = Journey::findOrFail($id);
        $this->plan($journey, true)->assertOk();
        $offer = $this->postJson("/api/journeys/$id/quote")->assertSuccessful()->json('id');
        if ($confirm) {
            $documents = app(DocumentService::class);
            $documents->finalize($documents->convert($documents->finalize(Document::findOrFail($offer)), DocumentType::Auftragsbestaetigung));
        }

        return $journey->fresh();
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
            'drive_s' => $back ? 29400 : 14700, 'elapsed_s' => $back ? 29400 + $stay * 60 : 14700, 'days' => $back ? 3 : 1, 'round_trip' => $back,
            'stops' => [['label' => 'Schule', 'dwell_minutes' => 0, 'driver_free' => false], ['label' => 'Villach', 'dwell_minutes' => $back ? $stay : 0, 'driver_free' => $back]], 'legs' => $legs];
    }

    private function plan(Journey $journey, bool $back): TestResponse
    {
        return $this->saveSection($journey->sections()->value('id'), ['title' => 'Villach', 'start_on' => '2027-05-25', 'one_way' => ! $back, 'tour' => $this->tour($back)]);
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

    public function test_nach_der_zusage_ist_die_strecke_fest(): void
    {
        $journey = $this->journey();
        $detail = $this->getJson("/api/journeys/{$journey->id}")->assertOk()->json();
        $this->assertSame(['2027-05-25', '2027-05-27', 'Hin und zurück'], [$detail['date_from'], $detail['date_to'], $detail['sections'][0]['kind_label']]);
        $this->assertSame(['aktuell', 0, 'restart'], [$detail['quote']['sections'][0]['state'], $detail['quote']['pending'], $detail['quote']['action']]);

        // Acht Stunden mehr als nötig sind kein Widerspruch, die berechnete Ankunft steht am Feld im Fahrtauftrag
        $order = $this->times();
        $this->assertSame([], $this->checks($journey));
        $times = $this->getJson('/api/trip-orders/'.$order->id)->assertOk()->json('legs.0.route_times');
        $this->assertSame(['at' => '2027-05-25T10:00:00+00:00', 'state' => 'passt'], $times['arrival_at']);

        $this->assertPromised($this->plan($journey, false));
        $this->assertPromised($this->postJson("/api/journeys/{$journey->id}/quote"));
        $this->assertStringContainsString('„Stornieren und neu“', $this->getJson($this->sectionUrl($journey->sections()->value('id')))->assertOk()->json('locked'));
        $this->putJson("/api/journeys/{$journey->id}", ['title' => 'Villach', 'customer_id' => Customer::factory()->create()->id])->assertUnprocessable()->assertJsonValidationErrors('customer_id');
        $this->putJson("/api/journeys/{$journey->id}", ['title' => 'Villach im Mai'])->assertOk();
    }

    /** Eine Fahrt kommt nach dem Angebot dazu: Der Abgleich nennt sie, bis ihre Strecke geplant ist */
    public function test_noch_nicht_geplante_fahrt_steht_im_abgleich(): void
    {
        $id = $this->collection();
        $first = $this->addRide($id)->assertCreated()->json('ride.id');
        $this->saveSection($first, $this->figures(400))->assertOk();
        $this->postJson("/api/journeys/$id/quote")->assertSuccessful();
        $second = $this->addRide($id, ['date_from' => '2027-05-12', 'date_to' => '2027-05-12'])->assertCreated()->json('ride.id');

        $this->assertSame(['nicht_geplant'], $this->checks(Journey::findOrFail($id)));
        $this->saveSection($second, $this->figures(50))->assertOk();
        $this->assertSame([], $this->checks(Journey::findOrFail($id)));
    }

    public function test_zu_knappe_zeiten_stehen_auf_reise_und_im_fahrtauftrag(): void
    {
        $journey = $this->journey();
        $this->assertTrue(TripOrder::with('legs')->sole()->legs[0]->isRoundTrip());
        // Vier Stunden Fahrt in zwei Stunden, und zurück nach drei
        $order = $this->times(['arrival_at' => '2027-05-25T08:00:00Z', 'return_arrival_at' => '2027-05-27T11:00:00Z']);

        $this->assertSame(['zu_knapp', 'zu_knapp'], $this->checks($journey));
        $data = $this->getJson("/api/trip-orders/{$order->id}")->assertOk()->json();
        $this->assertSame('zu_knapp', $data['legs'][0]['route_times']['arrival_at']['state']);
        $this->assertCount(2, array_filter($data['warnings'], fn ($w) => $w['code'] === 'route_times'));

        // Nur die Eckdaten: Hin und zurück in sechs Stunden geht nicht
        $order->legs[0]->forceFill(['staging_at' => null, 'departure_at' => null, 'arrival_at' => null, 'return_at' => null, 'return_arrival_at' => null, 'ends_at' => '2027-05-25T10:00:00Z'])->save();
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

    /** „Stornieren und neu“ ohne Änderung: dieselbe Strecke, als neuer Fahrtauftrag */
    public function test_stornieren_und_neu_ohne_aenderung(): void
    {
        $this->journey();
        $documents = app(DocumentService::class);
        $documents->finalize($documents->restart(Document::where('type', 'auftragsbestaetigung')->sole(), 'Falscher Text'));
        $this->assertTrue(TripOrder::whereNull('cancelled_at')->with('legs')->sole()->legs[0]->isRoundTrip());
        $this->assertSame(2, TripOrder::count());
    }

    public function test_nach_der_rueckerfassung_geht_auch_stornieren_und_neu_nicht(): void
    {
        $journey = $this->journey();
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
        $this->plan($journey, false)->assertOk();
    }

    public function test_bis_zum_festschreiben_gilt_das_alte_angebot(): void
    {
        $journey = $this->journey(false);
        $old = app(DocumentService::class)->finalize(Document::sole());
        $this->saveSection($journey->sections()->value('id'), $this->figures(800, 30000, 3))->assertOk();
        $this->postJson("/api/journeys/{$journey->id}/quote")->assertSuccessful();

        $this->assertSame(2, Document::count());
        $this->getJson("/api/journeys/{$journey->id}")->assertOk()->assertJsonPath('stage_document_id', $old->id)->assertJsonPath('amount', $old->gross_total)->assertJsonPath('stage_draft', false);
    }

    public function test_nach_der_rechnung_ist_alles_gesperrt(): void
    {
        $journey = $this->journey();
        $this->times();
        $documents = app(DocumentService::class);
        $order = Document::where('type', 'auftragsbestaetigung')->sole();
        $invoice = $documents->convert($order, DocumentType::Rechnung);

        // Schon der Entwurf der Rechnung zählt
        $quote = fn () => $this->getJson("/api/journeys/{$journey->id}")->assertOk()->json('quote');
        $this->assertStringContainsString('Rechnungsentwurf', $quote()['locked']);
        $this->assertNull($quote()['action']);
        $this->plan($journey, false)->assertUnprocessable()->assertJsonPath('errors.journey.0', $quote()['locked']);
        $this->postJson("/api/documents/{$order->id}/restart", ['reason' => 'Anderer Tag'])->assertUnprocessable()->assertJsonPath('errors.document.0', $quote()['locked']);

        TripOrder::sole()->forceFill(['status' => 'erledigt'])->save();
        $documents->finalize($invoice);
        $this->assertStringContainsString('zuerst die Rechnung stornieren', $quote()['locked']);
        $this->postJson("/api/documents/{$order->id}/restart", ['reason' => 'Anderer Tag'])->assertUnprocessable()->assertJsonPath('errors.document.0', $quote()['locked']);
    }
}
