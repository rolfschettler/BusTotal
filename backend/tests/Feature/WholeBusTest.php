<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Customer;
use App\Models\Document;
use App\Models\Driver;
use App\Models\TripOrder;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesTripOrders;
use Tests\TestCase;

/** Der Bus bleibt am Ziel: Bus und Fahrer gelten für alle Fahrten des Einsatzes, „alles oder nichts“. */
class WholeBusTest extends TestCase
{
    use MakesTripOrders, RefreshDatabase;

    private Vehicle $bus;

    private Driver $driver;

    private TripOrder $home;

    private TripOrder $excursion;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
        $this->seed(SettingsSeeder::class);
        $this->travelTo(Carbon::parse('2027-02-01 10:00', 'Europe/Berlin'));
        $this->actingAs(User::factory()->create(['role' => Role::Admin]), 'sanctum');
        [$this->bus, $this->driver] = [Vehicle::factory()->create(['seats' => 50]), Driver::factory()->create(['license_classes' => ['D']])];

        // Hin- und Rückfahrt vom 10. bis 13., Ausflug mit demselben Bus am 11.
        $id = $this->postJson('/api/journeys', ['title' => 'Skilager', 'customer_id' => Customer::factory()->create()->id])->assertCreated()->json('id');
        $ride = ['abroad' => false, 'pricing' => 'fest', 'price' => 500];
        $this->postJson("/api/journeys/$id/rides", $ride + ['way' => 'hin_rueck', 'pickup_place' => 'Ulm', 'destination' => 'Oberstdorf', 'date_from' => '2027-02-10', 'date_to' => '2027-02-13',
            'bus_numbers' => [], 'new_buses' => 1, 'vehicle_type' => 'reisebus'])->assertSuccessful();
        $this->postJson("/api/journeys/$id/rides", $ride + ['way' => 'vor_ort', 'pickup_place' => 'Oberstdorf', 'destination' => 'Kempten', 'date_from' => '2027-02-11', 'date_to' => '2027-02-11',
            'bus_numbers' => [1], 'new_buses' => 0, 'vehicle_type' => null])->assertSuccessful();
        $this->postJson("/api/journeys/$id/quote", ['type' => 'auftragsbestaetigung'])->assertSuccessful();
        $this->postJson('/api/documents/'.Document::where('journey_id', $id)->sole()->id.'/finalize')->assertOk();
        [$this->home, $this->excursion] = TripOrder::where('journey_id', $id)->get()->sortBy('date_from')->values()->all();
        $this->assertTrue($this->excursion->instruction_only);
    }

    private function crew(): array
    {
        return ['vehicle_id' => $this->bus->id, 'driver_id' => $this->driver->id];
    }

    /** @return list<?string> */
    private function buses(TripOrder ...$orders): array
    {
        return array_map(fn (TripOrder $o) => $o->fresh()->vehicle_id, $orders);
    }

    private function codes(TripOrder $order): array
    {
        return array_values(array_intersect(array_column($this->getJson("/api/trip-orders/{$order->id}")->json('warnings'), 'code'), ['other_bus', 'other_driver']));
    }

    public function test_ein_wechsel_gilt_immer_fuer_alle_fahrten(): void
    {
        // Schon das erste Einteilen, egal an welcher Fahrt
        $this->putJson("/api/trip-orders/{$this->excursion->id}", $this->crew())->assertOk()->assertJsonPath('stay', ['count' => 2, 'issued' => []]);
        $this->assertSame([$this->bus->id, $this->bus->id], $this->buses($this->home, $this->excursion));
        $this->assertSame($this->driver->id, $this->home->fresh()->driver_id);

        // Ein ausgegebener Auftrag merkt sich die Änderung, die Oberfläche kennt ihn vorher
        $this->excursion->fresh()->forceFill(['status' => 'ausgegeben', 'number' => 'FA-2027-0001'])->save();
        $this->getJson("/api/trip-orders/{$this->home->id}")->assertJsonPath('stay.issued', [$this->excursion->title]);
        [$bus, $second] = [Vehicle::factory()->create(['seats' => 50]), Driver::factory()->create(['license_classes' => ['D']])];
        $this->putJson("/api/trip-orders/{$this->home->id}", ['vehicle_id' => $bus->id, 'driver2_id' => $second->id])->assertOk();
        $now = $this->excursion->fresh();
        $this->assertSame([$bus->id, $this->driver->id, $second->id, true], [$now->vehicle_id, $now->driver_id, $now->driver2_id, $now->changed_at !== null]);

        // Andere Angaben bleiben bei ihrer Fahrt, Austragen gilt für alle
        $this->putJson("/api/trip-orders/{$this->home->id}", ['passengers' => '44'])->assertOk();
        $this->assertNull($this->excursion->fresh()->passengers);
        $this->putJson("/api/trip-orders/{$this->home->id}", ['vehicle_id' => null, 'external_company' => 'Huber'])->assertOk();
        $this->assertSame([null, 'Huber'], array_values($this->excursion->fresh()->only(['vehicle_id', 'external_company'])));
        $this->putJson("/api/trip-orders/{$this->home->id}", ['driver_id' => null, 'driver2_id' => null])->assertOk();
        $this->assertNull($this->excursion->fresh()->driver_id);

        // Rückerfasst: bleibt, wie er ist, der Hinweis steht dann an beiden
        $this->excursion->fresh()->forceFill(['status' => 'erledigt'])->save();
        $this->putJson("/api/trip-orders/{$this->home->id}", $this->crew() + ['external_company' => null])->assertOk()->assertJsonPath('stay', null);
        $this->assertSame('Huber', $this->excursion->fresh()->external_company);
        $this->assertSame(['other_bus'], $this->codes($this->home));
    }

    public function test_getrennte_hin_und_rueckfahrt(): void
    {
        // Hinfahrt am 10., Ausflug am 11., Rückfahrt am 20.: Der Bus bleibt die ganze Zeit am Ziel
        $this->excursion->forceFill(['instruction_only' => false])->save();
        $this->home->forceFill(['date_to' => '2027-02-10'])->save();
        $this->home->legs()->update(['date_to' => '2027-02-10', 'to_depot' => false]);
        $back = $this->home->replicate()->forceFill(['title' => 'Rückfahrt', 'date_from' => '2027-02-20', 'date_to' => '2027-02-20']);
        $back->save();
        $back->legs()->save($this->home->legs()->first()->replicate()->forceFill(['date_from' => '2027-02-20', 'date_to' => '2027-02-20', 'from_depot' => false, 'to_depot' => true]));
        $this->putJson("/api/trip-orders/{$back->id}", $this->crew())->assertOk()->assertJsonPath('stay.count', 3);
        $this->assertSame(array_fill(0, 3, $this->bus->id), $this->buses($this->home, $this->excursion, $back));

        // Kommt der Bus zwischendurch heim, ist die Rückfahrt ein eigener Einsatz
        $this->home->legs()->update(['to_depot' => true]);
        $back->legs()->update(['from_depot' => true]);
        $other = Vehicle::factory()->create(['seats' => 50]);
        $this->putJson("/api/trip-orders/{$back->id}", ['vehicle_id' => $other->id])->assertOk()->assertJsonPath('stay', null);
        $this->assertSame([$this->bus->id, $other->id], $this->buses($this->home, $back));
        $this->assertSame([], $this->codes($back));
    }

    /** Hinfahrt am 10. bis 12 Uhr, Rückfahrt am 20. ab 8 Uhr: Dazwischen stehen Bus und Fahrer am Ziel. */
    private function wayBack(): TripOrder
    {
        $times = fn (string $day, string $from, string $to) => ['date_from' => $day, 'date_to' => $day, 'starts_at' => Carbon::parse("$day $from", 'Europe/Berlin')->utc(), 'ends_at' => Carbon::parse("$day $to", 'Europe/Berlin')->utc()];
        $this->excursion->delete();
        $this->home->forceFill($hin = $times('2027-02-10', '08:00', '12:00'))->save();
        $this->home->legs()->update($hin + ['to_depot' => false]);
        $back = $this->home->replicate()->forceFill(['title' => 'Rückfahrt'] + $rueck = $times('2027-02-20', '08:00', '12:00'));
        $back->save();
        $back->legs()->save($this->home->legs()->first()->replicate()->forceFill($rueck + ['from_depot' => false, 'to_depot' => true]));
        $this->putJson("/api/trip-orders/{$back->id}", $this->crew())->assertOk();

        return $back;
    }

    public function test_an_den_tagen_dazwischen_sind_bus_und_fahrer_belegt(): void
    {
        $back = $this->wayBack();
        $state = fn (string $day, string $query = '') => $this->getJson("/api/trip-orders/availability?from=$day&to=$day$query")->assertOk()->json();
        foreach (['2027-02-11', '2027-02-15', '2027-02-19'] as $day) {
            $found = $state($day);
            $this->assertSame(['busy', 'busy'], [$found['vehicles'][$this->bus->id]['state'], $found['drivers'][$this->driver->id]['state']], $day);
        }
        $this->assertStringContainsString('danach unterwegs bis 20.02.2027', $state('2027-02-15')['vehicles'][$this->bus->id]['text']);
        $this->assertArrayNotHasKey($this->bus->id, $state('2027-02-22')['vehicles']);
        $this->assertArrayNotHasKey($this->bus->id, $state('2027-02-08')['vehicles']);

        // Andersherum: Wer in der Zeit dazwischen anderswo fährt oder gesperrt ist, ist für den ganzen Einsatz nicht frei
        [$busy, $blocked] = Vehicle::factory()->count(2)->create(['seats' => 50])->all();
        $blocked->blocks()->create(['type' => 'werkstatt', 'start_date' => '2027-02-16', 'end_date' => '2027-02-16']);
        $other = $this->home->replicate()->forceFill(['title' => 'Messe', 'journey_id' => null, 'vehicle_id' => $busy->id, 'driver_id' => Driver::factory()->create()->id, 'date_from' => '2027-02-14', 'date_to' => '2027-02-14',
            'starts_at' => '2027-02-14 08:00:00', 'ends_at' => '2027-02-14 10:00:00']);
        $other->save();
        $found = $state('2027-02-20', "&except={$back->id}")['vehicles'];
        $this->assertSame(['busy', 'blocked'], [$found[$busy->id]['state'], $found[$blocked->id]['state']]);

        // Trotzdem eingeteilt: Beide Fahrten melden es, auch auf der Plantafel und beim nächsten Schritt
        $other->forceFill(['vehicle_id' => $this->bus->id])->save();
        $codes = fn (TripOrder $o) => array_column($this->getJson("/api/trip-orders/{$o->id}")->json('warnings'), 'code');
        $this->assertContains('vehicle_busy', $codes($other));
        $this->assertContains('vehicle_busy', $codes($this->home));
        $this->assertNotContains('vehicle_busy', $codes($back));
        $step = fn (TripOrder $o) => collect($this->getJson('/api/trip-orders?step=umplanen')->assertOk()->json('data'))->contains('id', $o->id);
        $this->assertSame([true, true, false], [$step($other), $step($this->home), $step($back)]);

        // Die Hinfahrt ist vorbei, der Bus steht noch am Ziel
        $this->travelTo(Carbon::parse('2027-02-12 10:00', 'Europe/Berlin'));
        $this->assertSame([true, false], [$step($other), $step($this->home)]);
    }

    /** Abnahme: Hinfahrt am 10., Wartezeit, Rückfahrt am 20., dazu je Fall etwas, das sich mit Bus oder Fahrer überschneidet */
    public function test_plantafel_auswahl_liste_und_fahrtauftrag_sagen_dasselbe(): void
    {
        $back = $this->wayBack();
        $hard = fn (array $list) => collect($list)->whereIn('state', ['busy', 'absent', 'blocked'])->isNotEmpty();
        $same = function (array $expected, string $case, ?string $kind = null) use ($back, $hard) {
            $expected = collect($expected)->sort()->values()->all();
            // Im Betrieb beginnt jede Anfrage neu, im Test merkt sich der Controller sonst die Prüfung der vorigen
            collect(app('router')->getRoutes()->getRoutes())->each->flushController();
            $ids = fn ($list) => collect($list)->pluck('id')->sort()->values()->all();
            $board = $this->getJson('/api/trip-orders/board?from=2027-02-08&days=20')->assertOk()->json('trips');
            $this->assertSame($expected, $ids(collect($board)->filter(fn (array $t) => $hard($t['conflicts']))), "Plantafel: $case");
            $this->assertSame($expected, $ids($this->getJson('/api/trip-orders?step=umplanen')->assertOk()->json('data')), "Liste: $case");
            $open = collect($board)->map(fn (array $t) => $this->getJson("/api/trip-orders/{$t['id']}")->assertOk()->json());
            $this->assertSame($expected, $ids($open->filter(fn (array $o) => $hard($o['warnings']))), "Fahrtauftrag: $case");
            $this->assertSame($expected, $ids($open->filter(fn (array $o) => $o['next_step']['step'] === 'umplanen')), "Nächster Schritt: $case");
            // Die Auswahl prüft den ganzen Einsatz, egal welche der beiden Fahrten offen ist
            foreach ([$this->home, $back] as $trip) {
                $day = $trip->fresh()->date_from->toDateString();
                $found = $this->getJson("/api/trip-orders/availability?from=$day&to=$day&except={$trip->id}")->assertOk()->json();
                $taken = ['vehicles' => $found['vehicles'][$this->bus->id] ?? null, 'drivers' => $found['drivers'][$this->driver->id] ?? null];
                $this->assertSame($kind === null ? [] : [$kind], array_keys(array_filter($taken)), "Auswahl: $case");
            }
        };
        $same([], 'nichts überschneidet sich');

        foreach (['2027-02-10' => $this->home, '2027-02-15' => $this->home, '2027-02-20' => $back] as $day => $hit) {
            foreach (['vehicle_id' => 'vehicles', 'driver_id' => 'drivers'] as $field => $kind) {
                $other = $this->home->fresh()->replicate()->forceFill(['title' => 'Messe', 'journey_id' => null, 'vehicle_id' => Vehicle::factory()->create(['seats' => 50])->id,
                    'driver_id' => Driver::factory()->create(['license_classes' => ['D']])->id, 'date_from' => $day, 'date_to' => $day, 'starts_at' => "$day 08:00:00", 'ends_at' => "$day 10:00:00"]);
                $other->forceFill([$field => $field === 'vehicle_id' ? $this->bus->id : $this->driver->id])->save();
                $same([$hit->id, $other->id], "andere Fahrt am $day, $field", $kind);
                $other->delete();
            }
            $block = $this->bus->blocks()->create(['type' => 'werkstatt', 'start_date' => $day, 'end_date' => $day]);
            $same([$hit->id], "Werkstatt am $day", 'vehicles');
            $block->delete();
            $absence = $this->driver->absences()->create(['type' => 'urlaub', 'start_date' => $day, 'end_date' => $day]);
            $same([$hit->id], "Urlaub am $day", 'drivers');
            $absence->delete();
        }
        $same([], 'alles wieder frei');
    }

    public function test_plantafel_zeigt_den_wartenden_bus_auch_ohne_die_hinfahrt_im_bild(): void
    {
        $this->wayBack();
        $trips = fn (string $from, int $days) => $this->getJson("/api/trip-orders/board?from=$from&days=$days")->assertOk()->json('trips');
        $this->assertSame([['date' => '2027-02-20', 'time' => '08:00'], null], array_column($trips('2027-02-08', 20), 'waits'));
        $this->assertSame([$this->home->id], array_column($trips('2027-02-14', 3), 'id'));
        $this->assertSame([], $trips('2027-02-22', 3));

        // Kommt der Bus zwischendurch heim, wartet er nicht
        $this->home->legs()->update(['to_depot' => true]);
        $this->assertSame([], $trips('2027-02-14', 3));
    }

    /** @return list<string> Texte des Hinweises zu den Uhrzeiten */
    private function timeClashes(TripOrder $order): array
    {
        return collect($this->getJson("/api/trip-orders/{$order->id}")->assertOk()->json('warnings'))->where('code', 'trip_times')->pluck('text')->values()->all();
    }

    /** Direkt gesetzt: Über die Oberfläche dürfen die vereinbarten Tage nur um einen Tag abweichen */
    private function times(TripOrder $order, array $moments): void
    {
        $at = array_map(fn (string $m) => Carbon::parse("2027-02-$m", 'Europe/Berlin')->utc(), $moments);
        $days = ['date_from' => '2027-02-'.substr($moments['starts_at'], 0, 2), 'date_to' => '2027-02-'.substr($moments['ends_at'], 0, 2)];
        $order->legs()->first()->forceFill($at + $days)->save();
        $order->fresh()->syncSpan()->save();
    }

    public function test_ausflug_muss_zwischen_ankunft_und_rueckfahrt_liegen(): void
    {
        $this->putJson("/api/trip-orders/{$this->home->id}", $this->crew())->assertOk();
        $this->times($this->home, ['starts_at' => '10 08:00', 'ends_at' => '13 18:00']);
        $this->times($this->excursion, ['starts_at' => '11 09:00', 'ends_at' => '11 15:00']);
        $this->assertSame([[], []], [$this->timeClashes($this->home), $this->timeClashes($this->excursion)]);

        // Ankunft und Abfahrt am Ziel sind freiwillig: Ohne sie zählen Abfahrt und Rückkehr am Betriebshof
        $this->times($this->excursion, ['starts_at' => '10 07:00', 'ends_at' => '10 15:00']);
        $this->assertStringContainsString('beginnt am 10.02. um 07:00 Uhr, der Bus fährt aber erst am 10.02. um 08:00 Uhr am Betriebshof ab. Bitte die Uhrzeiten berichtigen.', $this->timeClashes($this->excursion)[0]);
        $this->times($this->excursion, ['starts_at' => '10 11:00', 'ends_at' => '10 15:00']);
        $this->assertSame([], $this->timeClashes($this->excursion));
        $this->times($this->home, ['starts_at' => '10 08:00', 'arrival_at' => '10 12:00', 'return_at' => '13 14:00', 'ends_at' => '13 18:00']);
        $this->assertStringContainsString('der Bus kommt aber erst am 10.02. um 12:00 Uhr am Ziel an.', $this->timeClashes($this->excursion)[0]);
        $this->assertSame($this->timeClashes($this->home), $this->timeClashes($this->excursion));
        $this->times($this->excursion, ['starts_at' => '13 09:00', 'ends_at' => '13 16:00']);
        $this->assertStringContainsString('endet am 13.02. um 16:00 Uhr, die Rückfahrt beginnt aber schon am 13.02. um 14:00 Uhr.', $this->timeClashes($this->home)[0]);

        // Auf der Plantafel sind beide Balken rot; rückerfasst bleibt es still
        $conflicts = fn () => array_map(fn (array $t) => array_column($t['conflicts'], 'state'), $this->getJson('/api/trip-orders/board?from=2027-02-08&days=7')->assertOk()->json('trips'));
        $this->assertSame([['busy'], ['busy']], $conflicts());
        TripOrder::query()->update(['status' => 'disponiert']);
        $this->getJson("/api/trip-orders/{$this->excursion->id}")->assertJsonPath('next_step.step', 'ausgeben')->assertJsonPath('next_step.text', 'Vorher die Uhrzeiten berichtigen: Sie passen nicht zu den anderen Fahrten der Reise');
        $this->home->fresh()->forceFill(['status' => 'erledigt'])->save();
        $this->assertSame([], $this->timeClashes($this->home));

        // Ohne Bus: Hinweis ja, aber keine Zeile, in der etwas rot werden könnte
        TripOrder::query()->update(['status' => 'entwurf', 'vehicle_id' => null]);
        $this->assertCount(1, $this->timeClashes($this->excursion));
        $this->assertSame([[], []], $conflicts());
    }

    public function test_getrennte_fahrten_und_zwei_ausfluege_zugleich(): void
    {
        $twin = $this->excursion->replicate()->forceFill(['title' => 'Zweiter Ausflug']);
        $twin->save();
        $twin->legs()->save($this->excursion->legs()->first()->replicate()->forceFill(['title' => 'Zweiter Ausflug']));
        $this->times($this->excursion, ['starts_at' => '11 09:00', 'ends_at' => '11 15:00']);
        $this->times($twin, ['starts_at' => '11 13:00', 'ends_at' => '11 18:00']);
        $this->assertStringContainsString('überschneiden sich: 11.02. 09:00 bis 15:00 Uhr und 11.02. 13:00 bis 18:00 Uhr.', $this->timeClashes($this->excursion)[0]);
        $this->times($twin, ['starts_at' => '11 15:00', 'ends_at' => '11 18:00']);
        $this->assertSame([], $this->timeClashes($twin));
        $twin->delete();

        // Hinfahrt und Rückfahrt als eigene Fahrten
        $this->home->legs()->update(['to_depot' => false, 'date_to' => '2027-02-10']);
        $this->times($this->home, ['starts_at' => '10 08:00', 'ends_at' => '10 12:00']);
        $back = $this->home->fresh()->replicate()->forceFill(['title' => 'Rückfahrt']);
        $back->save();
        $back->legs()->save($this->home->legs()->first()->replicate()->forceFill(['title' => 'Rückfahrt', 'from_depot' => false, 'to_depot' => true]));
        $this->times($back, ['starts_at' => '13 14:00', 'ends_at' => '13 18:00']);
        foreach (['10 07:00' => '10 09:00', '13 10:00' => '13 15:00'] as $from => $to) {
            $this->times($this->excursion, ['starts_at' => $from, 'ends_at' => $to]);
            // Auch mit falscher Uhrzeit gehören alle drei zusammen
            $this->getJson("/api/trip-orders/{$this->excursion->id}")->assertJsonPath('stay.count', 3);
            $this->assertCount(1, $this->timeClashes($this->excursion));
        }
        $this->assertSame([[], 1], [$this->timeClashes($this->home), count($this->timeClashes($back))]);
    }

    public function test_frei_ist_nur_wer_bei_allen_fahrten_frei_ist(): void
    {
        // Werkstatt am letzten Tag der Hin- und Rückfahrt: Auch für den Ausflug am 11. ist der Bus nicht frei
        $this->bus->blocks()->create(['type' => 'werkstatt', 'start_date' => '2027-02-13', 'end_date' => '2027-02-13']);
        $url = '/api/trip-orders/availability?from=2027-02-11&to=2027-02-11';
        $this->assertSame('blocked', $this->getJson("$url&except={$this->excursion->id}")->assertOk()->json("vehicles.{$this->bus->id}.state"));
        $this->assertNull($this->getJson($url)->json("vehicles.{$this->bus->id}"));
    }

    public function test_frueher_verschieden_eingeteilt_faellt_auf_und_die_naechste_auswahl_gleicht_an(): void
    {
        [$bus, $second] = [Vehicle::factory()->create(['seats' => 50]), Driver::factory()->create(['license_classes' => ['D']])];
        $this->home->forceFill($this->crew())->save();
        $this->excursion->forceFill(['vehicle_id' => $bus->id, 'driver_id' => $second->id])->save();
        $this->assertSame([['other_bus', 'other_driver'], ['other_bus', 'other_driver']], [$this->codes($this->home), $this->codes($this->excursion)]);
        $board = $this->getJson('/api/trip-orders/board?from=2027-02-08&days=7')->assertOk()->json('trips');
        $this->assertSame([2, 2], array_column(array_column($board, 'stay'), 'count'));
        $this->assertStringContainsString('mit einem anderen Bus eingeteilt', implode(' ', $board[0]['warnings']));
        // Andere Angaben gleichen nichts von selbst an
        $this->putJson("/api/trip-orders/{$this->home->id}", ['notes' => 'x'])->assertOk();
        $this->assertSame([$this->bus->id, $bus->id], $this->buses($this->home, $this->excursion));

        $third = Vehicle::factory()->create(['seats' => 50]);
        $this->putJson("/api/trip-orders/{$this->home->id}", ['vehicle_id' => $third->id])->assertOk();
        $this->assertSame([[], []], [$this->codes($this->home), $this->codes($this->excursion)]);

        // War hier noch kein Fahrer eingetragen, geht der der anderen Fahrt beim Buswechsel nicht verloren
        $this->home->fresh()->forceFill(['driver_id' => null])->save();
        $this->putJson("/api/trip-orders/{$this->home->id}", ['vehicle_id' => $bus->id])->assertOk();
        $this->assertSame([$this->driver->id, $this->driver->id], [$this->home->fresh()->driver_id, $this->excursion->fresh()->driver_id]);
    }
}
