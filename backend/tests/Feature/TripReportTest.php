<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\TripOrderStatus;
use App\Models\Driver;
use App\Models\TripOrder;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesTripOrders;
use Tests\TestCase;

/** Etappe 3: Rückerfassung eines Fahrtauftrags. */
class TripReportTest extends TestCase
{
    use MakesTripOrders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SettingsSeeder::class);
    }

    private function as(Role $role): static
    {
        return $this->actingAs(User::factory()->create(['role' => $role]), 'sanctum');
    }

    private function order(array $over = []): TripOrder
    {
        return $this->makeTripOrder($over + [
            'status' => TripOrderStatus::Disponiert, 'vehicle_id' => Vehicle::factory()->create()->id, 'driver_id' => Driver::factory()->create()->id,
            'date_from' => '2020-05-10', 'date_to' => '2020-05-12',
            'route' => ['trip' => ['loaded_km' => 500, 'empty_km' => 60, 'days' => 3,
                'stops' => [['label' => 'Ulm, Bayern'], ['label' => 'Wien']],
                'legs' => [['from' => 'Hof, Ort', 'to' => 'Ulm', 'empty' => true], ['from' => 'Ulm', 'to' => 'Wien', 'empty' => false], ['from' => 'Wien', 'to' => 'Hof', 'empty' => true]]]],
        ]);
    }

    /** Die vorbelegten Zeilen mit Uhrzeit und Kilometerstand in der ersten und letzten Zeile. */
    private function body(TripOrder $order, ?int $start = 1000, ?int $end = 1560, array $over = []): array
    {
        $times = $this->as(Role::Disponent)->getJson($this->url($order))->assertOk()->json('report.legs');
        $times[0]['times'][0]['km'] = $start;
        $times[0]['times'][count($times[0]['times']) - 1]['km'] = $end;
        $times[0]['times'][0]['time'] = '06:00';
        $times[0]['times'][count($times[0]['times']) - 1]['time'] = '20:00';

        return array_merge(['legs' => $times, 'borders' => [], 'extras' => [], 'costs' => []], $over);
    }

    private function url(TripOrder $order, string $suffix = ''): string
    {
        return "/api/trip-orders/{$order->id}/report$suffix";
    }

    public function test_rechte(): void
    {
        $order = $this->order();
        $this->getJson($this->url($order))->assertUnauthorized();
        $this->as(Role::Fahrer)->getJson($this->url($order))->assertForbidden();
        $this->as(Role::Fahrer)->postJson($this->url($order, '/complete'))->assertForbidden();
        $this->as(Role::Buchhaltung)->putJson($this->url($order), $this->body($order))->assertOk();
    }

    public function test_zeilen_sind_wie_auf_dem_blatt_vorbelegt(): void
    {
        $res = $this->as(Role::Disponent)->getJson($this->url($this->order()))->assertOk()
            ->assertJsonPath('report.saved', false)->assertJsonPath('report.legs.0.planned_km', 560)->assertJsonPath('report.editable', true)
            ->assertJsonPath('choices.default_tax_rate', 19);

        $times = $res->json('report.legs.0.times');
        $this->assertSame(['Abfahrt Betriebshof', 'Abfahrt erster Halt', 'Ankunft Ziel', 'Abfahrt Rückreise', 'Ende am Betriebshof'], array_column($times, 'event'));
        $this->assertSame([null, 'betriebshof', 'befoerderung', 'befoerderung', 'betriebshof'], array_column($times, 'leg'));
        $this->assertSame('2020-05-10', $times[0]['date']);
        $this->assertSame('Hof, Ort', $times[0]['place']);

        // ohne Leerfahrt: keine Zeile zum Betriebshof, die letzte Zeile ist das Ende der Fahrt
        $own = $this->order(['route' => ['own' => ['loaded_km' => 40, 'days' => 1]]]);
        $rows = $this->as(Role::Disponent)->getJson($this->url($own))->json('report.legs.0.times');
        $this->assertSame(['Abfahrt erster Halt', 'Ankunft Ziel', 'Abfahrt Rückreise', 'Ende der Fahrt'], array_column($rows, 'event'));
    }

    public function test_geplante_zeiten_stehen_neben_den_tatsaechlichen(): void
    {
        $order = $this->order(['starts_at' => '2020-05-09 21:00:00', 'staging_at' => '2020-05-09 22:30:00', 'ends_at' => '2020-05-12 16:30:00',
            'route' => ['own' => ['loaded_km' => 40, 'days' => 1]]]);

        $report = $this->as(Role::Disponent)->getJson($this->url($order))->assertOk()->json('report.legs.0');
        $this->assertSame(['Abfahrt Betriebshof', 'Bereitstellung beim Kunden', 'Abfahrt erster Halt', 'Ankunft Ziel', 'Abfahrt Rückreise', 'Ende am Betriebshof'], array_column($report['times'], 'event'));
        $this->assertSame(['2020-05-09', '2020-05-10', '2020-05-10'], array_slice(array_column($report['times'], 'date'), 0, 3));
        $this->assertSame('2020-05-12', $report['times'][5]['date']);
        $this->assertSame([null], array_values(array_unique(array_column($report['times'], 'time'))));   // die tatsächliche Zeit trägt das Büro ein
        $this->assertSame(['Abfahrt Betriebshof' => '09.05.2020 23:00', 'Bereitstellung beim Kunden' => '10.05.2020 00:30', 'Ende am Betriebshof' => '12.05.2020 18:30'], $report['planned_times']);
    }

    public function test_mit_rueckfahrt_der_gaeste_ist_erst_der_weg_zum_betriebshof_leer(): void
    {
        $order = $this->order(['starts_at' => '2020-05-10 04:00:00', 'pickup_place' => 'Schulhof', 'return_at' => '2020-05-10 16:00:00', 'return_arrival_at' => '2020-05-10 18:30:00', 'ends_at' => '2020-05-10 19:00:00',
            'route' => ['own' => ['loaded_km' => 40, 'days' => 1]]]);

        $report = $this->as(Role::Disponent)->getJson($this->url($order))->assertOk()->json('report.legs.0');
        $rows = array_slice($report['times'], -3);
        $this->assertSame(['Abfahrt Rückreise', 'Ankunft Rückreise', 'Ende am Betriebshof'], array_column($rows, 'event'));
        $this->assertSame(['befoerderung', 'befoerderung', 'betriebshof'], array_column($rows, 'leg'));
        $this->assertSame(['2020-05-10', 'Schulhof'], [$rows[1]['date'], $rows[1]['place']]);
        $this->assertSame('10.05.2020 20:30', $report['planned_times']['Ankunft Rückreise']);
    }

    public function test_speichern_und_erledigen_vergibt_die_nummer_und_sperrt(): void
    {
        $order = $this->order();
        $this->as(Role::Disponent)->postJson($this->url($order, '/complete'))->assertUnprocessable()->assertJsonValidationErrors(['report']);

        $this->as(Role::Disponent)->putJson($this->url($order), $this->body($order, 1000, null))->assertOk()
            ->assertJsonPath('order.status', 'disponiert')->assertJsonPath('report.missing.0', 'km-Stand am Ende (letzte Zeile)');
        $this->as(Role::Disponent)->postJson($this->url($order, '/complete'))->assertUnprocessable();

        $this->as(Role::Disponent)->putJson($this->url($order), $this->body($order, 1000, 1560, [
            'actual_passengers' => '42', 'report_notes' => 'Stau',
            'extras' => [['title' => 'Sonderfahrt', 'quantity' => '2 Std.', 'place' => 'Wien', 'amount' => 120, 'payment' => 'bar', 'tax_rate' => 19]],
            'costs' => [['category' => 'maut', 'amount' => 45.5, 'receipt_no' => 'M1', 'travel_service' => false, 'charge_customer' => true]],
        ]))->assertOk()->assertJsonPath('report.missing', [])->assertJsonPath('report.warnings', [])
            ->assertJsonPath('report.extras.0.amount', '120.00')->assertJsonPath('report.costs.0.category', 'maut')->assertJsonPath('report.actual_passengers', '42');
        $this->assertDatabaseHas('audit_logs', ['event' => 'report_saved', 'auditable_id' => $order->id]);

        $year = now()->format('Y');
        $this->as(Role::Buchhaltung)->postJson($this->url($order, '/complete'))->assertOk()
            ->assertJsonPath('order.status', 'erledigt')->assertJsonPath('order.number', "FA-$year-00001")->assertJsonPath('report.editable', false)
            // Keine Sackgasse: nach dem Abschließen kommt die Rechnung
            ->assertJsonPath('order.next_step.step', 'berechnen')->assertJsonPath('order.next_step.label', 'Rechnung erstellen');
        $this->as(Role::Disponent)->putJson($this->url($order), $this->body($order))->assertUnprocessable()->assertJsonValidationErrors(['report']);
        $this->as(Role::Disponent)->putJson("/api/trip-orders/{$order->id}", ['driver_note' => 'x'])->assertUnprocessable();
    }

    public function test_erledigt_zuruecknehmen(): void
    {
        $order = $this->order();
        $this->as(Role::Disponent)->putJson($this->url($order), $this->body($order))->assertOk();
        $this->as(Role::Disponent)->postJson($this->url($order, '/reopen'))->assertUnprocessable();
        $number = $this->as(Role::Disponent)->postJson($this->url($order, '/complete'))->assertOk()->json('order.number');

        $this->as(Role::Disponent)->postJson($this->url($order, '/reopen'))->assertOk()
            ->assertJsonPath('order.status', 'ausgegeben')->assertJsonPath('order.number', $number)->assertJsonPath('report.legs.0.times.0.km', 1000);
        $this->assertDatabaseHas('audit_logs', ['event' => 'report_reopened', 'auditable_id' => $order->id]);
        $this->as(Role::Disponent)->postJson($this->url($order, '/complete'))->assertOk()->assertJsonPath('order.number', $number);
    }

    public function test_unmoegliches_wird_abgelehnt(): void
    {
        $order = $this->order();
        $this->as(Role::Disponent)->putJson($this->url($order), $this->body($order, 2000, 1000))->assertUnprocessable()->assertJsonValidationErrors(['report']);
        $border = ['country' => 'Österreich', 'km_in' => 1200, 'km_out' => 1100, 'source' => 'fahrer'];
        $this->as(Role::Disponent)->putJson($this->url($order), $this->body($order, 1000, 1560, ['borders' => [$border]]))->assertUnprocessable();
        $this->assertSame(0, $order->times()->count());

        $future = $this->order(['date_from' => '2099-01-01', 'date_to' => '2099-01-02']);
        $this->as(Role::Disponent)->putJson($this->url($future), $this->body($future))->assertUnprocessable();
        $this->as(Role::Disponent)->postJson($this->url($future, '/complete'))->assertUnprocessable();

        foreach ([['vehicle_id' => null], ['cancelled_at' => now()]] as $over) {
            $closed = $this->order($over);
            $this->as(Role::Disponent)->putJson($this->url($closed), ['legs' => [], 'borders' => [], 'extras' => [], 'costs' => []])->assertUnprocessable();
        }
    }

    public function test_unvollstaendige_grenzzeile_verhindert_erledigt_und_fremdunternehmer_braucht_keine_km(): void
    {
        $order = $this->order();
        $this->as(Role::Disponent)->putJson($this->url($order), $this->body($order, 1000, 1560, [
            'borders' => [['country' => 'Österreich', 'km_in' => 1200, 'km_out' => null, 'source' => 'fahrer']],
        ]))->assertOk();
        $this->as(Role::Disponent)->postJson($this->url($order, '/complete'))->assertUnprocessable();

        $external = $this->order(['external_company' => 'Bus Huber', 'vehicle_id' => null, 'driver_id' => null]);
        $this->as(Role::Disponent)->putJson($this->url($external), $this->body($external, null, null))->assertOk()->assertJsonPath('report.missing', []);
        $this->as(Role::Disponent)->postJson($this->url($external, '/complete'))->assertOk();
    }

    public function test_fehlende_pflichtfelder_werden_je_feld_genannt(): void
    {
        $order = $this->order();
        $last = count($this->body($order)['legs'][0]['times']) - 1;
        // Schon vor dem ersten Speichern passen die Namen zu den vorbelegten Zeilen
        $before = $this->as(Role::Disponent)->getJson($this->url($order))->assertOk()->assertJsonPath('report.due', true)->json('report.missing_fields');
        $this->assertSame(['legs.0.times.0.km', "legs.0.times.$last.km"], array_keys($before));

        $body = $this->body($order, 1000, null, [
            'borders' => [['country' => 'Österreich', 'km_in' => 1200, 'km_out' => null, 'source' => 'fahrer']],
            'extras' => [
                ['title' => 'Wartezeit', 'payment' => 'rechnung', 'tax_rate' => 19],
                ['title' => 'Sonderfahrt', 'payment' => 'bar', 'tax_rate' => 19],
            ],
            'costs' => [['category' => 'parken', 'amount' => null, 'receipt_no' => 'P1', 'travel_service' => false, 'charge_customer' => false]],
        ]);
        $fields = ["legs.0.times.$last.km", 'borders.0.km_out', 'extras.0.amount', 'extras.1.amount', 'costs.0.amount'];
        $saved = $this->as(Role::Disponent)->putJson($this->url($order), $body)->assertOk()->json('report.missing_fields');
        $this->assertSame($fields, array_keys($saved));
        $errors = $this->as(Role::Disponent)->postJson($this->url($order, '/complete'))->assertUnprocessable()->json('errors');
        $this->assertSame(['report', ...$fields], array_keys($errors));

        // Ende kleiner als Anfang: rot wird das Feld am Ende
        $errors = $this->as(Role::Disponent)->putJson($this->url($order), $this->body($order, 2000, 1000))->assertUnprocessable()->json('errors');
        $this->assertSame(['report', "legs.0.times.$last.km"], array_keys($errors));
    }

    public function test_waehrend_der_fahrt_ist_fehlendes_noch_kein_fehler_und_uhrzeiten_sind_nur_hinweise(): void
    {
        $running = $this->order(['date_from' => now('Europe/Berlin')->subDay()->toDateString(), 'date_to' => now('Europe/Berlin')->addDay()->toDateString()]);
        $this->as(Role::Disponent)->putJson($this->url($running), $this->body($running, 1000, null))->assertOk()->assertJsonPath('report.due', false);

        $order = $this->order();
        $body = $this->body($order);
        $body['legs'][0]['times'][0]['time'] = null;
        $this->as(Role::Disponent)->putJson($this->url($order), $body)->assertOk()
            ->assertJsonPath('report.missing', [])->assertJsonPath('report.warnings', ['Am Anfang der Fahrt fehlt die Uhrzeit.']);
        $this->as(Role::Disponent)->postJson($this->url($order, '/complete'))->assertOk();
    }

    public function test_hinweise_sperren_nicht(): void
    {
        $vehicle = Vehicle::factory()->create();
        $first = $this->order(['vehicle_id' => $vehicle->id, 'date_from' => '2020-04-01', 'date_to' => '2020-04-01']);
        $this->as(Role::Disponent)->putJson($this->url($first), $this->body($first, 500, 1060))->assertOk();

        $order = $this->order(['vehicle_id' => $vehicle->id]);
        $res = $this->as(Role::Disponent)->putJson($this->url($order), $this->body($order, 900, 2000, [
            'borders' => [['country' => 'Österreich', 'km_in' => 100, 'km_out' => 200, 'source' => 'tachograph']],
            'extras' => [['title' => 'Wartezeit', 'amount' => 50, 'payment' => 'rechnung', 'tax_rate' => 19]],
        ]))->assertOk();

        $text = implode(' | ', $res->json('report.warnings'));
        foreach (['geplant waren 560 km', 'nicht zwischen Anfang und Ende', 'letzten Stand dieses Busses', 'ausländische Umsatzsteuer'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
        $this->as(Role::Disponent)->postJson($this->url($order, '/complete'))->assertOk();
    }

    public function test_liste_noch_zu_erfassen(): void
    {
        $past = $this->order();
        $this->order(['date_from' => '2099-01-01', 'date_to' => '2099-01-01']);
        $this->order(['status' => TripOrderStatus::Entwurf, 'driver_id' => null]);
        $this->order(['status' => TripOrderStatus::Erledigt]);
        $this->order(['cancelled_at' => now()]);
        $this->order(['date_from' => null, 'date_to' => null]);

        $this->as(Role::Disponent)->getJson('/api/trip-orders?status=zu_erfassen')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $past->id);
    }

    public function test_mehrere_strecken_haben_je_eigene_zeiten_und_kilometer(): void
    {
        $crew = ['status' => TripOrderStatus::Ausgegeben, 'number' => 'FA-2020-00001', 'vehicle_id' => Vehicle::factory()->create()->id, 'driver_id' => Driver::factory()->create()->id];
        $order = $this->makeTripOrder($crew, [
            ['title' => 'Ulm – Dresden', 'date_from' => '2020-05-10', 'date_to' => '2020-05-10', 'to_depot' => false, 'route' => ['own' => ['loaded_km' => 500, 'days' => 1]]],
            ['title' => 'Dresden – Ulm', 'date_from' => '2020-05-14', 'date_to' => '2020-05-14', 'from_depot' => false, 'route' => ['own' => ['loaded_km' => 500, 'days' => 1]]],
        ]);
        $legs = $this->as(Role::Disponent)->getJson($this->url($order))->assertOk()->json('report.legs');
        $this->assertSame(['Ulm – Dresden', 'Dresden – Ulm'], array_column($legs, 'title'));

        $set = function (int $i, int $from, ?int $to) use (&$legs) {
            $legs[$i]['times'][0]['km'] = $from;
            $legs[$i]['times'][count($legs[$i]['times']) - 1]['km'] = $to;
            $legs[$i]['times'][0]['time'] = '06:00';
            $legs[$i]['times'][count($legs[$i]['times']) - 1]['time'] = '20:00';
        };
        $set(0, 1000, 1500);
        $set(1, 1540, null);
        $save = function () use (&$legs, $order) {
            return $this->putJson($this->url($order), ['legs' => $legs, 'borders' => [], 'extras' => [], 'costs' => []]);
        };
        $this->assertSame(['km-Stand am Ende bei „Dresden – Ulm“ (letzte Zeile)'], $save()->assertOk()->json('report.missing'));
        $this->postJson($this->url($order, '/complete'))->assertUnprocessable();

        // 40 km vor Ort zwischen den Strecken gehören zu keiner von beiden
        $set(1, 1540, 2040);
        $save()->assertOk()->assertJsonPath('report.missing', [])->assertJsonPath('report.warnings', []);
        $this->postJson($this->url($order, '/complete'))->assertOk()->assertJsonPath('order.status', 'erledigt');
    }
}
