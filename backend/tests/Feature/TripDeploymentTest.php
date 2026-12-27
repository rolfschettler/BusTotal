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
use App\Services\TripAttention;
use App\Support\TripFrame;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Eine Reise, bei der Bus und Fahrer am Ziel bleiben, wird einmal eingeteilt. */
class TripDeploymentTest extends TestCase
{
    use RefreshDatabase;

    private Vehicle $bus;

    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SettingsSeeder::class);
        $this->actingAs(User::factory()->create(['role' => Role::Disponent]), 'sanctum');
        [$this->bus, $this->driver] = [Vehicle::factory()->create(), Driver::factory()->create()];
    }

    /** @return array<string, TripOrder> */
    private function journey(array $over = [], array $days = ['hinfahrt' => '2027-05-10', 'vor_ort' => '2027-05-12', 'rueckfahrt' => '2027-05-20'], int $bus = 1, ?Journey $journey = null): array
    {
        $journey ??= Journey::create(['title' => 'Klassenfahrt']);
        $orders = [];
        foreach ($days as $kind => $day) {
            $section = JourneySection::where(['journey_id' => $journey->id, 'kind' => $kind])->first() ?? new JourneySection;
            $section->forceFill(['journey_id' => $journey->id, 'kind' => $kind, 'title' => $kind, 'position' => count($orders) + 1, 'start_on' => $day])->save();
            $order = new TripOrder;
            $order->forceFill($over + TripFrame::depots($kind, array_keys($days), null) + [
                'status' => TripOrderStatus::Entwurf, 'title' => $kind, 'trip_kind' => 'gelegenheit', 'vehicle_type' => 'reisebus', 'bus_no' => $bus,
                'journey_section_id' => $section->id, 'date_from' => $day, 'date_to' => $day, 'route' => ['kind' => $kind, 'trip' => ['stops' => [], 'legs' => []]],
            ])->save();
            $orders[$kind] = $order;
        }

        return $orders;
    }

    private function board(string $from = '2027-05-01', int $days = 31): array
    {
        return $this->getJson("/api/trip-orders/board?from=$from&days=$days")->assertOk()->json();
    }

    private function assign(TripOrder $order, array $data, string $scope = 'unit')
    {
        return $this->putJson("/api/trip-orders/{$order->id}", $data + ['scope' => $scope]);
    }

    public function test_die_reise_ist_ein_eintrag_und_wird_einmal_eingeteilt(): void
    {
        $orders = $this->journey();
        $trips = $this->board()['trips'];
        $this->assertCount(1, $trips);
        $this->assertSame(['Klassenfahrt', '2027-05-10', '2027-05-20', $orders['hinfahrt']->id], [$trips[0]['title'], $trips[0]['date_from'], $trips[0]['date_to'], $trips[0]['id']]);
        $this->assertSame(['hinfahrt', 'vor_ort', 'rueckfahrt'], array_column($trips[0]['legs'], 'title'));
        $this->assertSame([true, true, null], array_column($trips[0]['line'], 'stays_after'));

        $this->assign($orders['hinfahrt'], ['vehicle_id' => $this->bus->id, 'driver_id' => $this->driver->id])->assertOk();
        foreach ($orders as $o) {
            $this->assertSame([$this->bus->id, $this->driver->id, TripOrderStatus::Disponiert], [$o->fresh()->vehicle_id, $o->fresh()->driver_id, $o->fresh()->status]);
        }
        $board = $this->board();
        $this->assertSame('disponiert', $board['trips'][0]['status']);
        // Die Standtage zeigt der Balken selbst
        $this->assertSame([], $board['away']);
        // Auch an einem reinen Standtag und über Monatsgrenzen ist der Bus zu sehen
        $this->assertSame('Klassenfahrt', $this->board('2027-05-15', 1)['trips'][0]['title']);
    }

    public function test_einfache_fahrt_bleibt_ein_einzelner_eintrag(): void
    {
        $order = $this->journey([], ['hinfahrt' => '2027-05-10'])['hinfahrt'];
        $trip = $this->board()['trips'][0];
        $this->assertSame(['hinfahrt', [], null], [$trip['title'], $trip['legs'], $trip['line']]);
        $this->assign($order, ['vehicle_id' => $this->bus->id])->assertOk()->assertJsonPath('line', null);
    }

    public function test_frei_ist_nur_wer_die_ganze_reise_frei_ist(): void
    {
        $orders = $this->journey();
        $ill = Driver::factory()->create();
        $ill->absences()->create(['type' => 'urlaub', 'start_date' => '2027-05-15', 'end_date' => '2027-05-16']);
        $other = new TripOrder;
        $other->forceFill(['status' => TripOrderStatus::Entwurf, 'title' => 'Ulm', 'trip_kind' => 'gelegenheit', 'bus_no' => 1, 'date_from' => '2027-05-14', 'date_to' => '2027-05-14', 'vehicle_id' => $this->bus->id])->save();

        $free = fn (string $scope) => $this->getJson('/api/trip-orders/availability?'.http_build_query(['from' => '2027-05-10', 'except' => $orders['hinfahrt']->id, 'scope' => $scope]))->assertOk()->json();
        $this->assertSame([], $free('leg')['vehicles']);
        $this->assertSame('busy', $free('unit')['vehicles'][$this->bus->id]['state']);
        $this->assertSame('absent', $free('unit')['drivers'][$ill->id]['state']);

        // Trotzdem eingeteilt: Hinweis an der Reise und an der anderen Fahrt, beide sind umzuplanen
        $this->assign($orders['hinfahrt'], ['vehicle_id' => $this->bus->id, 'driver_id' => $ill->id])->assertOk();
        $this->getJson("/api/trip-orders/{$orders['vor_ort']->id}")->assertJsonPath('warnings.0.code', 'absence');
        $other->forceFill(['driver_id' => $this->driver->id, 'status' => TripOrderStatus::Disponiert])->save();
        $this->travelTo('2027-05-01');
        $query = TripOrder::query()->select('trip_orders.*');
        app(TripAttention::class)->filter($query, ['umplanen']);
        $this->assertEqualsCanonicalizing([$other->id, $orders['vor_ort']->id], $query->pluck('id')->all());
        $trips = collect($this->board()['trips'])->keyBy('title');
        $this->assertSame('absent', $trips['Klassenfahrt']['conflicts'][0]['state']);
        $this->assertSame('away', $trips['Ulm']['conflicts'][0]['state']);
    }

    public function test_ausnahme_fuer_eine_strecke_teilt_den_eintrag(): void
    {
        $orders = $this->journey(['vehicle_id' => $this->bus->id, 'driver_id' => $this->driver->id, 'status' => TripOrderStatus::Disponiert]);
        $second = Driver::factory()->create();

        $line = $this->assign($orders['rueckfahrt'], ['driver_id' => $second->id], 'leg')->assertOk()->json('line');
        $this->assertSame([true, true, true], array_column($line, 'in_chain'));
        $this->assertSame($this->driver->id, $orders['hinfahrt']->fresh()->driver_id);
        $board = $this->board();
        $this->assertSame(['Klassenfahrt', 'rueckfahrt'], array_column($board['trips'], 'title'));
        // Der Bus steht dazwischen weiter am Ziel, der erste Fahrer nicht
        $this->assertSame(['vehicle'], array_column($board['away'], 'field'));

        // Umplanen des Eintrags lässt die Ausnahme stehen, „ganze Reise“ nicht
        $bus = Vehicle::factory()->create();
        $this->assign($orders['hinfahrt'], ['driver_id' => $this->driver->id, 'vehicle_id' => $bus->id])->assertOk();
        $this->assertSame([$bus->id, $this->bus->id], [$orders['vor_ort']->fresh()->vehicle_id, $orders['rueckfahrt']->fresh()->vehicle_id]);
        $third = Driver::factory()->create();
        $this->assign($orders['hinfahrt'], ['driver_id' => $third->id], 'chain')->assertOk();
        $this->assertSame($third->id, $orders['rueckfahrt']->fresh()->driver_id);
    }

    public function test_ausgegebene_strecken_brauchen_eine_begruendung_und_erledigte_bleiben(): void
    {
        $orders = $this->journey(['vehicle_id' => $this->bus->id, 'driver_id' => $this->driver->id, 'status' => TripOrderStatus::Disponiert]);
        $orders['hinfahrt']->forceFill(['status' => TripOrderStatus::Erledigt, 'number' => 'FA-1'])->save();
        $orders['rueckfahrt']->forceFill(['status' => TripOrderStatus::Ausgegeben, 'number' => 'FA-2'])->save();
        $trip = $this->board()['trips'][0];
        $this->assertSame([$orders['vor_ort']->id, false, true], [$trip['id'], $trip['locked'], $trip['needs_reason']]);

        $bus = Vehicle::factory()->create();
        $this->assertStringContainsString('rueckfahrt', $this->assign($orders['vor_ort'], ['vehicle_id' => $bus->id])->assertUnprocessable()->json('message'));
        $this->assertSame($this->bus->id, $orders['vor_ort']->fresh()->vehicle_id);   // ganz oder gar nicht
        $this->assign($orders['vor_ort'], ['vehicle_id' => $bus->id, 'reason' => 'Panne'])->assertOk();
        $this->assertSame([$this->bus->id, $bus->id, $bus->id], array_map(fn ($o) => $o->fresh()->vehicle_id, array_values($orders)));
        $this->assertSame(TripOrderStatus::Ausgegeben, $orders['rueckfahrt']->fresh()->status);
    }

    public function test_bus_faehrt_zwischendurch_nach_hause(): void
    {
        $orders = $this->journey(['vehicle_id' => $this->bus->id, 'driver_id' => $this->driver->id, 'status' => TripOrderStatus::Disponiert]);
        $orders['vor_ort']->forceFill(['depot_departure_at' => '2027-05-12 07:00:00', 'depot_return_at' => '2027-05-12 15:00:00'])->save();
        $orders['rueckfahrt']->forceFill(['depot_departure_at' => '2027-05-20 08:00:00', 'depot_return_at' => '2027-05-20 16:00:00'])->save();
        $url = "/api/trip-orders/{$orders['vor_ort']->id}/stay";

        $this->putJson($url, ['stays' => false])->assertOk()->assertJsonPath('labels.end', 'Rückkehr Betriebshof')->assertJsonPath('line.1.stays_after', false);
        $pickup = $orders['rueckfahrt']->fresh();
        $this->assertSame('Abfahrt Betriebshof', $pickup->labels()['start']);
        // Die Abfahrt mit den Gästen bleibt, die am Betriebshof ist noch unbekannt
        $this->assertSame(['2027-05-20 08:00:00', null], [$pickup->departure_at->toDateTimeString(), $pickup->depot_departure_at]);
        $this->assertNull($orders['vor_ort']->fresh()->depot_return_at);

        // Zwei Einträge, dazwischen ist der Bus frei, und jeder lässt sich für sich einteilen
        $this->assertSame(['Klassenfahrt', 'rueckfahrt'], array_column($this->board()['trips'], 'title'));
        $this->assertSame([], $this->getJson('/api/trip-orders/availability?from=2027-05-16')->json('vehicles'));
        $bus = Vehicle::factory()->create();
        $this->assign($pickup, ['vehicle_id' => $bus->id], 'chain')->assertOk();
        $this->assertSame($this->bus->id, $orders['hinfahrt']->fresh()->vehicle_id);

        // Zurück: Die Abfahrt mit den Gästen ist wieder der Beginn
        $this->assign($pickup, ['vehicle_id' => $this->bus->id])->assertOk();
        $this->putJson($url, ['stays' => true])->assertOk();
        $this->assertSame('2027-05-20 08:00:00', $orders['rueckfahrt']->fresh()->depot_departure_at->toDateTimeString());
        $this->assertCount(1, $this->board()['trips']);

        $orders['rueckfahrt']->fresh()->forceFill(['status' => TripOrderStatus::Ausgegeben, 'number' => 'FA-1'])->save();
        $this->putJson($url, ['stays' => false])->assertUnprocessable();
        $this->putJson("/api/trip-orders/{$orders['rueckfahrt']->id}/stay", ['stays' => false])->assertUnprocessable();
    }

    public function test_mehrere_busse_und_strecken_ohne_datum(): void
    {
        $journey = Journey::create(['title' => 'Klassenfahrt']);
        $one = $this->journey([], journey: $journey);
        $two = $this->journey([], bus: 2, journey: $journey);
        $this->assertSame(['Klassenfahrt, Reisebus 1', 'Klassenfahrt, Reisebus 2'], collect($this->board()['trips'])->pluck('title')->sort()->values()->all());

        // Der Ausflug hat noch kein Datum: steht einzeln in der Liste, bekommt aber denselben Bus
        $one['vor_ort']->forceFill(['date_from' => null, 'date_to' => null])->save();
        $this->assertContains($one['vor_ort']->id, array_column($this->board()['trips'], 'id'));
        $this->assign($one['hinfahrt'], ['vehicle_id' => $this->bus->id])->assertOk();
        $this->assertSame($this->bus->id, $one['vor_ort']->fresh()->vehicle_id);
        $this->assertNull($two['hinfahrt']->fresh()->vehicle_id);
    }
}
