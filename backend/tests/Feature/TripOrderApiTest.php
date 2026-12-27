<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\TripOrderStatus;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\TripOrder;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesTripOrders;
use Tests\TestCase;

/** Etappe 2, Schritt 4: Schnittstelle /api/trip-orders. */
class TripOrderApiTest extends TestCase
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
        $times = array_key_exists('date_from', $over) ? [] : ['starts_at' => '2027-05-10 04:00:00', 'ends_at' => '2027-05-12 18:00:00'];

        return $this->makeTripOrder($over + $times + ['date_from' => '2027-05-10', 'date_to' => $over['date_from'] ?? '2027-05-12']);
    }

    public function test_rechte(): void
    {
        $order = $this->order();

        $this->as(Role::Buchhaltung)->getJson('/api/trip-orders')->assertOk();
        $this->as(Role::Buchhaltung)->getJson("/api/trip-orders/{$order->id}")->assertOk();
        $this->as(Role::Buchhaltung)->putJson("/api/trip-orders/{$order->id}", ['passengers' => 5])->assertForbidden();
        $this->as(Role::Buchhaltung)->postJson("/api/trip-orders/{$order->id}/issue")->assertForbidden();
        $this->as(Role::Fahrer)->getJson('/api/trip-orders')->assertForbidden();
    }

    public function test_liste_sortiert_nach_fahrtbeginn_und_filtert(): void
    {
        $late = $this->order(['title' => 'Salzburg', 'date_from' => '2027-06-01', 'date_to' => '2027-06-01']);
        $early = $this->order(['title' => 'Wien', 'date_from' => '2027-05-01']);
        $undated = $this->order(['title' => 'Prag', 'date_from' => null, 'date_to' => null]);
        $done = $this->order(['title' => 'Linz', 'status' => TripOrderStatus::Disponiert]);

        $res = $this->as(Role::Disponent)->getJson('/api/trip-orders')->assertOk();
        $this->assertSame([$early->id, $done->id, $late->id, $undated->id], array_column($res->json('data'), 'id'));

        $this->as(Role::Disponent)->getJson('/api/trip-orders?status=disponiert')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $done->id);
        $this->as(Role::Disponent)->getJson('/api/trip-orders?status=unsinn')->assertUnprocessable();
    }

    public function test_suche_am_wortanfang_in_strecke_und_kunde(): void
    {
        $customer = Customer::factory()->create(['company_name' => 'Reisebüro Sonnenschein', 'last_name' => null, 'first_name' => null]);
        $mine = $this->order(['title' => 'Hamburg – Berlin', 'customer_id' => $customer->id]);
        $this->order(['title' => 'Ulm – Augsburg']);

        $ids = fn (string $q) => array_column($this->as(Role::Disponent)->getJson('/api/trip-orders?q='.urlencode($q))->assertOk()->json('data'), 'id');

        $this->assertSame([$mine->id], $ids('Berl'));          // zweites Wort der Strecke
        $this->assertSame([$mine->id], $ids('Sonnen'));        // Kunde
        $this->assertSame([], $ids('burg'));                   // nicht mitten im Wort
    }

    public function test_anzeige_nennt_hinweise_und_zeigt_keine_preise(): void
    {
        $vehicle = Vehicle::factory()->create(['hu_due_date' => '2020-01-01']);
        $order = $this->order(['vehicle_id' => $vehicle->id]);

        $res = $this->as(Role::Disponent)->getJson("/api/trip-orders/{$order->id}")->assertOk()
            ->assertJsonPath('status_label', 'Zu planen')
            ->assertJsonPath('vehicle_type_label', 'Reisebus')
            ->assertJsonPath('warnings.0.code', 'vehicle_deadline');
        $this->assertStringNotContainsString('price', json_encode($res->json()));
    }

    public function test_disponieren_ueber_die_schnittstelle(): void
    {
        $order = $this->order();
        $vehicle = Vehicle::factory()->create();
        $driver = Driver::factory()->create();

        $this->as(Role::Disponent)->putJson("/api/trip-orders/{$order->id}", ['vehicle_id' => $vehicle->id, 'driver_id' => $driver->id, 'passengers' => 'ca. 40 Pers.', 'driver_note' => 'Treffpunkt 6 Uhr'] + $this->leg($order, ['staging_at' => '2027-05-10T06:30:00+02:00']))
            ->assertOk()->assertJsonPath('status', 'disponiert')->assertJsonPath('vehicle.id', $vehicle->id)->assertJsonPath('driver.id', $driver->id)
            ->assertJsonPath('passengers', 'ca. 40 Pers.')->assertJsonPath('legs.0.staging_at', '2027-05-10T04:30:00.000000Z');

        // Unmögliches und fehlerhafte Eingaben
        $this->as(Role::Disponent)->putJson("/api/trip-orders/{$order->id}", ['driver2_id' => $driver->id])->assertUnprocessable()->assertJsonValidationErrors(['assignment']);
        $this->as(Role::Disponent)->putJson("/api/trip-orders/{$order->id}", ['passengers' => str_repeat('x', 41)])->assertUnprocessable()->assertJsonValidationErrors(['passengers']);
        $this->as(Role::Disponent)->putJson("/api/trip-orders/{$order->id}", $this->leg($order, ['staging_at' => 'halb sieben']))->assertUnprocessable()->assertJsonValidationErrors(['legs.0.staging_at']);
        $this->as(Role::Disponent)->putJson("/api/trip-orders/{$order->id}", $this->leg($order, ['boardings' => [['place' => 'Ulm', 'time' => '6 Uhr']]]))->assertUnprocessable()->assertJsonValidationErrors(['legs.0.boardings.0.time']);
        $this->as(Role::Disponent)->putJson("/api/trip-orders/{$order->id}", $this->leg($order, ['boardings' => [['place' => '', 'time' => '06:30']]]))->assertUnprocessable()->assertJsonValidationErrors(['assignment']);
        $this->as(Role::Disponent)->putJson("/api/trip-orders/{$order->id}", ['vehicle_id' => 'kein-uuid'])->assertUnprocessable()->assertJsonValidationErrors(['vehicle_id']);

        // Leerer Fremdunternehmer zählt als nicht angegeben
        $this->as(Role::Disponent)->putJson("/api/trip-orders/{$order->id}", ['external_company' => '  '])->assertOk()->assertJsonPath('external_company', null);
    }

    public function test_zeiten_duerfen_beim_planen_fehlen_und_bestimmen_die_tage(): void
    {
        $order = $this->order(['external_company' => 'Bus Huber', 'date_from' => '2027-05-10']);
        $url = "/api/trip-orders/{$order->id}";
        $this->as(Role::Disponent);

        // Ohne Zeiten lässt sich einteilen, aber nicht ausgeben. Eine Seite allein genügt nicht.
        $this->putJson($url, ['notes' => 'x'])->assertOk()->assertJsonPath('status', 'entwurf')->assertJsonPath('missing_text', 'Es fehlt noch: Uhrzeiten.');
        $this->assertSame('Es fehlt noch: Uhrzeiten.', $this->postJson("$url/issue")->assertUnprocessable()->json('errors.assignment.0'));
        $this->putJson($url, $this->leg($order, ['starts_at' => '2027-05-20T04:00:00Z']))->assertOk()->assertJsonPath('status', 'entwurf');

        // Nach Mitternacht deutscher Zeit zählt der neue Tag, auch wenn es in UTC noch der alte ist
        $this->putJson($url, $this->leg($order, ['starts_at' => '2027-05-20T04:00:00Z', 'ends_at' => '2027-05-20T22:30:00Z', 'staging_at' => '2027-05-20T04:45:00Z']))
            ->assertOk()->assertJsonPath('date_from', '2027-05-20')->assertJsonPath('date_to', '2027-05-21')->assertJsonPath('status', 'disponiert')->assertJsonPath('missing_text', '');

        $times = ['starts_at' => '2027-05-20T04:00:00Z', 'ends_at' => '2027-05-20T10:00:00Z'];
        foreach ([
            ['ends_at' => '2027-05-20T04:00:00Z'], ['staging_at' => '2027-05-20T03:00:00Z'], ['staging_at' => '2027-05-20T11:00:00Z'],
            ['staging_at' => '2027-05-20T06:00:00Z', 'departure_at' => '2027-05-20T05:00:00Z'],
        ] as $wrong) {
            $this->putJson($url, $this->leg($order, $wrong + $times))->assertUnprocessable()->assertJsonValidationErrors(['assignment']);
        }

        // Wer noch die alten Zeiten vor sich hat, überschreibt nichts
        $this->putJson($url, $this->leg($order, $times) + ['base' => ['starts_at' => null]])->assertUnprocessable()->assertJsonValidationErrors(['conflict']);
        $this->putJson($url, $this->leg($order, $times) + ['base' => ['starts_at' => '2027-05-20T04:00:00.000000Z']])->assertOk();
        $this->postJson("$url/issue")->assertOk();
        $this->putJson($url, $this->leg($order, ['ends_at' => '2027-05-20T11:00:00Z']))->assertUnprocessable();
        $this->putJson($url, $this->leg($order, ['ends_at' => '2027-05-20T11:00:00Z']) + ['reason' => 'Stau'])->assertOk()->assertJsonPath('status', 'ausgegeben');
        $this->assertNotNull($order->fresh()->changed_at);

        // Eine fremde Strecke gehört nicht hierher
        $this->putJson($url, $this->leg($this->order(), $times))->assertUnprocessable()->assertJsonValidationErrors(['assignment']);
    }

    public function test_zustiegsstellen_werden_ersetzt_geordnet_und_nach_dem_ausgeben_nur_mit_begruendung_geaendert(): void
    {
        $order = $this->order(['external_company' => 'Bus Huber GmbH', 'status' => TripOrderStatus::Disponiert]);

        // Leere Zeilen entfallen, die Reihenfolge bleibt, Personenzahl ist Text
        $res = $this->as(Role::Disponent)->putJson("/api/trip-orders/{$order->id}", $this->leg($order, ['boardings' => [
            ['place' => 'Ulm Hbf', 'time' => '06:30', 'passengers' => '5'],
            ['place' => '', 'time' => '', 'passengers' => ''],
            ['place' => 'Neu-Ulm, Bahnhof', 'time' => null, 'passengers' => 'ca. 8 Pers.', 'kind' => 'ausstieg'],
        ]]))->assertOk();
        $this->assertSame(['Ulm Hbf', 'Neu-Ulm, Bahnhof'], array_column($res->json('legs.0.boardings'), 'place'));
        // Ohne Angabe gilt Zustieg
        $this->assertSame(['zustieg', 'ausstieg'], array_column($res->json('legs.0.boardings'), 'kind'));
        $this->as(Role::Disponent)->putJson("/api/trip-orders/{$order->id}", $this->leg($order, ['boardings' => [['place' => 'X', 'kind' => 'umstieg']]]))->assertUnprocessable()->assertJsonValidationErrors(['legs.0.boardings.0.kind']);
        $this->assertSame(['06:30', null], array_column($res->json('legs.0.boardings'), 'time'));
        $this->assertSame(['5', 'ca. 8 Pers.'], array_column($res->json('legs.0.boardings'), 'passengers'));
        $this->as(Role::Buchhaltung)->getJson("/api/trip-orders/{$order->id}")->assertJsonCount(2, 'legs.0.boardings');

        // Ohne den Schlüssel bleiben sie, mit leerer Liste entfallen sie
        $this->as(Role::Disponent)->putJson("/api/trip-orders/{$order->id}", ['driver_note' => 'x'])->assertJsonCount(2, 'legs.0.boardings');

        // Nach dem Ausgeben braucht die Änderung eine Begründung, gleiche Liste nicht
        $this->as(Role::Disponent)->postJson("/api/trip-orders/{$order->id}/issue")->assertOk();
        $this->as(Role::Disponent)->putJson("/api/trip-orders/{$order->id}", $this->leg($order, ['boardings' => []]))->assertUnprocessable()->assertJsonValidationErrors(['assignment']);
        $this->as(Role::Disponent)->putJson("/api/trip-orders/{$order->id}", $this->leg($order, ['boardings' => [
            ['place' => 'Ulm Hbf', 'time' => '06:30', 'passengers' => '5'], ['place' => 'Neu-Ulm, Bahnhof', 'time' => null, 'passengers' => 'ca. 8 Pers.', 'kind' => 'ausstieg'],
        ]]))->assertOk();
        // Nur die Art zu ändern ist eine Änderung und braucht ebenfalls eine Begründung
        $this->as(Role::Disponent)->putJson("/api/trip-orders/{$order->id}", $this->leg($order, ['boardings' => [
            ['place' => 'Ulm Hbf', 'time' => '06:30', 'passengers' => '5'], ['place' => 'Neu-Ulm, Bahnhof', 'time' => null, 'passengers' => 'ca. 8 Pers.', 'kind' => 'zustieg'],
        ]]))->assertUnprocessable()->assertJsonValidationErrors(['assignment']);
        $this->as(Role::Disponent)->putJson("/api/trip-orders/{$order->id}", $this->leg($order, ['boardings' => []]) + ['reason' => 'Gruppe sagt ab'])->assertOk()->assertJsonCount(0, 'legs.0.boardings');
    }

    public function test_ausgabe_zuruecknehmen_behaelt_die_nummer(): void
    {
        $order = $this->order(['external_company' => 'Bus Huber GmbH', 'status' => TripOrderStatus::Disponiert]);
        $url = "/api/trip-orders/{$order->id}";

        $this->as(Role::Disponent)->postJson("$url/revoke", ['reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors(['assignment']);
        $number = $this->as(Role::Disponent)->postJson("$url/issue")->assertOk()->json('number');
        $this->as(Role::Buchhaltung)->postJson("$url/revoke", ['reason' => 'x'])->assertForbidden();
        $this->as(Role::Disponent)->postJson("$url/revoke", ['reason' => '  '])->assertUnprocessable()->assertJsonValidationErrors(['reason']);

        $this->as(Role::Disponent)->postJson("$url/revoke", ['reason' => 'zu früh ausgegeben'])->assertOk()
            ->assertJsonPath('status', 'disponiert')->assertJsonPath('number', $number)->assertJsonPath('issued_at', null);
        $this->assertDatabaseHas('audit_logs', ['event' => 'issue_revoked', 'auditable_id' => $order->id]);
        $this->assertStringContainsString('AUSGABE ZURÜCKGENOMMEN', app(\App\Services\TripOrderPdf::class)->html($order->fresh()));
        // wieder frei änderbar, ohne Begründung
        $this->as(Role::Disponent)->putJson($url, ['external_company' => 'Bus Maier'])->assertOk();

        // erneut ausgeben: dieselbe Nummer, der nächste Auftrag bekommt die folgende
        $this->as(Role::Disponent)->postJson("$url/issue")->assertOk()->assertJsonPath('number', $number)->assertJsonPath('status', 'ausgegeben');
        $this->assertStringNotContainsString('ZURÜCKGENOMMEN', app(\App\Services\TripOrderPdf::class)->html($order->fresh()));
        $next = $this->order(['external_company' => 'Bus Huber GmbH', 'status' => TripOrderStatus::Disponiert]);
        $this->as(Role::Disponent)->postJson("/api/trip-orders/{$next->id}/issue")->assertOk()->assertJsonPath('number', 'FA-'.now()->format('Y').'-00002');

        // mit Nummer nie löschbar
        $this->as(Role::Disponent)->postJson("$url/revoke", ['reason' => 'nochmal'])->assertOk();
        $this->expectException(\LogicException::class);
        $order->fresh()->delete();
    }

    public function test_ausgeben_vergibt_fortlaufende_nummern_und_sperrt_aenderungen(): void
    {
        $vehicle = Vehicle::factory()->create();
        $driver = Driver::factory()->create();
        $first = $this->order(['status' => TripOrderStatus::Disponiert, 'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id]);
        $second = $this->order(['external_company' => 'Bus Huber GmbH', 'status' => TripOrderStatus::Disponiert]);
        $open = $this->order();

        // Nicht disponiert: keine Nummer, keine Lücke
        $this->as(Role::Disponent)->postJson("/api/trip-orders/{$open->id}/issue")->assertUnprocessable()->assertJsonValidationErrors(['assignment']);

        $year = now()->format('Y');
        $this->as(Role::Disponent)->postJson("/api/trip-orders/{$first->id}/issue")->assertOk()
            ->assertJsonPath('number', "FA-$year-00001")->assertJsonPath('status', 'ausgegeben');
        $this->as(Role::Disponent)->postJson("/api/trip-orders/{$second->id}/issue")->assertOk()->assertJsonPath('number', "FA-$year-00002");

        // doppelt ausgeben geht nicht
        $this->as(Role::Disponent)->postJson("/api/trip-orders/{$first->id}/issue")->assertUnprocessable();

        // Änderung an der Zuweisung nur mit Begründung
        $other = Driver::factory()->create();
        $this->as(Role::Disponent)->putJson("/api/trip-orders/{$first->id}", ['driver_id' => $other->id])->assertUnprocessable()->assertJsonValidationErrors(['assignment']);
        $this->as(Role::Disponent)->putJson("/api/trip-orders/{$first->id}", ['driver_id' => $other->id, 'reason' => 'Fahrer krank'])
            ->assertOk()->assertJsonPath('driver.id', $other->id)->assertJsonPath('status', 'ausgegeben');
    }
}
