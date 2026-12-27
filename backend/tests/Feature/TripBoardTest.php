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
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesTripOrders;
use Tests\TestCase;

/** Plantafel: Verfügbarkeit, Übersicht und Einteilen durch zwei Benutzer. */
class TripBoardTest extends TestCase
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
        return $this->makeTripOrder($over + ['title' => 'Wien', 'date_from' => '2027-05-10', 'date_to' => array_key_exists('date_from', $over) ? null : '2027-05-10']);
    }

    private function free(array $query): array
    {
        return $this->as(Role::Disponent)->getJson('/api/trip-orders/availability?'.http_build_query($query))->assertOk()->json();
    }

    public function test_auswahl_nennt_belegte_und_abwesende_vor_dem_speichern(): void
    {
        $bus = Vehicle::factory()->create();
        $driver = Driver::factory()->create();
        $second = Driver::factory()->create();
        $ill = Driver::factory()->create();
        $ill->absences()->create(['type' => 'krank', 'start_date' => '2027-05-12', 'end_date' => '2027-05-13']);
        $trip = $this->order(['title' => 'Salzburg', 'date_to' => '2027-05-12', 'vehicle_id' => $bus->id, 'driver_id' => $driver->id, 'driver2_id' => $second->id]);

        $res = $this->free(['from' => '2027-05-12', 'to' => '2027-05-14']);
        $this->assertSame(['state' => 'busy', 'text' => 'Salzburg am 10.05.2027 bis 12.05.2027'], $res['vehicles'][$bus->id]);
        $this->assertSame('busy', $res['drivers'][$driver->id]['state']);
        $this->assertSame('busy', $res['drivers'][$second->id]['state']);   // auch Fahrer 2 ist eingesetzt
        $this->assertSame(['state' => 'absent', 'text' => 'Krank 12.05.2027 bis 13.05.2027'], $res['drivers'][$ill->id]);

        // Anderer Zeitraum und die eigene Fahrt: frei
        $this->assertSame([], $this->free(['from' => '2027-05-20'])['vehicles']);
        $this->assertSame([], $this->free(['from' => '2027-05-10', 'to' => '2027-05-11', 'except' => $trip->id])['vehicles']);

        // Abgesagte Fahrten belegen nichts
        $trip->forceFill(['cancelled_at' => now()])->save();
        $this->assertSame([], $this->free(['from' => '2027-05-12'])['vehicles']);
    }

    public function test_frueh_und_spaetschicht_sind_nur_ein_hinweis(): void
    {
        $bus = Vehicle::factory()->create();
        $this->order(['title' => 'Spätschicht', 'vehicle_id' => $bus->id, 'starts_at' => '2027-05-10 12:00:00']);   // 14:00 deutscher Zeit

        $early = $this->free(['from' => '2027-05-10', 'starts_at' => '2027-05-10T04:00:00Z']);
        $this->assertSame(['state' => 'same_day', 'text' => 'am selben Tag auch um 14:00: Spätschicht'], $early['vehicles'][$bus->id]);

        // Ohne Uhrzeit, mit gleicher Uhrzeit oder mehrtägig: belegt
        foreach ([[], ['starts_at' => '2027-05-10T12:00:00Z'], ['to' => '2027-05-11', 'starts_at' => '2027-05-10T04:00:00Z']] as $over) {
            $this->assertSame('busy', $this->free(['from' => '2027-05-10'] + $over)['vehicles'][$bus->id]['state']);
        }

        // Dieselbe Regel nach dem Speichern
        $order = $this->order(['starts_at' => '2027-05-10 04:00:00', 'vehicle_id' => $bus->id]);
        $warnings = $this->getJson("/api/trip-orders/{$order->id}")->json('warnings');
        $this->assertSame(['vehicle_same_day'], array_column($warnings, 'code'));
        $this->assertStringContainsString('auch um 14:00: Spätschicht', $warnings[0]['text']);

        // Eine echte Überschneidung geht vor
        $this->order(['title' => 'Rom', 'date_from' => '2027-05-09', 'date_to' => '2027-05-15', 'vehicle_id' => $bus->id]);
        $this->assertSame(['vehicle_busy'], array_column($this->getJson("/api/trip-orders/{$order->id}")->json('warnings'), 'code'));
    }

    public function test_mit_abfahrt_und_rueckkehr_zaehlt_die_uhrzeit(): void
    {
        $bus = Vehicle::factory()->create();
        $times = fn (string $from, string $to) => ['starts_at' => "2027-05-10T$from:00+02:00", 'ends_at' => "2027-05-10T$to:00+02:00"];
        $this->order(['title' => 'Ulm', 'vehicle_id' => $bus->id, 'starts_at' => '2027-05-10 06:00:00', 'ends_at' => '2027-05-10 08:30:00']);   // 08:00 bis 10:30
        $state = fn (string $from, string $to) => $this->free(['from' => '2027-05-10'] + $times($from, $to))['vehicles'][$bus->id] ?? null;

        $this->assertNull($state('11:00', '13:00'));
        $this->assertNull($state('05:00', '07:30'));
        $this->assertSame(['state' => 'tight', 'text' => 'nur 15 Minuten Abstand zu Ulm am 10.05.2027 08:00 bis 10:30 Uhr'], $state('10:45', '12:00'));
        $this->assertStringStartsWith('keinen Abstand', $state('10:30', '12:00')['text']);
        $this->assertSame(['state' => 'busy', 'text' => 'Ulm am 10.05.2027 08:00 bis 10:30 Uhr'], $state('10:00', '12:00'));

        // Dieselbe Regel nach dem Speichern, auch über Mitternacht hinweg
        $order = $this->order(['vehicle_id' => $bus->id, 'starts_at' => '2027-05-10 08:45:00', 'ends_at' => '2027-05-10 21:50:00']);   // bis 23:50
        $late = $this->order(['vehicle_id' => $bus->id, 'date_from' => '2027-05-11', 'date_to' => '2027-05-11', 'starts_at' => '2027-05-10 22:05:00', 'ends_at' => '2027-05-11 04:00:00']);
        $this->assertSame(['vehicle_tight'], array_column($this->getJson("/api/trip-orders/{$order->id}")->json('warnings'), 'code'));
        $this->assertStringContainsString('nur 15 Minuten', $this->getJson("/api/trip-orders/{$late->id}")->json('warnings.0.text'));

        $trip = $this->getJson('/api/trip-orders/board?from=2027-05-10')->json('trips.0');
        $this->assertSame(['08:00', '10:30', false, 'Ulm'], [$trip['time'], $trip['time_to'], $trip['times_missing'], $trip['title']]);
        // Nacheinander mit wenig Abstand ist „knapp“, eine Frist ist kein Konflikt
        $bus->update(['hu_due_date' => '2027-01-01']);
        $this->order(['title' => 'Bonn', 'vehicle_id' => $bus->id, 'starts_at' => '2027-05-10 07:00:00', 'ends_at' => '2027-05-10 08:35:00']);
        $trips = collect($this->getJson('/api/trip-orders/board?from=2027-05-10')->json('trips'))->keyBy('title');
        $this->assertSame([['field' => 'vehicle', 'state' => 'busy', 'day' => '2027-05-10', 'other' => 'Bonn am 10.05.2027 09:00 bis 10:35 Uhr', 'who' => $bus->fleet_number]], $trips['Ulm']['conflicts']);
        $this->assertCount(2, $trips['Ulm']['warnings']);
        $this->assertSame('Ulm am 10.05.2027 08:00 bis 10:30 Uhr', $trips['Bonn']['conflicts'][0]['other']);
    }

    public function test_tafel_zeigt_fahrten_am_rand_offene_und_spaetere(): void
    {
        $bus = Vehicle::factory()->create();
        $old = Vehicle::factory()->create();
        $driver = Driver::factory()->create();
        $driver->absences()->create(['type' => 'urlaub', 'start_date' => '2027-05-20', 'end_date' => '2027-06-02']);
        $edge = $this->order(['date_from' => '2027-05-05', 'date_to' => '2027-05-10', 'vehicle_id' => $bus->id]);
        $archived = $this->order(['date_from' => '2027-05-11', 'date_to' => null, 'vehicle_id' => $old->id]);
        $undated = $this->order(['date_from' => null, 'date_to' => null]);
        $planned = $this->order(['date_from' => null, 'date_to' => null, 'status' => TripOrderStatus::Disponiert]);
        $this->order(['date_from' => '2027-05-12', 'cancelled_at' => now()]);
        $this->order(['date_from' => '2027-05-09', 'date_to' => '2027-05-09']);
        $this->order(['date_from' => '2027-06-03', 'date_to' => '2027-06-03']);
        // Ausgegeben, aber der Bus wurde wieder herausgenommen: gehört zu den offenen; mit Fremdunternehmer nicht
        $this->order(['date_from' => '2027-06-05', 'date_to' => '2027-06-05', 'status' => TripOrderStatus::Ausgegeben, 'driver_id' => $driver->id]);
        $this->order(['date_from' => '2027-06-01', 'date_to' => '2027-06-01', 'status' => TripOrderStatus::Ausgegeben, 'external_company' => 'Huber']);
        // Überschneidet die Randfahrt, liegt selbst aber vor der Tafel: der Hinweis muss trotzdem kommen
        $this->order(['title' => 'Prag', 'date_from' => '2027-05-04', 'date_to' => '2027-05-06', 'vehicle_id' => $bus->id]);
        $old->delete();

        $res = $this->as(Role::Disponent)->getJson('/api/trip-orders/board?from=2027-05-10')->assertOk()->json();

        $this->assertSame(['2027-05-10', '2027-05-23'], [$res['from'], $res['to']]);
        $this->assertSame([$edge->id, $archived->id, $undated->id, $planned->id], array_column($res['trips'], 'id'));
        $this->assertStringContainsString('Prag', $res['trips'][0]['warnings'][0]);
        $this->assertSame('2027-05-11', $res['trips'][1]['date_to']);
        $this->assertEqualsCanonicalizing([$bus->id, $old->id], array_column($res['vehicles'], 'id'));
        $this->assertSame([$driver->id], array_column($res['drivers'], 'id'));
        $this->assertSame('Urlaub', $res['absences'][0]['label']);
        $this->assertSame(['count' => 2, 'date' => '2027-06-03'], $res['later']);
        $this->assertSame(['count' => 2, 'date' => '2027-05-09'], $res['earlier']);
    }

    public function test_rechte_und_personendaten(): void
    {
        $driver = Driver::factory()->create();
        $driver->absences()->create(['type' => 'krank', 'start_date' => '2027-05-10', 'end_date' => '2027-05-10']);
        $this->order(['driver_id' => $driver->id]);

        $res = $this->as(Role::Buchhaltung)->getJson('/api/trip-orders/board?from=2027-05-10')->assertOk()->json();
        $this->assertNull($res['drivers']);
        $this->assertSame([], $res['absences']);
        $this->assertSame([], $res['trips'][0]['warnings']);
        $this->assertSame([], $res['trips'][0]['conflicts']);
        $this->getJson('/api/trip-orders/availability?from=2027-05-10')->assertForbidden();
        $this->as(Role::Fahrer)->getJson('/api/trip-orders/board?from=2027-05-10')->assertForbidden();
    }

    public function test_zahl_der_abfragen_waechst_nicht_mit_den_fahrten(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/trip-orders/board?from=2027-05-10')->assertOk();

            return count(DB::getQueryLog());
        };
        $make = fn () => $this->order(['vehicle_id' => Vehicle::factory()->create()->id, 'driver_id' => Driver::factory()->create()->id]);
        $this->as(Role::Disponent);
        $make();
        $one = $count();
        foreach (range(1, 6) as $i) {
            $make();
        }
        $this->assertSame($one, $count());
    }

    public function test_gleichzeitiges_einteilen_ueberschreibt_nichts(): void
    {
        [$a, $b] = [Vehicle::factory()->create(), Vehicle::factory()->create()];
        $order = $this->order();
        $seen = ['vehicle_id' => null, 'driver_id' => null, 'driver2_id' => null, 'external_company' => null, 'date_from' => '2027-05-10', 'date_to' => '2027-05-10'];

        $this->as(Role::Disponent)->putJson("/api/trip-orders/{$order->id}", ['vehicle_id' => $a->id, 'base' => $seen])->assertOk();

        // Der zweite Benutzer hatte die Fahrt noch ohne Bus vor sich
        $res = $this->as(Role::Admin)->putJson("/api/trip-orders/{$order->id}", ['vehicle_id' => $b->id, 'base' => $seen])->assertUnprocessable();
        $this->assertStringContainsString($a->fresh()->display_name, $res->json('errors.conflict.0'));
        $this->assertSame($a->id, $order->fresh()->vehicle_id);

        $this->putJson("/api/trip-orders/{$order->id}", ['vehicle_id' => $b->id, 'base' => ['vehicle_id' => $a->id] + $seen])->assertOk();
        $this->assertSame($b->id, $order->fresh()->vehicle_id);
    }

    public function test_eine_reise_ist_ein_eintrag_und_belegt_bus_und_fahrer_auch_an_den_standtagen(): void
    {
        [$bus, $driver] = [Vehicle::factory()->create(), Driver::factory()->create()];
        $trip = $this->makeTripOrder(['title' => 'Dresden', 'vehicle_id' => $bus->id, 'driver_id' => $driver->id], [
            ['title' => 'Hin', 'date_from' => '2027-05-10', 'date_to' => '2027-05-10', 'to_depot' => false, 'starts_at' => '2027-05-10 04:00:00', 'ends_at' => '2027-05-10 14:00:00'],
            ['title' => 'Zurück', 'date_from' => '2027-05-14', 'date_to' => '2027-05-14', 'from_depot' => false],
        ]);

        $row = $this->as(Role::Disponent)->getJson('/api/trip-orders/board?from=2027-05-10')->assertOk()->assertJsonCount(1, 'trips')->json('trips.0');
        $this->assertSame([$trip->id, '2027-05-10', '2027-05-14', '06:00', null, true], [$row['id'], $row['date_from'], $row['date_to'], $row['time'], $row['time_to'], $row['times_missing']]);
        $this->assertSame([['Hin', '06:00', '16:00', 'Ankunft am Ziel'], ['Zurück', null, null, 'Rückkehr Betriebshof']],
            array_map(fn ($l) => [$l['title'], $l['time'], $l['time_to'], $l['labels']['end']], $row['legs']));

        // Am 12. steht der Bus in Dresden: für eine andere Fahrt belegt
        $free = $this->free(['from' => '2027-05-12']);
        $this->assertSame(['busy', 'busy'], [$free['vehicles'][$bus->id]['state'], $free['drivers'][$driver->id]['state']]);
        $this->assertSame([], $this->free(['from' => '2027-05-15'])['vehicles']);
    }
}
