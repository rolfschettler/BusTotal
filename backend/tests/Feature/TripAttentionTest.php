<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Customer;
use App\Models\Document;
use App\Models\DocumentPayment;
use App\Models\Driver;
use App\Models\TripOrder;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesTripOrders;
use Tests\TestCase;

/** „Nächster Schritt“ je Fahrtauftrag: Liste, Ansicht „Zu tun“ und Zähler der Startseite. */
class TripAttentionTest extends TestCase
{
    use MakesTripOrders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SettingsSeeder::class);
        Carbon::setTestNow('2027-05-10 10:00:00');
    }

    private function as(Role $role): static
    {
        return $this->actingAs(User::factory()->create(['role' => $role]), 'sanctum');
    }

    private function order(string $title, array $over = []): TripOrder
    {
        return $this->makeTripOrder($over + ['title' => $title, 'vehicle_type' => null, 'bus_no' => 1, 'date_from' => '2027-05-20', 'date_to' => '2027-05-20']);
    }

    /** Eingeteilt mit eigenem Bus und Fahrer, 08:00 bis 12:00 Uhr UTC am Tag */
    private function planned(string $title, string $day, array $over = []): TripOrder
    {
        return $this->order($title, array_merge([
            'status' => 'disponiert', 'vehicle_id' => Vehicle::factory()->create()->id, 'driver_id' => Driver::factory()->create()->id,
            'date_from' => $day, 'date_to' => $day, 'starts_at' => "$day 08:00:00", 'ends_at' => "$day 12:00:00",
        ], $over));
    }

    /** @return array<string, ?string> Titel => Schritt */
    private function steps(string $query = ''): array
    {
        return collect($this->getJson("/api/trip-orders?$query")->assertOk()->json('data'))->mapWithKeys(fn ($o) => [$o['title'] => $o['next_step']['step'] ?? null])->all();
    }

    public function test_jede_offene_fahrt_hat_genau_einen_naechsten_schritt(): void
    {
        $this->as(Role::Disponent);
        $regular = ['unit_price' => '180.00', 'customer_id' => Customer::factory()->create()->id];
        $this->order('ohne Datum', ['date_from' => null, 'date_to' => null]);
        $this->order('neu');
        $this->planned('Bus entzogen', '2027-05-21', ['status' => 'ausgegeben', 'vehicle_id' => null]);
        $this->planned('eingeteilt', '2027-05-22');
        $this->planned('ohne Uhrzeit', '2027-05-23', ['status' => 'entwurf', 'starts_at' => null, 'ends_at' => null]);
        $this->planned('beim Fahrer', '2027-05-24', ['status' => 'ausgegeben']);
        $this->order('fremd', ['status' => 'disponiert', 'external_company' => 'Huber']);
        $this->planned('gefahren', '2027-05-09', ['status' => 'ausgegeben']);
        $this->planned('heute', '2027-05-10', ['status' => 'ausgegeben']);
        $this->planned('Werksfahrt gefahren', '2027-05-08', $regular);
        $this->planned('Werksfahrt kommt', '2027-05-25', $regular);
        $this->planned('erledigt', '2027-05-07', ['status' => 'erledigt']);
        $this->planned('abgesagt', '2027-05-26', ['cancelled_at' => now()]);
        $this->planned('berechnet', '2027-05-06', ['billing_status' => 'abgerechnet', 'billing_document_id' => $this->invoice('0.00')->id] + $regular);

        $expected = [
            'ohne Datum' => 'einteilen', 'neu' => 'einteilen', 'Bus entzogen' => 'einteilen', 'eingeteilt' => 'ausgeben', 'ohne Uhrzeit' => 'einteilen',
            'beim Fahrer' => 'abwarten', 'fremd' => 'ausgeben', 'gefahren' => 'erfassen', 'heute' => 'abwarten', 'Werksfahrt gefahren' => 'abrechnen',
            'Werksfahrt kommt' => 'ausgeben', 'erledigt' => 'berechnen', 'abgesagt' => null, 'berechnet' => null,
        ];
        $this->assertEqualsCanonicalizing($expected, $this->steps());
        foreach ($expected as $title => $step) {
            $this->assertSame($step, $this->steps()[$title], $title);
        }

        // „Laufende“: jede Fahrt, bis die Rechnung bezahlt oder die Fahrt abgesagt ist. Ausgeben allein lässt sie nicht verschwinden.
        $this->assertEqualsCanonicalizing(array_keys(array_filter($expected)), array_keys($this->steps('step=laufend')));
        $texts = collect($this->getJson('/api/trip-orders?step=abwarten')->json('data'))->pluck('next_step', 'title');
        $this->assertEquals(['step' => 'abwarten', 'label' => null, 'text' => 'Beim Fahrer, Rückerfassung ab 24.05.2027', 'soon' => false, 'report_from' => '2027-05-24', 'report_open' => false], $texts['beim Fahrer']);
        $this->assertTrue($texts['heute']['report_open']);
        $this->assertStringStartsWith('Unterwegs', $texts['heute']['text']);

        // „Zu tun“ zeigt die Fahrten, bei denen jetzt etwas zu tun ist, die nächste Fahrt zuerst, vergangene am Ende
        $todo = $this->steps('step=zu_tun');
        $this->assertEqualsCanonicalizing(array_keys(array_filter($expected, fn ($s) => $s !== null && $s !== 'abwarten')), array_keys($todo));
        $this->assertNotContains(array_key_first($todo), ['erledigt', 'gefahren', 'ohne Datum']);
        $this->assertContains(array_key_last($todo), ['erledigt', 'gefahren', 'Werksfahrt gefahren']);
        $this->assertSame(['gefahren'], array_keys($this->steps('step=erfassen')));
    }

    public function test_sagt_warum_und_wie_dringend(): void
    {
        $this->as(Role::Disponent);
        $this->order('neu', ['date_from' => '2027-05-17', 'date_to' => '2027-05-17']);
        $this->planned('HU', '2027-05-18', ['vehicle_id' => Vehicle::factory()->create(['hu_due_date' => '2027-01-01'])->id]);
        $this->planned('Zeiten', '2027-05-19', ['status' => 'entwurf', 'starts_at' => null, 'ends_at' => null]);

        $rows = collect($this->getJson('/api/trip-orders?step=zu_tun')->json('data'))->keyBy('title');
        $this->assertSame(['step' => 'einteilen', 'label' => 'Uhrzeiten eintragen', 'text' => 'Noch einzutragen: Uhrzeiten (Abfahrt Betriebshof, Rückkehr Betriebshof)', 'soon' => true], $rows['neu']['next_step']);
        $this->assertStringStartsWith('Vorher ', $rows['HU']['next_step']['text']);
        $this->assertFalse($rows['HU']['next_step']['soon']);
        $this->assertSame('Uhrzeiten eintragen', $rows['Zeiten']['next_step']['label']);
        $this->assertArrayNotHasKey('step', $rows['neu']);
    }

    public function test_doppelt_verplant_und_abwesend_muss_umgeplant_werden(): void
    {
        $this->as(Role::Disponent);
        $bus = Vehicle::factory()->create()->id;
        $driver = Driver::factory()->create();
        $this->planned('A', '2027-05-20', ['vehicle_id' => $bus, 'status' => 'ausgegeben']);
        $this->planned('B', '2027-05-20', ['vehicle_id' => $bus, 'starts_at' => '2027-05-20 11:00:00', 'ends_at' => '2027-05-20 15:00:00']);
        $this->planned('danach', '2027-05-20', ['vehicle_id' => $bus, 'starts_at' => '2027-05-20 16:00:00', 'ends_at' => '2027-05-20 18:00:00']);
        // Fahrer 2 im Urlaub, einmal auf einer mehrtägigen Fahrt
        $this->planned('Urlaub', '2027-06-01', ['driver2_id' => $driver->id, 'date_to' => '2027-06-03', 'ends_at' => '2027-06-03 12:00:00']);
        $driver->absences()->create(['type' => 'krank', 'start_date' => '2027-06-03', 'end_date' => '2027-06-04']);

        $this->assertSame(['A' => 'umplanen', 'B' => 'umplanen', 'danach' => 'ausgeben', 'Urlaub' => 'umplanen'], $this->steps('step=zu_tun'));
        $rows = collect($this->getJson('/api/trip-orders?step=umplanen')->json('data'))->keyBy('title');
        $this->assertStringContainsString('ist schon eingesetzt: B am', $rows['A']['next_step']['text']);
        $this->assertStringContainsString('ist abwesend', $rows['Urlaub']['next_step']['text']);
    }

    private function invoice(string $amount, array $over = []): Document
    {
        static $n = 0;
        $doc = new Document;
        $doc->forceFill(array_merge(['type' => 'rechnung', 'status' => 'festgeschrieben', 'number' => 'RE-T-'.++$n, 'payable_total' => $amount, 'gross_total' => $amount, 'due_date' => '2027-05-24'], $over))->save();

        return $doc;
    }

    private function pay(Document $doc, string $amount): void
    {
        DocumentPayment::create(['document_id' => $doc->id, 'kind' => 'eingang', 'paid_on' => '2027-05-10', 'amount' => $amount, 'method' => 'ueberweisung']);
    }

    /** @return array<string, mixed>|null */
    private function next(TripOrder $order): ?array
    {
        return collect($this->getJson('/api/trip-orders')->assertOk()->json('data'))->firstWhere('id', $order->id)['next_step'];
    }

    public function test_regelmaessige_fahrt_bleibt_bis_die_rechnung_bezahlt_ist(): void
    {
        $this->as(Role::Admin);
        $doc = $this->invoice('180.00', ['status' => 'entwurf', 'number' => null]);
        $trip = $this->planned('Werk', '2027-05-08', ['unit_price' => '180.00', 'billing_document_id' => $doc->id]);
        $this->assertSame(['berechnen', 'Rechnung öffnen', $doc->id], [$this->next($trip)['step'], $this->next($trip)['label'], $this->next($trip)['document_id']]);

        DB::table('documents')->where('id', $doc->id)->update(['status' => 'festgeschrieben', 'number' => 'RE-9']);
        DB::table('trip_orders')->where('id', $trip->id)->update(['billing_status' => 'abgerechnet']);
        // Erst muss sie zum Kunden: Das ist zu tun, nicht abzuwarten
        $this->assertSame(['berechnen', 'Rechnung öffnen', 'RE-9 ist noch nicht verschickt'], [$this->next($trip)['step'], $this->next($trip)['label'], $this->next($trip)['text']]);
        $this->assertSame(['Werk' => 'berechnen'], $this->steps('step=zu_tun'));
        $this->putJson("/api/documents/$doc->id/sent", ['sent' => true])->assertOk();
        $this->assertSame('RE-9 noch nicht bezahlt, fällig am 24.05.2027', $this->next($trip)['text']);
        $this->assertSame(['Werk' => 'zahlung'], $this->steps('step=laufend'));
        $this->assertSame([], $this->steps('step=zu_tun'));   // wir warten auf den Kunden

        $this->pay($doc, '100.00');
        Carbon::setTestNow('2027-05-30 10:00:00');
        $this->assertSame(['RE-9 überfällig seit 24.05.2027', true], [$this->next($trip)['text'], $this->next($trip)['soon']]);
        // Der Disponent sieht den Stand, buchen darf er nicht
        $this->as(Role::Disponent);
        $this->assertNull($this->next($trip)['label']);

        $this->pay($doc, '80.00');
        $this->assertNull($this->next($trip));
        $this->assertSame([], $this->steps('step=laufend'));
    }

    public function test_fahrt_einer_reise_bleibt_bis_die_rechnung_bezahlt_ist(): void
    {
        $this->as(Role::Admin);
        $journey = (string) str()->uuid();
        $section = (string) str()->uuid();
        DB::table('journeys')->insert(['id' => $journey, 'title' => 'Wien', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('journey_sections')->insert(['id' => $section, 'journey_id' => $journey, 'kind' => 'rueckfahrt', 'title' => 'Hin', 'position' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $trip = $this->planned('Wien', '2027-05-08', ['status' => 'erledigt', 'journey_section_id' => $section, 'journey_id' => $journey]);
        $this->assertSame(['berechnen', 'Rechnung erstellen'], [$this->next($trip)['step'], $this->next($trip)['label']]);

        $doc = $this->invoice('500.00', ['status' => 'entwurf', 'number' => null, 'journey_id' => $journey]);
        $this->assertSame('Rechnung ist noch Entwurf: prüfen und festschreiben', $this->next($trip)['text']);
        DB::table('documents')->where('id', $doc->id)->update(['status' => 'festgeschrieben', 'number' => 'RE-10']);
        $this->assertSame(['berechnen', 'RE-10 ist noch nicht verschickt'], [$this->next($trip)['step'], $this->next($trip)['text']]);
        $this->putJson("/api/documents/$doc->id/sent", ['sent' => true])->assertOk();
        $this->assertSame(['zahlung', $doc->id], [$this->next($trip)['step'], $this->next($trip)['document_id']]);
        $this->pay($doc, '500.00');
        $this->assertNull($this->next($trip));

        // Storniert: Die Fahrt braucht wieder eine Rechnung
        DB::table('documents')->where('id', $doc->id)->update(['cancelled_by_id' => (string) str()->uuid()]);
        $this->assertSame('Rechnung erstellen', $this->next($trip)['label']);
    }

    /** „Ohne Fahrtwerte abrechnen“: Bis zur Zahlung wird die Rückerfassung verlangt, danach ist sie freiwillig, geht aber noch. */
    public function test_rueckerfassung_ist_freiwillig_sobald_die_rechnung_bezahlt_ist(): void
    {
        $this->as(Role::Admin);
        $doc = $this->invoice('500.00');
        $trip = $this->planned('Berlin', '2027-05-08', ['status' => 'ausgegeben', 'billing_document_id' => $doc->id]);
        $soon = $this->planned('Bonn', '2027-05-20', ['billing_document_id' => $this->paidInvoice()->id]);
        $this->assertSame('erfassen', $this->next($trip)['step']);
        $this->assertSame(['Berlin' => 'erfassen'], $this->steps('status=zu_erfassen'));

        $this->pay($doc, '500.00');
        $this->assertNull($this->next($trip));
        $this->assertSame([], $this->steps('status=zu_erfassen'));
        $this->assertSame(['Berlin'], array_column(collect($this->getJson('/api/trip-orders')->json('data'))->where('report_open', true)->all(), 'title'));
        // Vor der Fahrt bleibt alles wie immer, auch wenn schon bezahlt ist
        $this->assertSame(['Bonn' => 'ausgeben'], $this->steps('step=zu_tun'));
        $this->assertSame($soon->id, $this->getJson('/api/trip-orders?step=laufend')->json('data.0.id'));
    }

    private function paidInvoice(): Document
    {
        $doc = $this->invoice('20.00');
        $this->pay($doc, '20.00');

        return $doc;
    }

    public function test_fahrten_derselben_rechnung_sind_eine_zeile_und_verdecken_keine_einzelne_fahrt(): void
    {
        $this->as(Role::Admin);
        $doc = $this->invoice('900.00', ['status' => 'entwurf', 'number' => null]);
        $customer = Customer::factory()->create()->id;
        foreach (range(1, 25) as $i) {
            $this->order('Schule', ['date_from' => sprintf('2027-04-%02d', $i), 'date_to' => sprintf('2027-04-%02d', $i), 'unit_price' => '30.00', 'billing_document_id' => $doc->id]);
        }
        foreach (['2027-03-30', '2027-05-03', '2027-05-04'] as $day) {
            $this->order('Werk', ['date_from' => $day, 'date_to' => $day, 'unit_price' => '30.00', 'customer_id' => $customer]);
        }
        $this->order('Kita', ['date_from' => '2027-04-02', 'date_to' => '2027-04-02', 'unit_price' => '30.00', 'billing_document_id' => $doc->id]);
        $this->planned('Ausflug', '2027-05-28', ['status' => 'ausgegeben', 'unit_price' => '1200.00']);

        $page = $this->getJson('/api/trip-orders?step=laufend')->assertOk()->json();
        $this->assertSame([['Ausflug', null], ['Werk', null], ['Schule', 25], ['Kita', null], ['Werk', 2]], array_map(fn ($o) => [$o['title'], $o['group']['count'] ?? null], $page['data']));
        $this->assertSame([5, 30], [$page['total'], $page['trips']]);
        $this->assertSame(['2027-04-01', '2027-04-25', $doc->id], [$page['data'][2]['date_from'], $page['data'][2]['group']['to'], $page['data'][2]['next_step']['document_id']]);
        $this->assertSame(['upcoming', 'past', 1], [$page['data'][0]['period'], $page['data'][1]['period'], $page['past_page']]);
        // Auch der ganze Bestand beginnt mit der nächsten Fahrt
        $this->assertSame('Ausflug', $this->getJson('/api/trip-orders')->json('data.0.title'));
        foreach (range(1, 21) as $i) {
            $this->planned("Reise $i", '2027-06-01');
        }
        $this->assertSame(2, $this->getJson('/api/trip-orders?step=laufend')->json('past_page'));

        // „Zu tun“ nennt, was es weglässt; Suche und einzelner Schritt zeigen jede Fahrt
        $this->assertSame(1, $this->getJson('/api/trip-orders?step=zu_tun')->json('waiting'));
        $this->assertSame(1, $this->getJson('/api/trip-orders?step=zu_tun&q=Ausflug')->json('waiting'));
        $this->assertSame(25, $this->getJson('/api/trip-orders?step=laufend&q=Schule')->json('total'));
        $this->assertSame(26, $this->getJson('/api/trip-orders?step=berechnen')->json('total'));
    }

    public function test_arbeitsliste_zeigt_was_jetzt_ansteht_und_zaehlt_spaetere_fahrten_nur(): void
    {
        $this->as(Role::Admin);
        $this->order('in 12 Monaten', ['date_from' => '2028-05-10', 'date_to' => '2028-05-10']);
        $this->order('bald', ['date_from' => '2027-05-20', 'date_to' => '2027-05-20']);
        $this->planned('Ausflug', '2027-05-14', ['status' => 'ausgegeben', 'number' => 'FA-6', 'unit_price' => '1200.00']);
        $this->planned('gefahren', '2027-05-03', ['status' => 'ausgegeben']);
        $this->order('ohne Datum', ['date_from' => null, 'date_to' => null]);
        $customer = Customer::factory()->create()->id;
        foreach (['2027-05-04', '2027-05-05'] as $day) {
            $this->order('Werk', ['date_from' => $day, 'date_to' => $day, 'unit_price' => '30.00', 'customer_id' => $customer]);
        }

        $list = $this->getJson('/api/worklist')->assertOk()->json();
        $this->assertSame([['Ausflug', null, 1], ['gefahren', 'Rückerfassen', 1], ['Werk', 'Abrechnen', 2], ['ohne Datum', 'Datum und Uhrzeiten eintragen', 1]],
            array_map(fn ($r) => [$r['title'], $r['action'], $r['count']], $list['data']));
        $this->assertSame(['FA-6', 4, 2], [$list['data'][0]['number'], $list['total'], $list['later']]);
        // Der Zeitraum gilt nur für kommende Fahrten, Liegengebliebenes bleibt immer stehen
        $this->order('im Juli', ['date_from' => '2027-07-20', 'date_to' => '2027-07-20']);
        foreach (['woche' => [4, 3, '2027-05-17'], 'monat' => [5, 2, '2027-06-10'], 'quartal' => [6, 1, '2027-08-10']] as $range => $expected) {
            $r = $this->getJson("/api/worklist?range=$range")->assertOk()->json();
            $this->assertSame($expected, [$r['total'], $r['later'], $r['until']]);
            $this->assertContains('gefahren', array_column($r['data'], 'title'));
        }
        $this->getJson('/api/worklist?range=jahr')->assertUnprocessable();

        // Rückt der Termin näher, kommt die Fahrt von selbst dazu
        Carbon::setTestNow('2028-05-04 10:00:00');
        $this->assertSame('in 12 Monaten', $this->getJson('/api/worklist')->json('data.0.title'));
    }

    public function test_arbeitsliste_fuehrt_wartende_fahrten_ab_dem_ersten_fahrttag_zur_rueckerfassung(): void
    {
        $this->as(Role::Admin);
        $this->planned('beim Fahrer', '2027-05-14', ['status' => 'ausgegeben']);
        $row = fn () => array_intersect_key($this->getJson('/api/worklist')->assertOk()->json('data.0'), ['step' => 1, 'text' => 1, 'action' => 1, 'tone' => 1]);
        $this->assertEquals(['step' => 'abwarten', 'text' => 'Beim Fahrer, Rückerfassung ab 14.05.2027', 'action' => 'Fahrtauftrag öffnen', 'tone' => null], $row());
        Carbon::setTestNow('2027-05-14 10:00:00');
        $this->assertEquals(['step' => 'erfassen', 'text' => 'Unterwegs, Rückerfassung schon möglich', 'action' => 'Rückerfassen', 'tone' => null], $row());
    }

    public function test_arbeitsliste_nennt_die_rechnung_einmal_und_erst_wenn_sie_dran_ist(): void
    {
        $this->as(Role::Admin);
        $doc = $this->invoice('60.00', ['status' => 'entwurf', 'number' => null, 'subject' => 'Fahrten Mai', 'service_date_from' => '2027-05-04', 'service_date_to' => '2027-05-05']);
        foreach (['2027-05-04', '2027-05-05'] as $day) {
            $this->order('Werk', ['date_from' => $day, 'date_to' => $day, 'unit_price' => '30.00', 'billing_document_id' => $doc->id]);
        }
        $rows = fn () => array_map(fn ($r) => [$r['kind'], $r['id'], $r['action'], $r['tone']], $this->getJson('/api/worklist')->assertOk()->json('data'));
        $this->assertSame([['document', $doc->id, 'Rechnung öffnen', null]], $rows());

        // Gestellt und noch nicht fällig: Sie bleibt sichtbar. Überfällig: nachfassen
        DB::table('documents')->where('id', $doc->id)->update(['status' => 'festgeschrieben', 'number' => 'RE-7']);
        $this->assertSame([['document', $doc->id, 'Rechnung öffnen', 'warn']], $rows());
        $this->putJson("/api/documents/$doc->id/sent", ['sent' => true])->assertOk();
        $this->assertSame([['document', $doc->id, 'Zahlung erfassen', null]], $rows());
        Carbon::setTestNow('2027-05-30 10:00:00');
        $this->assertSame([['document', $doc->id, 'Zahlung erfassen', 'danger']], $rows());
        $this->pay($doc, '60.00');
        $this->assertSame([], $rows());
    }

    /** Die wichtigste Regel: Von der Reiseplanung bis zur bezahlten Rechnung fehlt kein Vorgang, für keine Rolle und keinen Zeitraum. */
    public function test_arbeitsliste_ist_lueckenlos_von_der_planung_bis_zur_zahlung(): void
    {
        $journey = function (string $title, ?string $day, bool $section = true): string {
            $id = (string) str()->uuid();
            DB::table('journeys')->insert(['id' => $id, 'title' => $title, 'date_from' => $day, 'date_to' => $day, 'created_at' => now(), 'updated_at' => now()]);
            if ($section) {
                DB::table('journey_sections')->insert(['id' => (string) str()->uuid(), 'journey_id' => $id, 'kind' => 'hinfahrt', 'title' => 'Hin', 'position' => 1, 'created_at' => now(), 'updated_at' => now()]);
            }

            return $id;
        };
        $doc = fn (string $journey, string $type, string $status = 'festgeschrieben') => $this->invoice('100.00', ['type' => $type, 'status' => $status, 'journey_id' => $journey, 'document_date' => '2027-05-09',
            'number' => $status === 'entwurf' ? null : strtoupper(substr($type, 0, 2)).'-'.str()->random(6)]);

        $expected = [
            'Dresden' => ['Angebot ist noch Entwurf', 'Angebot öffnen'],
            'geplant bald' => ['Reise geplant, noch kein Angebot', 'Angebot erstellen'],
            'geplant in 12 Monaten' => ['Reise geplant, noch kein Angebot', 'Angebot erstellen'],
            'geplant ohne Datum' => ['Reise geplant, noch kein Angebot', 'Angebot erstellen'],
            'ohne Strecke' => ['Reise angelegt, noch keine Strecke geplant', 'Strecke hinzufügen'],
            'wartet bald' => ['Abfahrt in 6 Tagen, noch keine Antwort', 'Nachfassen'],
            'vorbei' => ['Noch keine Rechnung', 'Rechnung erstellen'],
            'nicht verschickt' => ['Rechnung noch nicht verschickt', 'Rechnung öffnen'],
            'gestellt' => ['Rechnung offen, fällig am 24.05.2027', 'Zahlung erfassen'],
        ];
        $doc($journey('Dresden', '2027-05-14'), 'angebot', 'entwurf');
        $journey('geplant bald', '2027-05-15');
        $journey('geplant in 12 Monaten', '2028-05-15');
        $journey('geplant ohne Datum', null);
        $journey('ohne Strecke', '2027-08-01', false);
        $doc($journey('wartet bald', '2027-05-16'), 'angebot');
        $doc($journey('vorbei', '2027-05-01'), 'auftragsbestaetigung');
        $doc($journey('gestellt', '2027-05-02'), 'rechnung');
        DB::table('documents')->where('type', 'rechnung')->update(['sent_at' => now()]);
        $doc($journey('nicht verschickt', '2027-05-02'), 'rechnung');
        $doc($journey('wartet spaeter', '2028-01-10'), 'angebot');   // nur gezählt
        $this->pay($doc($journey('bezahlt', '2027-05-03'), 'rechnung'), '100.00');   // fertig

        $this->as(Role::Admin);
        $list = $this->getJson('/api/worklist')->assertOk()->json();
        $rows = array_column($list['data'], null, 'title');
        $this->assertEqualsCanonicalizing(array_keys($expected), array_keys($rows));
        foreach ($expected as $title => $e) {
            $this->assertSame($e, [$rows[$title]['text'], $rows[$title]['action']], $title);
        }
        $this->assertSame('strecke', $rows['ohne Strecke']['step']);
        $this->assertSame(1, $list['later_processes']);
        // Was bald stattfindet, steht oben, auch wenn es erst ein Angebot ist
        $this->assertSame(['Dresden', 'geplant bald', 'wartet bald'], array_slice(array_column($list['data'], 'title'), 0, 3));

        foreach ([Role::Admin, Role::Disponent, Role::Buchhaltung] as $role) {
            foreach (['woche', 'monat', 'quartal'] as $range) {
                $r = $this->as($role)->getJson("/api/worklist?range=$range")->assertOk()->json();
                $this->assertSame(10, $r['total'] + $r['later_processes'], $role->value.' '.$range);
            }
        }
    }

    public function test_buchhaltung_sieht_nur_ihre_schritte(): void
    {
        $this->order('neu');
        $this->planned('gefahren', '2027-05-09', ['status' => 'ausgegeben']);
        $this->as(Role::Buchhaltung);
        $this->assertSame(['gefahren' => 'erfassen'], $this->steps('step=zu_tun'));
        $this->assertSame(['neu' => 'einteilen', 'gefahren' => 'erfassen'], $this->steps('step=laufend'));
        $this->assertSame('Noch in der Disposition', $this->getJson('/api/trip-orders')->json('data.0.next_step.text'));
    }

    public function test_bleibt_bei_vielen_fahrten_schnell(): void
    {
        $this->as(Role::Disponent);
        $bus = Vehicle::factory()->create()->id;
        $driver = Driver::factory()->create()->id;
        $rows = [];
        for ($i = 0; $i < 5000; $i++) {
            $day = Carbon::parse('2027-05-11')->addDays($i % 300)->toDateString();
            $rows[] = ['id' => (string) str()->uuid(), 'status' => 'disponiert', 'title' => "F$i", 'trip_kind' => 'gelegenheit', 'bus_no' => 1,
                'date_from' => $day, 'date_to' => $day, 'vehicle_id' => $i < 300 ? $bus : null, 'driver_id' => $i < 300 ? $driver : null,
                'starts_at' => "$day 08:00:00", 'ends_at' => "$day 09:00:00", 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 1000) as $chunk) {
            DB::table('trip_orders')->insert($chunk);
        }
        $start = microtime(true);
        $this->getJson('/api/worklist')->assertOk()->assertJsonPath('total', 119)->assertJsonPath('later', 4881)->assertJsonCount(15, 'data');
        $this->getJson('/api/trip-orders?step=zu_tun')->assertOk()->assertJsonPath('total', 5000)->assertJsonCount(20, 'data');
        $this->assertLessThan(3, microtime(true) - $start);
    }
}
