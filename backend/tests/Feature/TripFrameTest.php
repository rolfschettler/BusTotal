<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\TripOrderStatus;
use App\Models\Driver;
use App\Models\Journey;
use App\Models\JourneySection;
use App\Models\TripOrder;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\TripOrderPdf;
use App\Support\TripFrame;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Hinfahrt, Fahrt vor Ort und Rückfahrt: Der Bus steht zwischen den Strecken am Ziel, nicht am Betriebshof. */
class TripFrameTest extends TestCase
{
    use RefreshDatabase;

    private const KINDS = ['hinfahrt', 'vor_ort', 'rueckfahrt'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SettingsSeeder::class);
        $this->actingAs(User::factory()->create(['role' => Role::Disponent]), 'sanctum');
    }

    /** @return array<string, TripOrder> Reise Dresden vom 10. bis 14.05.2027, Ausflug am 12. */
    private function journey(array $over = []): array
    {
        $journey = Journey::create(['title' => 'Dresden']);
        $orders = [];
        foreach (['hinfahrt' => '2027-05-10', 'vor_ort' => '2027-05-12', 'rueckfahrt' => '2027-05-14'] as $kind => $day) {
            $section = new JourneySection;
            $section->forceFill(['journey_id' => $journey->id, 'kind' => $kind, 'title' => $kind, 'position' => count($orders) + 1, 'start_on' => $day])->save();
            $order = new TripOrder;
            $order->forceFill($over + TripFrame::depots($kind, self::KINDS, null) + [
                'status' => TripOrderStatus::Entwurf, 'title' => $kind, 'trip_kind' => 'gelegenheit', 'vehicle_type' => 'reisebus', 'bus_no' => 1,
                'journey_section_id' => $section->id, 'date_from' => $day, 'date_to' => $day,
                'route' => ['kind' => $kind, 'trip' => ['loaded_km' => 68, 'empty_km' => 0, 'drive_s' => 5580, 'days' => 1,
                    'stops' => [['label' => 'Messering 6, Dresden'], ['label' => 'Am Schloßpark 19, Königsbrück']], 'legs' => []]],
            ])->save();
            $orders[$kind] = $order;
        }

        return $orders;
    }

    public function test_betriebshof_nur_wo_der_bus_dort_ist(): void
    {
        $ends = fn (?string $kind, array $kinds, ?array $trip = null) => array_values(TripFrame::depots($kind, $kinds, $trip));

        $this->assertSame([true, false], $ends('hinfahrt', self::KINDS));
        $this->assertSame([false, false], $ends('vor_ort', self::KINDS));
        $this->assertSame([false, true], $ends('rueckfahrt', self::KINDS));
        // Einzelne Fahrt und Fahrt ohne Reise
        $this->assertSame([true, true], $ends('hinfahrt', ['hinfahrt']));
        $this->assertSame([true, true], $ends('vor_ort', ['vor_ort', 'vor_ort']));
        $this->assertSame([true, true], $ends(null, []));
        // Geplante Leerfahrten vom und zum Betriebshof, Hinfahrt mit Rückweg
        $this->assertSame([true, true], $ends('hinfahrt', self::KINDS, ['legs' => [['empty' => false], ['empty' => true]]]));
        $this->assertSame([true, true], $ends('rueckfahrt', self::KINDS, ['legs' => [['empty' => true], ['empty' => false]]]));
        $this->assertSame([true, true], $ends('hinfahrt', self::KINDS, ['round_trip' => true]));
    }

    public function test_jede_strecke_hat_ihre_eigenen_tage(): void
    {
        $days = fn (string $kind, array $kinds, ?string $start, array $route = []) => array_values(TripFrame::days($kind, $kinds, $route, $start, '2027-05-10', '2027-05-14'));

        $this->assertSame(['2027-05-10', '2027-05-10'], $days('hinfahrt', self::KINDS, '2027-05-10'));
        $this->assertSame(['2027-05-12', '2027-05-13'], $days('vor_ort', self::KINDS, '2027-05-12', ['own' => ['days' => 2]]));
        $this->assertSame([null, null], $days('vor_ort', self::KINDS, null));
        $this->assertSame(['2027-05-13', '2027-05-14'], $days('rueckfahrt', self::KINDS, null, ['trip' => ['days' => 2]]));
        // Die einzige Strecke ist die ganze Reise
        $this->assertSame(['2027-05-10', '2027-05-14'], $days('hinfahrt', ['hinfahrt'], '2027-05-10'));
    }

    public function test_fahrt_vor_ort_fragt_nach_abfahrt_und_ende(): void
    {
        $order = $this->journey()['vor_ort'];
        $url = "/api/trip-orders/{$order->id}";
        $this->getJson($url)->assertOk()->assertJsonPath('labels.start', 'Abfahrt')->assertJsonPath('labels.end', 'Ende der Fahrt')
            ->assertJsonPath('labels.start_place', 'Messering 6, Dresden');

        // Die Gäste steigen vor der Abfahrt ein
        $times = ['depot_departure_at' => '2027-05-12T07:00:00Z', 'depot_return_at' => '2027-05-12T15:00:00Z'];
        $this->putJson($url, $times + ['staging_at' => '2027-05-12T07:30:00Z'])->assertUnprocessable();
        $this->putJson($url, $times + ['staging_at' => '2027-05-12T06:30:00Z'])->assertOk();
        $this->putJson($url, ['depot_return_at' => '2027-05-12T06:00:00Z'])->assertUnprocessable()
            ->assertJsonPath('errors.assignment.0', '„Ende der Fahrt“ muss nach „Abfahrt“ liegen.');

        $html = app(TripOrderPdf::class)->html($order->fresh());
        $this->assertStringNotContainsString('Betriebshof', $html);
        $this->assertStringContainsString('Ende der Fahrt', $html);

        // Alle Kilometer sind mit Gästen, nichts zählt als leere Fahrt zum Betriebshof
        $order->fresh()->forceFill(['status' => TripOrderStatus::Disponiert])->save();
        $report = $this->getJson("$url/report")->assertOk()->json('report');
        $this->assertSame(['Abfahrt erster Halt', 'Ende der Fahrt'], array_column($report['times'], 'event'));
        $this->assertSame([null, 'befoerderung'], array_column($report['times'], 'leg'));
        $this->assertSame(['Abfahrt erster Halt' => '12.05.2027 09:00', 'Ende der Fahrt' => '12.05.2027 17:00'], $report['planned_times']);

        // Ausflug mit Rückweg: endet wieder am ersten Halt
        $order = $order->fresh();
        $order->forceFill(['route' => array_replace_recursive($order->route, ['trip' => ['round_trip' => true]])])->save();
        $times = $this->getJson("$url/report")->assertOk()->assertJsonPath('report.planned_times', ['Abfahrt erster Halt' => '12.05.2027 09:00', 'Ende der Fahrt' => '12.05.2027 17:00'])->json('report.times');
        $this->assertSame(['Abfahrt erster Halt', 'Ankunft Ziel', 'Abfahrt Rückreise', 'Ende der Fahrt'], array_column($times, 'event'));
        $this->assertSame(['Messering 6, Dresden', 'Am Schloßpark 19, Königsbrück', null, 'Messering 6, Dresden'], array_column($times, 'place'));
        $this->getJson($url)->assertJsonPath('labels.end_place', 'Messering 6, Dresden');
    }

    public function test_bezeichnung_laesst_sich_ueberschreiben(): void
    {
        $order = $this->journey()['vor_ort'];
        $url = "/api/trip-orders/{$order->id}";
        $this->putJson($url, ['title' => 'Ausflug Schloss Königsbrück'])->assertOk()->assertJsonPath('title', 'Ausflug Schloss Königsbrück');
        $this->putJson($url, ['title' => ' '])->assertUnprocessable()->assertJsonValidationErrors(['title']);

        // Der Fahrer hat den Auftrag schon: nur mit Begründung
        $order->fresh()->forceFill(['status' => TripOrderStatus::Ausgegeben, 'number' => 'FA-2027-00001'])->save();
        $this->putJson($url, ['title' => 'Ausflug'])->assertUnprocessable();
        $this->putJson($url, ['title' => 'Ausflug', 'reason' => 'Ziel geändert'])->assertOk();

        // Regelmäßige Fahrten hängen über die Bezeichnung zusammen
        $order->fresh()->forceFill(['unit_price' => 180])->save();
        $this->putJson($url, ['title' => 'Anders', 'reason' => 'x'])->assertUnprocessable();
    }

    public function test_hinfahrt_und_rueckfahrt_haben_nur_eine_zeile_zum_betriebshof(): void
    {
        $orders = $this->journey(['depot_departure_at' => '2027-05-10 06:00:00', 'depot_return_at' => '2027-05-10 16:00:00']);
        $events = fn (string $kind) => array_column($this->getJson("/api/trip-orders/{$orders[$kind]->id}/report")->assertOk()->json('report.times'), 'event');

        $this->assertSame(['Abfahrt Betriebshof', 'Abfahrt erster Halt', 'Ankunft Ziel'], $events('hinfahrt'));
        $this->assertSame(['Abfahrt erster Halt', 'Ankunft Ziel', 'Ende am Betriebshof'], $events('rueckfahrt'));
    }

    public function test_zwischen_den_strecken_ist_der_bus_unterwegs(): void
    {
        [$bus, $driver] = [Vehicle::factory()->create(), Driver::factory()->create()];
        $orders = $this->journey(['vehicle_id' => $bus->id, 'driver_id' => $driver->id]);

        $free = fn (string $from, array $more = []) => $this->getJson('/api/trip-orders/availability?'.http_build_query(['from' => $from] + $more))->assertOk()->json();
        $text = 'mit der Reise „Dresden“ unterwegs (10.05.2027 bis 12.05.2027)';
        $this->assertSame(['state' => 'away', 'text' => $text], $free('2027-05-11')['vehicles'][$bus->id]);
        $this->assertSame('away', $free('2027-05-13')['drivers'][$driver->id]['state']);
        $this->assertSame('busy', $free('2027-05-12')['vehicles'][$bus->id]['state']);
        $this->assertSame([], $free('2027-05-16')['vehicles']);
        // Für einen weiteren Ausflug derselben Reise ist der Bus frei
        $this->assertSame([], $free('2027-05-11', ['except' => $orders['vor_ort']->id])['vehicles']);

        // Auf der Plantafel ist die Reise ein Balken (TripDeploymentTest); an einer anderen Fahrt steht der Hinweis
        $other = new TripOrder;
        $other->forceFill(['status' => TripOrderStatus::Entwurf, 'title' => 'Ulm', 'trip_kind' => 'gelegenheit', 'bus_no' => 1, 'date_from' => '2027-05-11', 'date_to' => '2027-05-11'])->save();
        $this->putJson("/api/trip-orders/{$other->id}", ['vehicle_id' => $bus->id])->assertOk()->assertJsonPath('warnings.0.code', 'vehicle_away')
            ->assertJsonPath('warnings.0.text', "Das Fahrzeug {$bus->display_name} ist $text.");
    }
}
