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
use App\Services\TripOrderPdf;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Einzelne Fahrt mit Festpreis, ganz durch bis zur bezahlten Rechnung (docs/fachlich/ablauf-fahrten.md). */
class FixedPriceTripTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(SettingsSeeder::class);
        PricingSetting::current()->update(['tax_rate' => 19, 'tax_rate_school' => 7]);
        CompanySetting::current()->update(['name' => 'Busbetrieb', 'street' => 'Weg 1', 'postal_code' => '89073', 'city' => 'Ulm', 'tax_number' => '12/345/67890']);
        $this->customer = Customer::factory()->create(['company_name' => 'Realschule Mitte', 'street' => 'Schulweg 1', 'postal_code' => '89073', 'city' => 'Ulm', 'einvoice' => false]);
        $this->travelTo(Carbon::parse('2027-02-01 10:00', 'Europe/Berlin'));
        $this->actingAs(User::factory()->create(['role' => Role::Admin]), 'sanctum');
    }

    /** @return array<string, mixed> */
    private function start(array $over = []): array
    {
        return $this->postJson('/api/new-trip', $over + [
            'customer_id' => $this->customer->id, 'pickup_place' => 'Schulhof', 'destination' => 'Ulm', 'date_from' => '2027-02-10', 'date_to' => '2027-02-10',
            'one_way' => false, 'abroad' => false, 'vehicle_type' => 'reisebus', 'buses' => 1, 'price' => '1000', 'trip_kind' => 'gelegenheit', 'confirmed' => true,
        ])->assertCreated()->json();
    }

    /** Zeiten, Bus und Fahrer eintragen und ausgeben */
    private function dispatchOrder(string $id): void
    {
        $order = TripOrder::with('legs')->findOrFail($id);
        $leg = $order->legs[0];
        $at = fn (Carbon $day, string $time) => Carbon::parse($day->toDateString()." $time", 'Europe/Berlin')->toIso8601String();
        $this->putJson("/api/trip-orders/$id", [
            'vehicle_id' => Vehicle::factory()->create()->id, 'driver_id' => Driver::factory()->create()->id,
            'legs' => [['id' => $leg->id, 'starts_at' => $at($leg->date_from, '07:00'), 'ends_at' => $at($leg->date_to, '19:00')]],
        ])->assertOk();
        $this->postJson("/api/trip-orders/$id/issue")->assertOk();
    }

    private function report(string $id, array $borders = [], array $km = []): \Illuminate\Testing\TestResponse
    {
        $legs = array_map(function (array $leg) use ($km) {
            $leg['times'][0]['km'] = 1000;
            $leg['times'][count($leg['times']) - 1]['km'] = 1500;
            foreach ($leg['times'] as $i => $row) {
                $leg['times'][$i]['km'] ??= $km[$row['event']] ?? null;
            }

            return ['id' => $leg['id'], 'times' => $leg['times']];
        }, $this->getJson("/api/trip-orders/$id/report")->assertOk()->json('report.legs'));
        $this->putJson("/api/trip-orders/$id/report", ['legs' => $legs, 'borders' => $borders, 'extras' => [], 'costs' => []])->assertOk();

        return $this->postJson("/api/trip-orders/$id/report/complete");
    }

    private function invoice(string $order): string
    {
        return $this->postJson("/api/documents/$order/convert", ['type' => 'rechnung'])->assertCreated()->json('id');
    }

    private function pay(string $invoice): void
    {
        $open = Document::findOrFail($invoice)->payable_total;
        $this->postJson("/api/documents/$invoice/payments", ['paid_on' => now()->toDateString(), 'amount' => $open, 'method' => 'ueberweisung', 'kind' => 'eingang'])->assertSuccessful();
        $this->assertSame('bezahlt', $this->getJson("/api/documents/$invoice")->json('payment.state'));
    }

    public function test_mehrere_busse_mehrere_tage_vom_angebot_bis_zur_bezahlten_rechnung(): void
    {
        $quote = $this->start(['confirmed' => false, 'buses' => 2, 'date_to' => '2027-02-12'])['document_id'];
        $this->postJson("/api/documents/$quote/finalize")->assertOk();
        $order = $this->postJson("/api/documents/$quote/convert", ['type' => 'auftragsbestaetigung'])->assertCreated()->json('id');
        $this->postJson("/api/documents/$order/finalize")->assertOk();

        $trips = TripOrder::orderBy('bus_no')->get();
        $this->assertSame([['reisebus', 1], ['reisebus', 2]], $trips->map(fn ($t) => [$t->vehicle_type->value, $t->bus_no])->all());
        foreach ($trips as $trip) {
            $this->assertSame(['2027-02-10', '2027-02-12'], [$trip->date_from->toDateString(), $trip->date_to->toDateString()]);
            $this->dispatchOrder($trip->id);
        }
        $this->travelTo(Carbon::parse('2027-02-13 10:00', 'Europe/Berlin'));
        foreach ($trips as $trip) {
            // Ohne geplante Zeiten: hin am ersten, zurück am letzten Tag
            $rows = array_column($this->getJson("/api/trip-orders/{$trip->id}/report")->json('report.legs.0.times'), 'date', 'event');
            $this->assertSame(['2027-02-10', '2027-02-12', '2027-02-12'], [$rows['Ankunft Ziel'], $rows['Abfahrt Rückreise'], $rows['Ankunft Rückreise']]);
            $this->report($trip->id)->assertOk();
        }
        $invoice = $this->invoice($order);
        $this->postJson("/api/documents/$invoice/finalize")->assertOk()->assertJsonPath('net_total', '1000.00');
        $this->assertSame(['abgerechnet'], TripOrder::pluck('billing_status')->unique()->all());
        $this->pay($invoice);
    }

    public function test_inland_geht_ausdruecklich_auch_ohne_rueckerfassung(): void
    {
        $order = $this->start()['document_id'];
        $this->travelTo(Carbon::parse('2027-02-11 10:00', 'Europe/Berlin'));
        $invoice = $this->invoice($order);
        $this->assertFalse($this->getJson("/api/documents/$invoice")->json('trip_check.required'));
        $this->postJson("/api/documents/$invoice/finalize")->assertUnprocessable();
        $this->postJson("/api/documents/$invoice/finalize", ['without_trip_values' => true])->assertOk();
        $this->pay($invoice);
    }

    public function test_ausland_nur_mit_rueckerfassung_grenze_und_auslandsanteil(): void
    {
        $trip = $this->start(['abroad' => true, 'destination' => 'Salzburg']);
        $id = $trip['trip_order_ids'][0];
        $this->dispatchOrder($id);
        $this->travelTo(Carbon::parse('2027-02-11 10:00', 'Europe/Berlin'));
        $invoice = $this->invoice($trip['document_id']);
        $this->assertTrue($this->getJson("/api/documents/$invoice")->json('trip_check.required'));
        $this->postJson("/api/documents/$invoice/finalize", ['without_trip_values' => true])->assertUnprocessable();

        // Ohne Grenzübertritt lässt sich die Fahrt nicht abschließen, die leere Zeile steht schon da
        $this->assertCount(1, $this->getJson("/api/trip-orders/$id/report")->json('report.borders'));
        $this->report($id)->assertUnprocessable()->assertJsonValidationErrors('borders.0.country');
        $border = [['country' => 'Österreich', 'km_in' => 1200, 'km_out' => 1300, 'source' => 'fahrer']];
        // Nur die Kilometer mit Fahrgästen zählen: Ohne die Stände beim Ein- und Ausstieg geht es nicht, die Ankunft am Ziel darf fehlen
        $this->report($id, $border)->assertUnprocessable()->assertJsonValidationErrors(['legs.0.times.1.km', 'legs.0.times.4.km']);
        $this->report($id, $border, ['Abfahrt erster Halt' => 1050, 'Ankunft Rückreise' => 1450])->assertOk();
        $abroad = $this->getJson("/api/documents/$invoice")->json('trip_check.suggestions.0');
        $this->assertEquals([100, 400], [$abroad['quantity'], $abroad['total']]);

        $this->postJson("/api/documents/$invoice/finalize", ['without_trip_values' => true])->assertUnprocessable();
        $this->postJson("/api/documents/$invoice/trip-lines", ['ref' => 'abroad', 'km' => 100])->assertOk();
        $this->postJson("/api/documents/$invoice/finalize")->assertOk()->assertJsonPath('net_total', '1000.00');
        $this->pay($invoice);
    }

    public function test_im_fahrtauftrag_sind_ort_ziel_und_reisetag_fest_die_uhrzeiten_frei(): void
    {
        $id = $this->start()['trip_order_ids'][0];
        $leg = TripOrder::findOrFail($id)->legs()->first()->id;
        $save = fn (array $l) => $this->putJson("/api/trip-orders/$id", ['legs' => [['id' => $leg] + $l]]);

        $save(['destination' => 'Berlin'])->assertUnprocessable()->assertJsonValidationErrors('legs.0.destination');
        $save(['pickup_place' => 'Bahnhof'])->assertUnprocessable()->assertJsonValidationErrors('legs.0.pickup_place');
        $save(['date_from' => '2027-02-14', 'date_to' => '2027-02-14'])->assertUnprocessable()->assertJsonValidationErrors(['legs.0.date_from', 'legs.0.date_to']);
        // Am Abend vorher los und erst nach Mitternacht zurück
        $save(['pickup_place' => 'Schulhof', 'destination' => 'Ulm', 'starts_at' => '2027-02-09T23:00:00+01:00', 'departure_at' => '2027-02-10T00:30:00+01:00', 'ends_at' => '2027-02-11T01:00:00+01:00'])->assertOk();
        $save(['departure_at' => '2027-02-09T23:30:00+01:00'])->assertUnprocessable()->assertJsonValidationErrors('legs.0.departure_at');
    }

    public function test_nur_hin_kennt_keine_rueckfahrt_der_gaeste(): void
    {
        $id = $this->start(['one_way' => true])['trip_order_ids'][0];
        $this->assertFalse($this->getJson("/api/trip-orders/$id")->json('legs.0.has_return'));
        $this->assertStringNotContainsString('Rückfahrt der Gäste', app(TripOrderPdf::class)->html(TripOrder::findOrFail($id)));

        $both = $this->start(['date_from' => '2027-03-10', 'date_to' => '2027-03-10'])['trip_order_ids'][0];
        $this->assertStringContainsString('nach Schulhof', app(TripOrderPdf::class)->html(TripOrder::findOrFail($both)));
    }

    public function test_keine_strecke_und_keine_abrechnung_nach_kilometern(): void
    {
        $quote = $this->start(['confirmed' => false])['document_id'];
        $section = JourneySection::sole();
        $this->postJson("/api/journeys/{$section->journey_id}/sections", [
            'kind' => 'vor_ort', 'own' => ['title' => 'Ausflug', 'loaded_km' => 50, 'drive_minutes' => 60, 'days' => 1], 'vehicles' => [['type' => 'reisebus', 'count' => 1]],
        ])->assertUnprocessable();
        $this->assertSame(1, JourneySection::count());
        $this->assertSame([], $this->getJson("/api/journeys/{$section->journey_id}")->json('route_check'));

        $lines = Document::findOrFail($quote)->lines()->get()->map->only(['title', 'description', 'quantity', 'unit', 'unit_price', 'tax_rate'])->all();
        $this->putJson("/api/documents/$quote", ['customer_id' => $this->customer->id, 'service_date_from' => '2027-02-10', 'service_date_to' => '2027-02-10', 'price_mode' => 'km', 'lines' => $lines])
            ->assertOk()->assertJsonPath('price_mode', 'fest')->assertJsonPath('fixed_price', true);
    }

    public function test_vor_der_zusage_ist_im_angebot_alles_aenderbar(): void
    {
        $quote = $this->start(['confirmed' => false])['document_id'];
        $d = Document::findOrFail($quote);
        $lines = $d->lines()->get()->map->only(['title', 'description', 'quantity', 'unit', 'unit_price', 'tax_rate'])->all();
        $body = ['customer_id' => $this->customer->id, 'subject' => $d->subject, 'service_date_from' => '2027-02-10', 'service_date_to' => '2027-02-10', 'lines' => $lines,
            'pickup_place' => 'Bahnhof', 'destination' => 'Wien', 'one_way' => true, 'abroad' => true, 'vehicle_type' => 'midibus', 'buses' => 3];
        $answer = $this->putJson("/api/documents/$quote", $body)->assertOk()->json();
        $this->assertSame(['Bahnhof', 'Wien', true, true, 'midibus', 3], array_map(fn ($k) => $answer['by_hand'][$k], ['pickup_place', 'destination', 'one_way', 'abroad', 'vehicle_type', 'buses']));
        $this->assertSame(['Fahrt nach Wien', 'Fahrt nach Wien', '3 Busse'], [$answer['subject'], $answer['lines'][0]['title'], $answer['lines'][0]['description']]);

        $this->putJson("/api/documents/$quote", ['pickup_place' => ''] + $body)->assertOk();
        $this->postJson("/api/documents/$quote/finalize")->assertUnprocessable()->assertJsonValidationErrors('pickup_place');
    }
}
