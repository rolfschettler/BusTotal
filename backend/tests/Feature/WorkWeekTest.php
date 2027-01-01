<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\Document;
use App\Models\Driver;
use App\Models\PricingSetting;
use App\Models\TripOrder;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Eine Arbeitswoche im Busbetrieb mit Störungen, viele Vorgänge zugleich. Geprüft wird vor allem, was eine Vertretung sieht: „Was steht
 * an?“, Belege und Fahrtaufträge müssen dasselbe sagen, und nichts darf aus dem Blick geraten.
 */
class WorkWeekTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    /** @var list<Vehicle> */
    private array $buses;

    /** @var list<Driver> */
    private array $drivers;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
        $this->seed(SettingsSeeder::class);
        PricingSetting::current()->update(['tax_rate' => 19]);
        CompanySetting::current()->update(['name' => 'Busbetrieb', 'street' => 'Weg 1', 'postal_code' => '89073', 'city' => 'Ulm', 'tax_number' => '12/345/67890', 'payment_term_days' => 14]);
        $this->customer = Customer::factory()->create(['company_name' => 'Realschule Mitte', 'street' => 'Schulweg 1', 'postal_code' => '89073', 'city' => 'Ulm', 'einvoice' => false]);
        $this->clock('2027-02-01 10:00');
        $valid = fn (array $deadlines) => array_fill_keys(array_keys($deadlines), '2030-01-01');
        $this->buses = Vehicle::factory()->count(3)->create(['type' => 'reisebus', 'seats' => 51] + $valid(Vehicle::DEADLINES))->all();
        $this->drivers = Driver::factory()->count(3)->create(['license_classes' => ['D', 'DE']] + $valid(Driver::DEADLINES))->all();
        $this->as(Role::Admin);
    }

    private function clock(string $time): void
    {
        $this->travelTo(Carbon::parse($time, 'Europe/Berlin'));
    }

    private function as(Role $role): static
    {
        return $this->actingAs(User::factory()->create(['role' => $role]), 'sanctum');
    }

    /** „Neue Fahrt“ zum Festpreis, schon zugesagt. @return array{journey: string, order: string} */
    private function trip(string $to, string $day, string $price, array $over = []): array
    {
        $made = $this->postJson('/api/new-trip', $over + [
            'pricing' => 'fest', 'customer_id' => $this->customer->id, 'pickup_place' => 'Schulhof', 'destination' => $to, 'date_from' => $day, 'date_to' => $day,
            'one_way' => false, 'abroad' => false, 'vehicle_type' => 'reisebus', 'buses' => 1, 'price' => $price, 'trip_kind' => 'gelegenheit', 'confirmed' => true,
        ])->assertCreated()->json();

        return ['journey' => Document::findOrFail($made['document_id'])->journey_id, 'order' => $made['document_id']];
    }

    /** @return list<TripOrder> nach Bus */
    private function orders(array $trip): array
    {
        return TripOrder::where('journey_id', $trip['journey'])->whereNull('cancelled_at')->orderBy('bus_no')->get()->all();
    }

    private function dispatchOrder(TripOrder $order, int $bus, int $driver): void
    {
        $day = $order->date_from->toDateString();
        $this->putJson("/api/trip-orders/$order->id", [
            'vehicle_id' => $this->buses[$bus]->id, 'driver_id' => $this->drivers[$driver]->id,
            'legs' => [['id' => $order->legs()->sole()->id, 'starts_at' => "{$day}T07:00:00+01:00", 'ends_at' => "{$day}T19:00:00+01:00"]],
        ])->assertOk();
        $this->postJson("/api/trip-orders/$order->id/issue")->assertOk();
    }

    private function report(TripOrder $order, array $over = []): TestResponse
    {
        $legs = array_map(function (array $leg) {
            $leg['times'][0]['km'] = 1000;
            $leg['times'][count($leg['times']) - 1]['km'] = 1500;

            return ['id' => $leg['id'], 'times' => $leg['times']];
        }, $this->getJson("/api/trip-orders/$order->id/report")->assertOk()->json('report.legs'));

        return $this->putJson("/api/trip-orders/$order->id/report", $over + ['legs' => $legs, 'borders' => [], 'extras' => [], 'costs' => []])->assertOk();
    }

    private function billed(string $from, string $type, array $over = []): string
    {
        $id = $this->postJson("/api/documents/$from/convert", ['type' => $type] + $over)->assertCreated()->json('id');
        $this->postJson("/api/documents/$id/finalize")->assertOk();
        $this->putJson("/api/documents/$id/sent", ['sent' => true])->assertOk();

        return $id;
    }

    private function pay(string $document, string $amount, string $kind = 'eingang'): void
    {
        $this->postJson("/api/documents/$document/payments", ['kind' => $kind, 'paid_on' => now('Europe/Berlin')->toDateString(), 'amount' => $amount, 'method' => 'ueberweisung'])->assertSuccessful();
    }

    /** „Was steht an?“ zu einem Ziel. @return list<array{?string, string, ?string}> Bus, Satz, Taste */
    private function work(string $title, string $range = 'woche'): array
    {
        $rows = [];
        $page = 0;
        do {
            $r = $this->getJson("/api/worklist?range=$range&page=".++$page)->assertOk()->json();
            $rows = [...$rows, ...$r['data']];
        } while ($page < $r['last_page']);

        return array_values(array_map(fn ($w) => [$w['bus'] ?? null, $w['text'], $w['action']], array_filter($rows, fn ($w) => str_contains($w['title'], $title))));
    }

    /** Steht die Reise unter Belege in „Zu tun“, und womit? @return list<string>|null */
    private function todo(array $trip): ?array
    {
        return collect($this->getJson('/api/processes?view=zu_tun')->assertOk()->json('data'))->firstWhere('id', $trip['journey'])['attention']['todo'] ?? null;
    }

    public function test_eine_woche_mit_stoerungen(): void
    {
        // ---------- Montag: Anfragen, Einteilen, Anzahlungen ----------
        $today = $this->trip('Weimar', '2027-02-01', '600');
        $hamburg = $this->trip('Hamburg', '2027-02-04', '2400', ['buses' => 2]);
        $salzburg = $this->trip('Salzburg', '2027-02-05', '1500');
        $frankfurt = $this->trip('Frankfurt', '2027-02-06', '890');
        $offer = $this->trip('Trier', '2027-02-05', '700', ['confirmed' => false]);
        $this->postJson("/api/documents/{$offer['order']}/finalize")->assertOk();
        $this->postJson("/api/documents/{$offer['order']}/contacts", ['contacted_on' => '2027-02-01', 'channel' => 'telefon', 'result' => 'offen', 'follow_up_on' => '2027-02-03'])->assertSuccessful();

        // Zwei Busse sind zwei unterscheidbare Zeilen
        $this->assertSame(['Bus 1', 'Bus 2'], array_column($this->work('Hamburg'), 0));
        $this->assertSame([null], array_column($this->work('Salzburg'), 0));

        foreach ([[$today, 0, 0], [$salzburg, 0, 0], [$frankfurt, 1, 1]] as [$trip, $bus, $driver]) {
            $this->dispatchOrder($this->orders($trip)[0], $bus, $driver);
        }
        [$first, $second] = $this->orders($hamburg);
        $this->dispatchOrder($first, 0, 0);
        $this->dispatchOrder($second, 1, 1);
        $this->assertNull($this->todo($hamburg));
        $this->assertNull($this->todo($salzburg));

        $advance = $this->billed($hamburg['order'], 'anzahlung', ['percent' => 30]);
        $this->assertSame('856.80', Document::find($advance)->payable_total);
        $this->pay($advance, '856.80');
        $deposit = $this->billed($frankfurt['order'], 'anzahlung', ['percent' => 30]);
        $this->pay($deposit, '317.73');

        // Der vereinbarte Termin steht dabei, und nachzufassen ist erst dann
        $this->assertSame([[null, 'Angebot gestellt, Antwort steht aus, nachfassen am 03.02.2027', 'Angebot öffnen']], $this->work('Trier'));

        // ---------- Heute gefahren, berechnet und bezahlt: nichts mehr zu tun ----------
        $this->clock('2027-02-01 21:00');
        $order = $this->orders($today)[0];
        // Mehr Personen als Plätze ist ein Hinweis, keine Sperre
        $this->assertStringContainsString('Eingetragen sind 54 Personen', implode(' ', $this->report($order, ['actual_passengers' => '54'])->json('report.warnings')));
        $this->postJson("/api/trip-orders/$order->id/report/complete")->assertOk();
        $paid = $this->billed($today['order'], 'rechnung');
        $this->pay($paid, '714.00');
        $this->assertSame([], $this->work('Weimar'));
        $this->assertNull($this->todo($today));

        // ---------- Dienstag: Fahrer fällt aus, Bus muss in die Werkstatt ----------
        $this->clock('2027-02-02 08:00');
        $this->postJson("/api/drivers/{$this->drivers[1]->id}/absences", ['type' => 'krank', 'start_date' => '2027-02-04', 'end_date' => '2027-02-04'])->assertSuccessful();
        $this->postJson("/api/vehicles/{$this->buses[0]->id}/blocks", ['type' => 'werkstatt', 'start_date' => '2027-02-05', 'end_date' => '2027-02-05'])->assertSuccessful();
        $this->assertSame([[null, 'Umplanen']], array_map(fn ($r) => [$r[0], $r[2]], $this->work('Salzburg')));
        foreach ([$hamburg, $salzburg] as $trip) {
            $this->assertSame(['Fahrt umplanen'], $this->todo($trip));
        }
        // Die Buchhaltung erfährt den Schritt, aber nie den Grund (Personendaten)
        $this->as(Role::Buchhaltung);
        $this->assertStringNotContainsString('krank', strtolower($this->getJson('/api/processes?view=laufende')->getContent().$this->getJson('/api/worklist')->getContent()));
        $this->as(Role::Disponent);

        // Ersatzfahrer: Der Auftrag ist wieder in Ordnung, aber der Fahrer hat den alten Zettel. Das steht überall, bis neu gedruckt ist
        $this->putJson("/api/trip-orders/$second->id", ['driver_id' => $this->drivers[2]->id])->assertOk();
        $changed = 'Nach dem Ausgeben geändert: neu drucken und Fahrer informieren';
        $this->assertContains(['Bus 2', $changed, 'Fahrtauftrag öffnen'], $this->work('Hamburg'));
        $this->assertSame(['Fahrer informieren'], $this->todo($hamburg));
        $this->getJson('/api/trip-orders?step=zu_tun')->assertJsonFragment(['text' => $changed]);
        $board = fn () => collect($this->getJson('/api/trip-orders/board?from=2027-02-01&days=14')->assertOk()->json('trips'))->firstWhere('id', $second->id)['warnings'];
        $this->assertSame(["$changed."], $board());
        // Die Buchhaltung druckt: Das informiert keinen Fahrer
        $this->as(Role::Buchhaltung)->get("/api/trip-orders/$second->id/pdf")->assertOk();
        $this->assertContains(['Bus 2', 'Beim Fahrer, Rückerfassung ab 04.02.2027', 'Fahrtauftrag öffnen'], $this->work('Hamburg'));
        $this->as(Role::Disponent);
        $this->assertSame(['Fahrer informieren'], $this->todo($hamburg));
        $this->get("/api/trip-orders/$second->id/pdf")->assertOk();
        $this->assertNull($this->todo($hamburg));
        $this->assertSame([], $board());

        // ---------- Mittwoch: Absage mit bezahlter Anzahlung ----------
        $this->clock('2027-02-03 09:00');
        $this->assertSame('Nachfassen', $this->work('Trier')[0][2]);
        $this->postJson("/api/journeys/{$frankfurt['journey']}/cancel", ['date' => '2027-02-03', 'reason' => 'Gruppe zu klein'])->assertOk();
        $refund = 'Reise abgesagt: 317,73 € zurückzahlen';
        $this->assertSame([[null, $refund, 'Anzahlungsrechnung öffnen']], $this->work('Frankfurt'));
        $this->as(Role::Buchhaltung);
        $this->assertSame([[null, $refund, 'Rückzahlung erfassen']], $this->work('Frankfurt'));
        $this->assertSame([$refund], $this->todo($frankfurt));
        $this->assertNull(collect($this->getJson('/api/processes?view=laufende')->json('data'))->firstWhere('id', $frankfurt['journey']));
        $this->pay($deposit, '317.73', 'rueckzahlung');
        $this->assertSame([], $this->work('Frankfurt'));
        $this->assertNull($this->todo($frankfurt));

        // ---------- Montag darauf: abrechnen, Rechnung stornieren und neu ----------
        $this->clock('2027-02-08 09:00');
        $this->as(Role::Admin);
        foreach ($this->orders($hamburg) as $o) {
            $this->report($o);
            $this->postJson("/api/trip-orders/$o->id/report/complete")->assertOk();
        }
        $invoice = $this->billed($hamburg['order'], 'rechnung');
        $this->assertSame('1999.20', Document::find($invoice)->payable_total);   // 2.856,00 minus Anzahlung 856,80
        $this->pay($invoice, '1999.20');
        $this->postJson("/api/documents/$invoice/cancel", ['reason' => 'Falscher Empfänger'])->assertCreated();
        $draft = $this->postJson("/api/documents/{$hamburg['order']}/convert", ['type' => 'rechnung'])->assertCreated()->json('id');
        $hint = fn () => $this->getJson("/api/documents/$draft")->assertOk()->json('advance_check.refunds');
        $this->assertSame([['rechnung', '1999.20']], array_map(fn ($r) => [$r['type'], $r['amount']], $hint()));
        $this->assertContains([null, 'Rechnung storniert: 1.999,20 € zurückzahlen', 'Rückzahlung erfassen'], $this->work('Hamburg'));
        $this->pay($invoice, '1999.20', 'rueckzahlung');
        $this->assertSame([], $hint());
    }

    public function test_spaetere_fahrten_zum_umplanen_gehen_nicht_in_der_zahl_unter(): void
    {
        foreach (['Jena', 'Gera'] as $to) {
            $this->dispatchOrder($this->orders($this->trip($to, '2027-02-20', '500'))[0], 0, 0);
        }
        $this->dispatchOrder($this->orders($this->trip('Erfurt', '2027-02-21', '500'))[0], 0, 0);
        $numbers = fn (string $range) => array_values(array_intersect_key($this->getJson("/api/worklist?range=$range")->assertOk()->json(), ['later' => 1, 'later_replan' => 1]));
        $this->assertSame([3, 2], $numbers('woche'));
        $this->assertSame([0, 0], $numbers('monat'));
        $this->assertSame(2, $this->getJson('/api/trip-orders?step=umplanen')->json('total'));
        $this->as(Role::Buchhaltung);
        $this->assertSame([3, 0], $numbers('woche'));
    }

    public function test_auswahl_nennt_abgelaufene_fristen(): void
    {
        $order = $this->orders($this->trip('Jena', '2027-02-20', '500'))[0];
        $this->buses[0]->update(['hu_due_date' => '2027-01-15']);
        $this->buses[1]->update(['hu_due_date' => '2027-02-10']);
        // Auslesen ist Routine: erst überfällig ein Hinweis, nicht schon, weil es bis zur Fahrt wieder fällig wird
        $this->buses[2]->update(['tachograph_read_due_date' => '2027-02-10']);
        $this->drivers[0]->update(['driver_card_due_date' => '2027-01-20']);
        $this->drivers[1]->update(['driver_card_read_due_date' => '2027-01-20']);
        $this->postJson("/api/drivers/{$this->drivers[0]->id}/absences", ['type' => 'urlaub', 'start_date' => '2027-02-20', 'end_date' => '2027-02-21'])->assertSuccessful();

        $found = $this->getJson("/api/trip-orders/availability?from=2027-02-20&except=$order->id")->assertOk()->json();
        $this->assertSame(['state' => 'deadline', 'text' => '', 'deadline' => 'Hauptuntersuchung (HU) ist seit 15.01.2027 abgelaufen.'], $found['vehicles'][$this->buses[0]->id]);
        $this->assertStringContainsString('läuft am 10.02.2027 ab', $found['vehicles'][$this->buses[1]->id]['deadline']);
        $this->assertArrayNotHasKey($this->buses[2]->id, $found['vehicles']);
        // Abwesend geht vor, die Frist steht trotzdem dabei
        $this->assertSame(['absent', 'Fahrerkarte ist seit 20.01.2027 abgelaufen.'], [$found['drivers'][$this->drivers[0]->id]['state'], $found['drivers'][$this->drivers[0]->id]['deadline']]);
        $this->assertSame('deadline', $found['drivers'][$this->drivers[1]->id]['state']);
        $this->assertArrayNotHasKey($this->drivers[2]->id, $found['drivers']);
    }

    public function test_guthaben_nennt_den_betrag(): void
    {
        $jena = $this->trip('Jena', '2027-02-02', '1000');
        $advance = $this->billed($jena['order'], 'anzahlung', ['percent' => 80]);
        $this->pay($advance, '952.00');
        $this->clock('2027-02-03 09:00');
        $draft = $this->postJson("/api/documents/{$jena['order']}/convert", ['type' => 'rechnung'])->assertCreated()->json();
        $line = $draft['lines'][0];
        $this->putJson("/api/documents/{$draft['id']}", ['customer_id' => $this->customer->id, 'service_date_from' => '2027-02-02', 'service_date_to' => '2027-02-02', 'price_mode' => 'fest', 'lines' => [array_merge($line, ['unit_price' => '500'])]])->assertOk();
        $this->dispatchOrder($order = $this->orders($jena)[0], 0, 0);
        $this->report($order);
        $this->postJson("/api/trip-orders/$order->id/report/complete")->assertOk();
        $this->postJson("/api/documents/{$draft['id']}/finalize")->assertOk();
        $this->assertSame('-357.00', Document::find($draft['id'])->payable_total);
        $this->assertSame([[null, 'Guthaben: 357,00 € zurückzahlen', 'Rückzahlung erfassen']], $this->work('Jena'));
        $this->assertSame(['Guthaben: 357,00 € zurückzahlen'], $this->todo($jena));
    }

    public function test_absage_mit_stornokosten_verrechnet_die_anzahlung(): void
    {
        $jena = $this->trip('Jena', '2027-02-10', '1000');
        $advance = $this->billed($jena['order'], 'anzahlung', ['percent' => 30]);
        $this->pay($advance, '357.00');
        $this->postJson("/api/journeys/{$jena['journey']}/cancel", ['date' => '2027-02-01', 'reason' => 'Krankheit'])->assertOk();
        $this->assertCount(1, $this->work('Jena'));
        // Die Rechnung zieht die Anzahlung ab: Der Kunde bekommt nichts mehr zurück
        $this->billed($jena['order'], 'rechnung');
        $this->assertSame([], $this->work('Jena'));
        $this->assertNull($this->todo($jena));
    }
}
