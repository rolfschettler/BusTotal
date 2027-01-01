<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\Document;
use App\Models\Driver;
use App\Models\JourneySection;
use App\Models\PricingSetting;
use App\Models\TripOrder;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\DocumentPdf;
use App\Services\TripOrderPdf;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Reise: eine Sammlung einzelner Fahrten mit einem Auftrag und einer Rechnung (docs/fachlich/ablauf-fahrten.md, Abschnitt 4). */
class CollectionTripTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private string $journey;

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
        $this->journey = $this->postJson('/api/journeys', ['title' => 'Klassenfahrt', 'customer_id' => $this->customer->id])->assertCreated()->assertJsonPath('collection', true)->json('id');
    }

    /** Eine Fahrt hinzufügen: hin und zurück vom 10. bis 12.02., Festpreis, ein neuer Bus */
    private function ride(array $over = []): TestResponse
    {
        return $this->postJson("/api/journeys/{$this->journey}/rides", $over + [
            'way' => 'hin_rueck', 'pickup_place' => 'Ulm', 'destination' => 'Schwerin', 'date_from' => '2027-02-10', 'date_to' => '2027-02-12', 'abroad' => false,
            'bus_numbers' => [], 'new_buses' => 1, 'vehicle_type' => 'reisebus', 'pricing' => 'fest', 'price' => 1000,
        ]);
    }

    private function excursion(array $over = []): TestResponse
    {
        return $this->ride($over + ['way' => 'vor_ort', 'pickup_place' => 'Schwerin', 'destination' => 'Wismar', 'date_from' => '2027-02-11', 'date_to' => '2027-02-11',
            'bus_numbers' => [1], 'new_buses' => 0, 'vehicle_type' => null, 'pricing' => null, 'price' => null]);
    }

    /** Strecke planen, wie die Streckenplanung sie speichert */
    private function plan(string $section, float $loaded, float $empty, bool $round = true, int $days = 1): void
    {
        $s = JourneySection::findOrFail($section);
        $this->putJson("/api/journeys/{$this->journey}/sections/$section", ['one_way' => ! $round, 'tour' => [
            'loaded_km' => $loaded, 'empty_km' => $empty, 'drive_s' => 18000, 'elapsed_s' => 36000, 'days' => $days, 'round_trip' => $round,
            'stops' => [['label' => $s->pickup_place], ['label' => $s->destination]],
        ]])->assertOk();
    }

    /** Ohne Angebot bestätigen und festschreiben; liefert den Auftrag */
    private function confirm(): string
    {
        $this->postJson("/api/journeys/{$this->journey}/quote", ['type' => 'auftragsbestaetigung'])->assertSuccessful();
        $id = Document::where('journey_id', $this->journey)->latest('created_at')->firstOrFail()->id;
        $this->postJson("/api/documents/$id/finalize")->assertOk();

        return $id;
    }

    private function order(string $title, int $bus = 1): TripOrder
    {
        return TripOrder::where('title', "Klassenfahrt: $title")->where('bus_no', $bus)->whereNull('cancelled_at')->sole();
    }

    private function dispatchOrder(TripOrder $order): void
    {
        $leg = $order->legs()->sole();
        $this->putJson("/api/trip-orders/{$order->id}", ['vehicle_id' => Vehicle::factory()->create()->id, 'driver_id' => Driver::factory()->create()->id,
            'legs' => [['id' => $leg->id, 'starts_at' => $leg->date_from->toDateString().'T07:00:00+01:00', 'ends_at' => $leg->date_to->toDateString().'T20:00:00+01:00']]])->assertOk();
        $this->postJson("/api/trip-orders/{$order->id}/issue")->assertOk();
    }

    /** Erste Zeile 1000, letzte $end; mit Gästen ab 1000 + $empty bis $end - $empty */
    private function report(TripOrder $order, int $end, int $empty = 0, array $over = []): TestResponse
    {
        $legs = array_map(function (array $leg) use ($end, $empty) {
            $n = count($leg['times']);
            foreach ($leg['times'] as $i => $row) {
                $leg['times'][$i]['km'] = match (true) {
                    $i === 0 => 1000, $i === $n - 1 => $end, $row['event'] === 'Abfahrt erster Halt' => 1000 + $empty, $row['event'] === 'Ankunft Rückreise' => $end - $empty, default => null,
                };
            }

            return ['id' => $leg['id'], 'times' => $leg['times']];
        }, $this->getJson("/api/trip-orders/{$order->id}/report")->assertOk()->json('report.legs'));
        $this->putJson("/api/trip-orders/{$order->id}/report", $over + ['legs' => $legs, 'borders' => [], 'extras' => [], 'costs' => []])->assertOk();

        return $this->postJson("/api/trip-orders/{$order->id}/report/complete");
    }

    /** Rechnung erstellen, festschreiben, bezahlen */
    private function settle(string $confirmation, string $net): string
    {
        $id = $this->postJson("/api/documents/$confirmation/convert", ['type' => 'rechnung'])->assertCreated()->json('id');
        $invoice = $this->postJson("/api/documents/$id/finalize")->assertOk()->assertJsonPath('net_total', $net)->json();
        $this->assertSame(1, Document::where('type', 'rechnung')->count());
        $this->postJson("/api/documents/$id/payments", ['kind' => 'eingang', 'paid_on' => '2027-02-20', 'amount' => $invoice['payable_total'] ?? $invoice['gross_total'], 'method' => 'ueberweisung'])->assertSuccessful();
        $this->getJson("/api/documents/$id")->assertJsonPath('payment.state', 'bezahlt');
        $this->assertSame(['abgerechnet'], TripOrder::whereNull('cancelled_at')->pluck('billing_status')->unique()->values()->all());

        return $id;
    }

    private function after(): void
    {
        $this->travelTo(Carbon::parse('2027-02-20 10:00', 'Europe/Berlin'));
    }

    /** Beide Fahrer zählen, auch auf dem Ausflug, bis zur bezahlten Rechnung */
    public function test_zweiter_fahrer_steht_im_preis(): void
    {
        PricingSetting::current()->update(['hourly_rate' => 25, 'day_rate' => 95, 'overnight_rate' => 60]);
        $main = $this->ride(['pricing' => 'strecke', 'price' => null])->assertCreated()->json('ride.id');
        $this->plan($main, 1600, 40, days: 3);
        $trip = $this->excursion()->assertCreated()->json('ride.id');
        $this->plan($trip, 60, 0);
        $this->postJson("/api/journeys/{$this->journey}/quote")->assertSuccessful();
        // Bis zur Zusage änderbar: Die Fahrt gilt danach als geändert
        $this->putJson("/api/journeys/{$this->journey}/sections/$main", ['drivers' => 3])->assertUnprocessable();
        $this->putJson("/api/journeys/{$this->journey}/sections/$main", ['drivers' => 2])->assertOk()->assertJsonPath('quote.sections.0.state', 'geaendert')->assertJsonPath('sections.0.drivers', 2);
        $this->getJson("/api/journeys/{$this->journey}/sections/$trip")->assertJsonPath('by_route.included', true);
        $this->postJson("/api/journeys/{$this->journey}/quote", ['confirm' => true])->assertSuccessful();
        $lines = Document::sole()->lines->pluck('quantity', 'title')->map(fn ($q) => (float) $q);
        // 5 + 5 Std. Lenkzeit und 2 Nächte je Fahrer, 3 Tage je Bus
        $this->assertSame([1680.0, 20.0, 3.0, 4.0], [$lines['Fahrstrecke'], $lines['Fahrerzeit'], $lines['Tagespauschale'], $lines['Übernachtung Fahrer']]);
        $offer = Document::sole()->id;
        $this->postJson("/api/documents/$offer/finalize")->assertOk();
        $confirmation = $this->postJson("/api/documents/$offer/convert", ['type' => 'auftragsbestaetigung'])->assertCreated()->json('id');
        $this->postJson("/api/documents/$confirmation/finalize")->assertOk();

        $order = $this->order('Fahrt nach Schwerin');
        $this->dispatchOrder($order);
        $codes = fn () => collect($this->getJson("/api/trip-orders/{$order->id}")->json('warnings'))->where('code', 'drivers')->pluck('text')->implode('');
        $this->assertStringContainsString('Fahrer 2 ist noch nicht eingeteilt', $codes());
        $order->update(['driver2_id' => Driver::factory()->create()->id]);
        $this->assertSame('', $codes());
        JourneySection::whereKey($main)->update(['drivers' => 1]);
        $this->assertStringContainsString('nur ein Fahrer berechnet', $codes());
        JourneySection::whereKey($main)->update(['drivers' => 2]);

        $this->after();
        // 1720 km gefahren, davon 40 leer zu 50 %: 1700 × 2 + 20 × 25 + 3 × 95 + 4 × 60
        $this->report($order, 2720, 20)->assertOk();
        $invoice = Document::findOrFail($this->settle($confirmation, '4425.00'));
        $texts = $invoice->lines->pluck('description', 'title');
        // Nur die gefahrenen Kilometer, die geplanten stünden daneben im Widerspruch
        $this->assertStringStartsWith('Nach gefahrenen Kilometern: 1.700 km statt 1.680 km (1.680 km mit Fahrgästen, 40 km Leerfahrt zu 50 %) · Hin und zurück', $texts['Fahrstrecke']);
        $this->assertStringNotContainsString('1.660 km', $texts['Fahrstrecke']);
        $this->assertStringStartsWith('10,00 Std. Lenkzeit laut Planung × 2 Fahrer · ', $texts['Fahrerzeit']);
        $this->assertStringStartsWith('3 Tage je Bus, einschließlich Wartezeit · ', $texts['Tagespauschale']);
        $this->assertStringStartsWith('2 Nächte × 2 Fahrer · ', $texts['Übernachtung Fahrer']);
    }

    public function test_ausflug_mit_demselben_bus_nach_strecke(): void
    {
        $main = $this->ride(['pricing' => 'strecke', 'price' => null])->assertCreated()->assertJsonPath('ride.by_route', true)->json('ride.id');
        $this->plan($main, 1600, 40, days: 3);
        $trip = $this->excursion()->assertCreated()->assertJsonPath('sections.1.ride.included', true)->json('ride.id');
        // Der Ausflug muss geplant sein, sonst fehlen seine Kilometer im Preis
        $this->postJson("/api/journeys/{$this->journey}/quote", ['type' => 'auftragsbestaetigung'])->assertUnprocessable();
        $this->plan($trip, 60, 0);

        $confirmation = $this->confirm();
        // 1600 + 60 km mit Gästen, 40 km leer zur Hälfte, eine Position
        $this->getJson("/api/documents/$confirmation")->assertJsonPath('net_total', '3360.00')->assertJsonPath('price_mode', 'km')->assertJsonPath('mixed_prices', false);
        $this->assertSame(2, TripOrder::count());
        [$home, $out] = [$this->order('Fahrt nach Schwerin'), $this->order('Ausflug nach Wismar')];
        $this->assertSame([false, true], [$home->instruction_only, $out->instruction_only]);
        $this->getJson("/api/trip-orders/{$out->id}")->assertJsonPath('legs.0.labels.start', 'Abfahrt vor Ort')->assertJsonPath('legs.0.labels.end', 'Rückkehr vor Ort')->assertJsonPath('main_order.id', $home->id);
        $this->getJson("/api/trip-orders/{$home->id}")->assertJsonPath('legs.0.labels.start', 'Abfahrt Betriebshof')->assertJsonPath('legs.0.has_return', true)->assertJsonPath('legs.0.has_return_arrival', true);
        $this->assertStringNotContainsString('Erfassungsblatt O', app(TripOrderPdf::class)->html($out));
        $this->dispatchOrder($home);
        $this->dispatchOrder($out);
        $sheet = app(TripOrderPdf::class)->html($out->fresh());
        $this->assertStringContainsString('Abfahrt vor Ort', $sheet);
        $this->assertStringContainsString('Rückkehr vor Ort', $sheet);
        $this->assertSame(['2027-02-10', '2027-02-11'], array_column(Document::findOrFail($confirmation)->tour_snapshot['sections'], 'date_from'));

        $this->after();
        $this->getJson("/api/trip-orders/{$out->id}")->assertJsonPath('next_step', null)->assertJsonPath('report_open', false);
        $this->putJson("/api/trip-orders/{$out->id}/report", ['legs' => [], 'borders' => [], 'extras' => [], 'costs' => []])->assertUnprocessable();
        // Gefahren: 1800 km, davon 40 leer
        $this->report($home, 2800, 20)->assertOk()->assertJsonPath('order.next_step.label', 'Rechnung erstellen');
        $this->assertSame('erledigt', $out->fresh()->status->value);
        $this->settle($confirmation, '3560.00');
    }

    public function test_anderer_bus_fuer_den_ausflug_ist_eine_fahrt_ab_betriebshof(): void
    {
        $main = $this->ride(['pricing' => 'strecke', 'price' => null])->json('ride.id');
        $this->plan($main, 1600, 40, days: 3);
        $trip = $this->excursion(['bus_numbers' => [], 'new_buses' => 1, 'vehicle_type' => 'reisebus', 'pricing' => 'strecke'])->assertCreated()
            ->assertJsonPath('sections.1.ride.included', false)->assertJsonPath('sections.1.bus_no', 2)->assertJsonPath('sections.1.ride.way', 'hin_rueck')->json('ride.id');
        $this->plan($trip, 60, 30);
        $confirmation = $this->confirm();
        $this->getJson("/api/documents/$confirmation")->assertJsonPath('net_total', '3390.00');
        [$home, $out] = [$this->order('Fahrt nach Schwerin'), $this->order('Fahrt nach Wismar', 2)];
        $this->assertFalse($out->instruction_only);
        $this->getJson("/api/trip-orders/{$out->id}")->assertJsonPath('legs.0.labels.start', 'Abfahrt Betriebshof')->assertJsonPath('legs.0.labels.end', 'Rückkehr Betriebshof');
        $this->dispatchOrder($home);
        $this->dispatchOrder($out);
        $this->after();
        $this->report($home, 2700, 20, ['costs' => [['category' => 'parken', 'amount' => 11.9, 'receipt_no' => 'P1', 'travel_service' => false, 'charge_customer' => true]]])
            ->assertOk()->assertJsonPath('order.next_step.label', 'Bus 2 rückerfassen');
        $this->report($out, 1110, 15)->assertOk();
        // Bus 1: 1660 km und 40 km leer zur Hälfte und 10 € Parken, Bus 2: 80 km und 30 km leer zur Hälfte
        $invoice = $this->settle($confirmation, '3560.00');
        // Parken steht bei Bus 1, nicht hinter Bus 2
        $this->assertSame(['Fahrstrecke', 'Parken', 'Fahrstrecke'], Document::findOrFail($invoice)->lines()->orderBy('position')->pluck('title')->all());
    }

    public function test_derselbe_bus_an_einem_anderen_tag_kommt_wieder_vom_betriebshof(): void
    {
        $main = $this->ride()->json('ride.id');
        $this->excursion(['date_from' => '2027-02-14', 'date_to' => '2027-02-14', 'pricing' => 'fest', 'price' => 300])->assertCreated()
            ->assertJsonPath('sections.1.ride.way', 'hin_rueck')->assertJsonPath('sections.1.ride.included', false)->assertJsonPath('sections.1.title', 'Fahrt nach Wismar');
        // Mit Straße im Ziel heißt die Fahrt nach dem Ort
        $this->ride(['destination' => 'Lindauer Straße 3, 88046 Friedrichshafen', 'date_from' => '2027-02-20', 'date_to' => '2027-02-20'])->assertJsonPath('sections.2.title', 'Fahrt nach Friedrichshafen')->assertJsonPath('sections.2.destination', 'Lindauer Straße 3, 88046 Friedrichshafen');
        // Wird die Hin- und Rückfahrt entfernt, steht der Bus nicht mehr dort
        $this->excursion()->assertCreated()->assertJsonPath('sections.1.ride.way', 'vor_ort');
        $this->deleteJson("/api/journeys/{$this->journey}/sections/$main")->assertOk();
        $this->postJson("/api/journeys/{$this->journey}/quote", ['type' => 'auftragsbestaetigung'])->assertUnprocessable();
    }

    public function test_hin_und_rueckfahrt_getrennt_mit_ausflug(): void
    {
        $there = $this->ride(['way' => 'hin', 'date_to' => '2027-02-10', 'pricing' => 'strecke', 'price' => null])->json('ride.id');
        $this->plan($there, 800, 20, false);
        $back = $this->ride(['way' => 'rueck', 'pickup_place' => 'Schwerin', 'destination' => 'Ulm', 'date_from' => '2027-02-12', 'bus_numbers' => [1], 'new_buses' => 0, 'vehicle_type' => null, 'pricing' => 'strecke', 'price' => null])->assertCreated()->json('ride.id');
        $this->plan($back, 800, 20, false);
        $this->excursion()->assertUnprocessable()->assertJsonValidationErrors('billing');
        $trip = $this->excursion(['pricing' => 'strecke'])->assertCreated()->assertJsonPath('sections.1.ride.included', false)->json('ride.id');
        $this->plan($trip, 60, 0);

        $confirmation = $this->confirm();
        $orders = [$this->order('Fahrt nach Schwerin'), $this->order('Ausflug nach Wismar'), $this->order('Rückfahrt nach Ulm')];
        $labels = array_map(fn (TripOrder $o) => array_values(array_slice($o->legs()->sole()->labels(), 0, 2)), $orders);
        $this->assertSame([['Abfahrt Betriebshof', 'Ankunft am Ziel'], ['Abfahrt vor Ort', 'Rückkehr vor Ort'], ['Abfahrt am Ziel', 'Rückkehr Betriebshof']], $labels);
        array_map($this->dispatchOrder(...), $orders);
        $this->after();
        $this->report($orders[0], 1820)->assertOk()->assertJsonPath('order.next_step.trip.id', $orders[1]->id)->assertJsonPath('order.next_step.label', 'Nächste Fahrt rückerfassen');
        $this->report($orders[1], 1100)->assertOk();
        $this->report($orders[2], 1830)->assertOk()->assertJsonPath('order.next_step.label', 'Rechnung erstellen');
        $net = (float) $this->getJson("/api/documents/$confirmation")->json('net_total');
        $this->assertSame(3360.0, $net);
        $id = $this->postJson("/api/documents/$confirmation/convert", ['type' => 'rechnung'])->json('id');
        $this->assertSame(3, Document::find($id)->lines()->where('source_ref', 'like', 'km:%')->count());
        $total = $this->getJson("/api/documents/$id")->json('net_total');
        $this->deleteJson("/api/documents/$id")->assertSuccessful();
        // Die Bezeichnung nennt die Art schon, sie steht nicht doppelt auf dem Beleg
        $html = app(DocumentPdf::class)->html(Document::findOrFail($confirmation));
        $this->assertStringContainsString('Bus 1, Rückfahrt nach Ulm', $html);
        $this->assertStringNotContainsString('Rückfahrt: Rückfahrt', $html);
        $this->assertStringNotContainsString('Ausflug vor Ort: Ausflug', $html);
        $this->settle($confirmation, $total);
    }

    public function test_festpreis_und_strecke_gemischt_mit_ausland(): void
    {
        $this->ride(['new_buses' => 2])->assertCreated()->assertJsonPath('buses.1.stays.0.pricing', 'fest');
        // Ausflug mit beiden Bussen: im Festpreis enthalten
        $this->excursion(['bus_numbers' => [1, 2]])->assertCreated()->assertJsonPath('sections.1.ride.included', true);
        $route = $this->ride(['destination' => 'Salzburg', 'date_from' => '2027-02-15', 'date_to' => '2027-02-15', 'abroad' => true, 'vehicle_type' => 'midibus', 'pricing' => 'strecke', 'price' => null])->assertCreated()->json('ride.id');
        $this->plan($route, 300, 40);
        $confirmation = $this->confirm();
        $this->getJson("/api/documents/$confirmation")->assertJsonPath('net_total', '1640.00')->assertJsonPath('service_date_from', '2027-02-10')->assertJsonPath('service_date_to', '2027-02-15')->assertJsonPath('mixed_prices', true);
        $this->assertStringContainsString('Pauschale Positionen sind Festpreise', app(DocumentPdf::class)->html(Document::findOrFail($confirmation)));
        $this->assertSame(5, TripOrder::count());
        TripOrder::all()->each(fn (TripOrder $o) => $this->dispatchOrder($o));
        $this->after();

        // Nach Strecke ist die Rückerfassung Pflicht, bei Festpreis im Inland freiwillig
        $id = $this->postJson("/api/documents/$confirmation/convert", ['type' => 'rechnung'])->json('id');
        $this->postJson("/api/documents/$id/finalize", ['without_trip_values' => true])->assertUnprocessable();
        $this->deleteJson("/api/documents/$id");
        $this->report($this->order('Fahrt nach Schwerin', 1), 2700, 20)->assertOk();
        $this->report($this->order('Fahrt nach Schwerin', 2), 2700, 20)->assertOk();
        $this->report($this->order('Fahrt nach Salzburg', 3), 1400, 20, ['borders' => [['country' => 'Österreich', 'km_in' => 1100, 'km_out' => 1190, 'source' => 'fahrer']]])->assertOk();
        $id = $this->settle($confirmation, '1760.00');
        // Nur die Fahrt nach Salzburg ist aufgeteilt: ein Viertel von 760 € ohne Steuer
        $this->getJson("/api/documents/$id")->assertJsonPath('gross_total', '2058.30');
    }

    public function test_bis_zur_zusage_frei_aenderbar_danach_nicht_mehr(): void
    {
        $first = $this->ride()->json('ride.id');
        $second = $this->ride(['destination' => 'Kiel', 'date_from' => '2027-02-20', 'date_to' => '2027-02-20', 'price' => 500])->json('ride.id');
        $this->postJson("/api/journeys/{$this->journey}/quote")->assertSuccessful();
        $quote = Document::sole()->id;
        $body = ['way' => 'hin_rueck', 'pickup_place' => 'Ulm', 'destination' => 'Hamburg', 'date_from' => '2027-02-10', 'date_to' => '2027-02-13', 'abroad' => false, 'bus_numbers' => [1], 'new_buses' => 0, 'price' => 1200];
        $this->putJson("/api/journeys/{$this->journey}/rides/$first", $body)->assertOk()->assertJsonPath('sections.0.title', 'Fahrt nach Hamburg')->assertJsonPath('date_from', '2027-02-10');
        // Das Angebot nennt noch den alten Preis
        $this->postJson("/api/documents/$quote/finalize")->assertUnprocessable();
        $this->deleteJson("/api/journeys/{$this->journey}/sections/$second")->assertOk();
        $this->postJson("/api/journeys/{$this->journey}/quote")->assertSuccessful();
        $this->postJson("/api/documents/$quote/finalize")->assertOk()->assertJsonPath('net_total', '1200.00')->assertJsonPath('service_date_to', '2027-02-13');
        $this->confirmQuote($quote);

        $this->ride()->assertUnprocessable();
        $this->putJson("/api/journeys/{$this->journey}/rides/$first", $body)->assertUnprocessable();
        $this->deleteJson("/api/journeys/{$this->journey}/sections/$first")->assertUnprocessable();
        $order = Document::where('type', 'auftragsbestaetigung')->sole();
        $new = $this->postJson("/api/documents/{$order->id}/restart", ['reason' => 'Ein Ausflug mehr'])->assertCreated()->json('id');
        $this->excursion()->assertCreated();
        $this->postJson("/api/journeys/{$this->journey}/quote")->assertSuccessful();
        $this->postJson("/api/documents/$new/finalize")->assertOk()->assertJsonPath('net_total', '1200.00');
        $this->assertSame(2, TripOrder::whereNull('cancelled_at')->count());
    }

    private function confirmQuote(string $quote): void
    {
        $id = $this->postJson("/api/documents/$quote/convert", ['type' => 'auftragsbestaetigung'])->assertCreated()->json('id');
        $this->postJson("/api/documents/$id/finalize")->assertOk();
    }

    public function test_einzelne_fahrt_bekommt_keine_zweite(): void
    {
        $single = $this->postJson('/api/new-trip', ['pricing' => 'strecke', 'customer_id' => $this->customer->id, 'pickup_place' => 'Ulm', 'destination' => 'München', 'date_from' => '2027-02-10', 'date_to' => '2027-02-10',
            'one_way' => false, 'abroad' => false, 'vehicle_type' => 'reisebus', 'buses' => 1])->assertCreated()->json('journey_id');
        $this->getJson("/api/journeys/$single")->assertJsonPath('collection', false);
        $this->journey = $single;
        $this->ride()->assertUnprocessable();
    }

    public function test_unklare_ausfluege_werden_mit_grund_abgelehnt(): void
    {
        $this->ride()->assertCreated();
        // Außerhalb der Reisetage ist es eine eigene Fahrt, der Preis fehlt. Dann: ein Bus am Ziel und einer vom Betriebshof
        $this->excursion(['date_from' => '2027-02-14', 'date_to' => '2027-02-14'])->assertUnprocessable()->assertJsonValidationErrors('billing');
        $this->excursion(['new_buses' => 1, 'vehicle_type' => 'reisebus', 'pricing' => 'fest', 'price' => 300])->assertUnprocessable()->assertJsonValidationErrors('bus_numbers');
        $this->ride(['price' => null])->assertUnprocessable()->assertJsonValidationErrors('price');
        $this->ride(['new_buses' => 0])->assertUnprocessable()->assertJsonValidationErrors('bus_numbers');
    }

    public function test_preis_im_entwurf_geaendert_gilt_auch_auf_der_reise(): void
    {
        $section = $this->ride()->json('ride.id');
        $this->postJson("/api/journeys/{$this->journey}/quote")->assertSuccessful();
        $quote = Document::sole();
        $lines = $quote->lines()->get()->map->only(['title', 'description', 'quantity', 'unit', 'unit_price', 'tax_rate', 'journey_section_id', 'vehicle_type'])->all();
        $lines[0]['unit_price'] = '900.00';
        $this->putJson("/api/documents/{$quote->id}", ['customer_id' => $this->customer->id, 'service_date_from' => '2027-03-01', 'service_date_to' => '2027-03-01', 'price_mode' => 'fest', 'lines' => $lines])
            ->assertOk()->assertJsonPath('service_date_from', '2027-02-10');
        $this->assertSame(900.0, JourneySection::findOrFail($section)->price);
        $this->postJson("/api/documents/{$quote->id}/finalize")->assertOk()->assertJsonPath('net_total', '900.00');
    }
}
