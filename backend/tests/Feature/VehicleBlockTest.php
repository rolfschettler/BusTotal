<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Driver;
use App\Models\TripOrder;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\MakesTripOrders;
use Tests\TestCase;

/** Bus für einen Zeitraum sperren (Werkstatt): ein Hinweis in Auswahl, Fahrtauftrag, Liste und Plantafel, keine Sperre. */
class VehicleBlockTest extends TestCase
{
    use MakesTripOrders, RefreshDatabase;

    private const BLOCK = ['type' => 'werkstatt', 'start_date' => '2027-02-12', 'end_date' => '2027-02-14', 'notes' => 'Getriebe'];

    private Vehicle $bus;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SettingsSeeder::class);
        Carbon::setTestNow('2027-02-01 10:00:00');
        $this->bus = Vehicle::factory()->create();
        $this->as(Role::Disponent);
    }

    private function as(Role $role): static
    {
        return $this->actingAs(User::factory()->create(['role' => $role]), 'sanctum');
    }

    private function trip(string $day): TripOrder
    {
        return $this->makeTripOrder([
            'title' => $day, 'vehicle_type' => null, 'bus_no' => 1, 'status' => 'disponiert', 'vehicle_id' => $this->bus->id, 'driver_id' => Driver::factory()->create()->id,
            'date_from' => $day, 'date_to' => $day, 'starts_at' => "$day 08:00:00", 'ends_at' => "$day 12:00:00",
        ]);
    }

    public function test_sperre_anlegen_aendern_loeschen_und_rechte(): void
    {
        $url = "/api/vehicles/{$this->bus->id}/blocks";
        $this->postJson($url, [])->assertJsonValidationErrors(['type', 'start_date', 'end_date']);
        $this->postJson($url, ['end_date' => '2027-02-11'] + self::BLOCK)->assertJsonValidationErrors('end_date');
        $id = $this->postJson($url, self::BLOCK)->assertCreated()->json('id');
        $this->postJson($url, ['start_date' => '2027-02-14', 'end_date' => '2027-02-16'] + self::BLOCK)->assertJsonValidationErrors('start_date');
        $this->putJson("$url/$id", ['notes' => null] + self::BLOCK)->assertOk();
        $this->getJson("/api/vehicles/{$this->bus->id}")->assertJsonPath('blocks.0.type', 'werkstatt')->assertJsonPath('blocked_today', false);
        Carbon::setTestNow('2027-02-14 10:00:00');
        $this->getJson("/api/vehicles/{$this->bus->id}")->assertJsonPath('blocked_today', true);

        $other = Vehicle::factory()->create();
        $this->deleteJson("/api/vehicles/{$other->id}/blocks/$id")->assertNotFound();
        $this->as(Role::Buchhaltung)->deleteJson("$url/$id")->assertForbidden();
        $this->as(Role::Disponent)->deleteJson("$url/$id")->assertOk();
        $this->getJson("/api/vehicles/{$this->bus->id}")->assertJsonCount(0, 'blocks');
    }

    public function test_auswahl_auftrag_liste_und_plantafel_sagen_dasselbe(): void
    {
        $this->bus->blocks()->create(self::BLOCK);
        // Der letzte Tag zählt mit, der Tag danach ist frei
        $states = ['2027-02-11' => null, '2027-02-12' => 'blocked', '2027-02-14' => 'blocked', '2027-02-15' => null];
        $trips = array_map($this->trip(...), array_combine(array_keys($states), array_keys($states)));
        foreach ($states as $day => $state) {
            $trip = $trips[$day];
            $this->assertSame($state, $this->getJson("/api/trip-orders/availability?from=$day&to=$day&except={$trip->id}")->assertOk()->json("vehicles.{$this->bus->id}.state"), "Auswahl $day");
            $order = $this->getJson("/api/trip-orders/{$trip->id}")->assertOk();
            $this->assertSame($state, collect($order->json('warnings'))->firstWhere('field', 'vehicle')['state'] ?? null, "Auftrag $day");
            $this->assertSame($state === null ? 'ausgeben' : 'umplanen', $order->json('next_step.step'), "Schritt $day");
            $board = collect($this->getJson("/api/trip-orders/board?from=$day&days=7")->assertOk()->json('trips'))->firstWhere('id', $trip->id);
            $this->assertSame($state, $board['conflicts'][0]['state'] ?? null, "Plantafel $day");
        }
        $this->assertEqualsCanonicalizing(['2027-02-12', '2027-02-14'], collect($this->getJson('/api/trip-orders?step=umplanen')->json('data'))->pluck('title')->all());
    }

    public function test_plantafel_zeigt_die_sperre_auch_ohne_fahrt_und_der_buchhaltung(): void
    {
        $this->bus->blocks()->create(self::BLOCK);
        $shown = [['vehicle_id' => $this->bus->id, 'label' => 'Werkstatt', 'start_date' => '2027-02-12', 'end_date' => '2027-02-14']];
        $this->getJson('/api/trip-orders/board?from=2027-02-14&days=7')->assertOk()->assertJsonPath('blocks', $shown);
        $this->getJson('/api/trip-orders/board?from=2027-02-15&days=7')->assertJsonPath('blocks', []);
        $this->as(Role::Buchhaltung)->getJson('/api/trip-orders/board?from=2027-02-01&days=28')->assertJsonPath('blocks', $shown);
    }

    public function test_rueckerfasste_fahrt_in_der_sperre_faellt_auf_bis_die_sperre_stimmt(): void
    {
        $block = $this->bus->blocks()->create(self::BLOCK);
        // Zwei rückerfasste Fahrten zur selben Zeit: Nur die Sperre wird gemeldet, denn nur sie lässt sich noch ändern
        [$trip] = [$this->trip('2027-02-13'), $this->trip('2027-02-13')];
        TripOrder::query()->update(['status' => 'erledigt']);
        $board = fn () => collect($this->getJson('/api/trip-orders/board?from=2027-02-08&days=7')->assertOk()->json('trips'))->firstWhere('id', $trip->id);

        $this->assertSame(['blocked'], array_column($board()['conflicts'], 'state'));
        $this->assertCount(1, $board()['warnings']);
        $this->assertStringContainsString('war in dieser Zeit gesperrt (Werkstatt 12.02.2027 bis 14.02.2027), ist aber gefahren', $board()['warnings'][0]);

        $block->update(['start_date' => '2027-02-14']);
        $this->assertSame([], $board()['conflicts']);
    }

    public function test_spaeter_eingetragene_werkstatt_markiert_alle_betroffenen_fahrten(): void
    {
        // Erst die Fahrten in jedem Stand, dann die Sperre
        foreach (['2027-02-11' => 'disponiert', '2027-02-12' => 'disponiert', '2027-02-13' => 'ausgegeben', '2027-02-14' => 'erledigt'] as $day => $status) {
            $this->trip($day)->forceFill(['status' => $status])->save();
        }
        $this->trip('2027-02-10')->forceFill(['title' => 'mehrtägig', 'date_to' => '2027-02-12', 'ends_at' => '2027-02-12 07:00:00'])->save();
        $this->postJson("/api/vehicles/{$this->bus->id}/blocks", self::BLOCK)->assertCreated();

        $red = collect($this->getJson('/api/trip-orders/board?from=2027-02-08&days=14')->assertOk()->json('trips'))
            ->filter(fn (array $t) => in_array('blocked', array_column($t['conflicts'], 'state'), true))->pluck('title')->all();
        $this->assertEqualsCanonicalizing(['mehrtägig', '2027-02-12', '2027-02-13', '2027-02-14'], $red);
        // In der Liste steht „Umplanen“ bei allen, die noch nicht gefahren sind
        $replan = collect($this->getJson('/api/trip-orders?step=umplanen')->json('data'))->pluck('title');
        $this->assertSame([], array_diff(['mehrtägig', '2027-02-12', '2027-02-13'], $replan->all()));
        $this->assertNotContains('2027-02-14', $replan);
    }

    public function test_die_sperre_ist_nur_ein_hinweis(): void
    {
        $this->bus->blocks()->create(self::BLOCK);
        $this->postJson("/api/trip-orders/{$this->trip('2027-02-13')->id}/issue")->assertOk()->assertJsonPath('status', 'ausgegeben');
    }
}
