<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\Document;
use App\Models\User;
use App\Services\ProcessAttention;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Überblick: zu tun, nachfassen, erledigt. Regel (ProcessAttention), Kontakte am Angebot, Ansichten und Startseite. */
class ProcessAttentionTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::fake();
        $this->seed(SettingsSeeder::class);
        CompanySetting::current()->update([
            'name' => 'Busreisen Muster GmbH', 'street' => 'Hafenstr. 5', 'postal_code' => '20457',
            'city' => 'Hamburg', 'tax_number' => '12/345/67890', 'payment_term_days' => 14,
        ]);
        Carbon::setTestNow('2027-03-15 12:00:00');
        $this->customer = Customer::factory()->create(['company_name' => 'Reisebüro Sonnenschein']);
    }

    private function as(Role $role): static
    {
        return $this->actingAs(User::factory()->create(['role' => $role]), 'sanctum');
    }

    /** Festgeschriebenes Angebot ohne Reise (Beleg vom 2027-03-15, Abreise später). */
    private function offer(string $from = '2027-06-10'): string
    {
        $id = $this->as(Role::Buchhaltung)->postJson('/api/documents', [
            'type' => 'angebot', 'customer_id' => $this->customer->id, 'pickup_place' => 'Schulhof', 'destination' => 'Ulm', 'service_date_from' => $from, 'service_date_to' => $from, 'subject' => 'Ausflug',
            'lines' => [['title' => 'Busfahrt', 'quantity' => 1, 'unit' => 'Fahrt', 'unit_price' => '1000', 'tax_rate' => 19]],
        ])->assertCreated()->json('id');
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$id}/finalize")->assertOk();

        return $id;
    }

    private function contact(string $id, array $data = [])
    {
        return $this->as(Role::Disponent)->postJson("/api/documents/{$id}/contacts", $data + [
            'contacted_on' => '2027-03-15', 'channel' => 'telefon', 'result' => 'offen',
        ]);
    }

    private function row(string $id, string $view = 'laufende'): ?array
    {
        return collect($this->as(Role::Disponent)->getJson('/api/processes?view='.$view)->assertOk()->json('data'))->firstWhere('id', $this->journeyOf($id));
    }

    /** Der Vorgang ist die Reise, auch bei einem Angebot von Hand */
    private function journeyOf(string $id): string
    {
        return Document::find($id)?->journey_id ?? $id;
    }

    // ---------- Regel ----------

    public function test_angebot_wartet_sieben_tage_und_wird_dann_zum_nachfassen(): void
    {
        $id = $this->offer();

        // Heute festgeschrieben: der Kunde ist dran, aber es ist noch nicht an der Zeit
        $this->assertSame([], $this->row($id)['attention']['follow_up']);

        Carbon::setTestNow('2027-03-22 12:00:00');
        $follow = $this->row($id)['attention']['follow_up'];
        $this->assertSame('angebot', $follow[0]['kind']);
        $this->assertSame('Angebot seit 7 Tagen ohne Antwort', $follow[0]['text']);
        $this->assertSame([], $this->row($id)['attention']['todo']);
    }

    public function test_angebot_mit_naher_abfahrt_ist_sofort_nachzufassen(): void
    {
        $text = fn (string $id) => array_column($this->row($id)['attention']['follow_up'], 'text');

        // Heute (15.03.) festgeschrieben: 7 Tage vor der Abfahrt sofort, 8 Tage vorher noch nicht
        $this->assertSame(['Abfahrt in 7 Tagen, noch keine Antwort'], $text($this->offer('2027-03-22')));
        $this->assertSame([], $text($this->offer('2027-03-23')));
        $this->assertSame(['Abfahrt morgen, noch keine Antwort'], $text($this->offer('2027-03-16')));
        $this->assertSame(['Abfahrt heute, noch keine Antwort'], $text($this->offer('2027-03-15')));

        $id = $this->offer('2027-03-19');
        $this->assertContains($this->journeyOf($id), collect($this->as(Role::Disponent)->getJson('/api/processes?view=nachfassen')->assertOk()->json('data'))->pluck('id'));

        // Vorbei und immer noch offen: bleibt stehen
        Carbon::setTestNow('2027-03-20 12:00:00');
        $this->assertSame(['Abfahrt war am 19.03.2027, noch keine Antwort'], $text($id));
    }

    public function test_nahe_abfahrt_und_eingetragener_kontakt(): void
    {
        $text = fn (string $id) => array_column($this->row($id)['attention']['follow_up'], 'text');
        $id = $this->offer('2027-03-19');

        // Eigener Termin vor der Abfahrt gilt
        $this->contact($id, ['follow_up_on' => '2027-03-17'])->assertCreated();
        $this->assertSame([], $text($id));
        Carbon::setTestNow('2027-03-17 12:00:00');
        $this->assertSame(['Abfahrt in 2 Tagen, noch keine Antwort'], $text($id));

        // Ohne Termin (Vorgabe 7 Tage, also nach der Abfahrt): bleibt stehen
        $this->contact($id, ['contacted_on' => '2027-03-17'])->assertCreated();
        $this->assertSame(['Abfahrt in 2 Tagen, noch keine Antwort'], $text($id));

        // Zusage: Wir sind dran
        $this->contact($id, ['contacted_on' => '2027-03-17', 'result' => 'zugesagt'])->assertCreated();
        $this->assertSame([], $text($id));
    }

    public function test_kontakt_setzt_die_wiedervorlage_und_die_antwort_bestimmt_die_gruppe(): void
    {
        $id = $this->offer();
        Carbon::setTestNow('2027-03-22 12:00:00');

        // „Noch offen“ ohne Datum: in einer Woche wieder
        $this->contact($id, ['contacted_on' => '2027-03-22'])->assertCreated()->assertJsonPath('notes.0.follow_up_on', '2027-03-29');
        $this->assertSame([], $this->row($id)['attention']['follow_up']);

        Carbon::setTestNow('2027-03-29 12:00:00');
        $this->assertCount(1, $this->row($id)['attention']['follow_up']);

        // Zusage: Wir sind dran
        $this->contact($id, ['contacted_on' => '2027-03-29', 'result' => 'zugesagt'])->assertCreated();
        $row = $this->row($id)['attention'];
        $this->assertSame([], $row['follow_up']);
        $this->assertSame(['Kunde hat zugesagt: Auftragsbestätigung erstellen'], $row['todo']);
    }

    public function test_absage_macht_den_vorgang_zu_erledigt_und_eine_neue_zusage_oeffnet_ihn_wieder(): void
    {
        $id = $this->offer();
        $this->contact($id, ['result' => 'abgesagt', 'note' => 'zu teuer'])->assertCreated()->assertJsonPath('notes.0.follow_up_on', null);

        $this->assertNull($this->row($id));
        $this->assertSame('abgeschlossen', $this->row($id, 'abgeschlossen')['state']);

        $this->contact($id, ['result' => 'zugesagt'])->assertCreated();
        $this->assertNotNull($this->row($id));
        $this->assertNull($this->row($id, 'abgeschlossen'));
    }

    public function test_kontakte_nur_zu_festgeschriebenem_angebot_und_mit_gueltigen_angaben(): void
    {
        $draft = $this->as(Role::Buchhaltung)->postJson('/api/documents', [
            'type' => 'angebot', 'customer_id' => $this->customer->id, 'pickup_place' => 'Schulhof', 'destination' => 'Ulm', 'service_date_from' => '2027-06-10', 'service_date_to' => '2027-06-10',
            'lines' => [['title' => 'Busfahrt', 'quantity' => 1, 'unit' => 'Fahrt', 'unit_price' => '100', 'tax_rate' => 19]],
        ])->json('id');
        $this->contact($draft)->assertUnprocessable()->assertJsonValidationErrors('document');

        $id = $this->offer();
        $this->contact($id, ['contacted_on' => '2027-03-16'])->assertUnprocessable()->assertJsonValidationErrors('contacted_on');
        $this->contact($id, ['result' => 'vielleicht'])->assertUnprocessable()->assertJsonValidationErrors('result');
        $this->contact($id, ['follow_up_on' => '2027-03-01'])->assertUnprocessable()->assertJsonValidationErrors('follow_up_on');
        $this->as(Role::Fahrer)->postJson("/api/documents/{$id}/contacts", [])->assertForbidden();
    }

    public function test_haekchen_verschickt_nur_an_festgeschriebenen_rechnungen(): void
    {
        $offer = $this->offer();
        $this->as(Role::Admin)->putJson("/api/documents/{$offer}/sent", ['sent' => true])->assertUnprocessable();
        $ab = $this->as(Role::Buchhaltung)->postJson("/api/documents/{$offer}/convert", ['type' => 'auftragsbestaetigung'])->json('id');
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$ab}/finalize")->assertOk();
        $id = $this->as(Role::Buchhaltung)->postJson("/api/documents/{$ab}/convert", ['type' => 'anzahlung'])->json('id');
        $put = fn (bool $sent) => $this->putJson("/api/documents/{$id}/sent", ['sent' => $sent]);
        $put(true)->assertUnprocessable();   // Entwurf
        $this->postJson("/api/documents/{$id}/finalize")->assertOk()->assertJsonPath('sent_at', null);

        $user = User::factory()->create(['role' => Role::Disponent, 'name' => 'Erika Büro']);
        $this->actingAs($user, 'sanctum');
        $first = $put(true)->assertOk()->assertJsonPath('sent_by_name', 'Erika Büro')->json('sent_at');
        // Zweimal gesetzt: Das erste Datum bleibt
        Carbon::setTestNow('2027-03-20 12:00:00');
        $put(true)->assertOk()->assertJsonPath('sent_at', $first);
        $put(false)->assertOk()->assertJsonPath('sent_at', null)->assertJsonPath('sent_by_name', null);
        $this->as(Role::Fahrer);
        $put(true)->assertForbidden();
    }

    public function test_zahlungen_ueberfaellig_und_bald_faellig_sind_nachfassen(): void
    {
        $text = fn (array $row) => array_column($row['attention']['follow_up'], 'text');
        $ab = $this->as(Role::Buchhaltung)->postJson("/api/documents/{$this->offer()}/convert", ['type' => 'auftragsbestaetigung'])->json('id');
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$ab}/finalize")->assertOk();
        $advance = $this->as(Role::Buchhaltung)->postJson("/api/documents/{$ab}/convert", ['type' => 'anzahlung'])->json('id');
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$advance}/finalize")->assertOk();   // fällig am 2027-03-29 (14 Tage)

        $id = collect($this->as(Role::Disponent)->getJson('/api/processes?view=laufende')->json('data'))->first()['id'];
        $this->assertSame([], $text($this->row($id)));
        // Noch nicht verschickt: Das ist zu tun, nachzufassen gibt es beim Kunden noch nichts
        $this->assertContains('Anzahlungsrechnung verschicken', $this->row($id)['attention']['todo']);
        $this->as(Role::Disponent)->putJson("/api/documents/{$advance}/sent", ['sent' => true])->assertOk();
        $this->assertNotContains('Anzahlungsrechnung verschicken', $this->row($id)['attention']['todo']);

        Carbon::setTestNow('2027-03-26 12:00:00');
        $this->assertSame(['Anzahlung in 3 Tagen fällig'], $text($this->row($id)));
        Carbon::setTestNow('2027-03-29 12:00:00');
        $this->assertSame(['Anzahlung heute fällig'], $text($this->row($id)));
        Carbon::setTestNow('2027-04-02 12:00:00');
        $this->assertSame(['Anzahlung seit 4 Tagen überfällig'], $text($this->row($id)));

        // Bezahlt: nichts mehr nachzufassen
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$advance}/payments", ['paid_on' => '2027-04-02', 'amount' => '357.00'])->assertCreated();
        $this->assertSame([], $text($this->row($id)));
    }

    public function test_rechnung_als_entwurf_ist_erst_nach_der_rueckerfassung_zu_tun(): void
    {
        $todo = fn (string $status) => ProcessAttention::of(['state' => 'laufend', 'date_from' => '2027-05-10', 'date_to' => '2027-05-10', 'documents' => [
            ['type' => 'auftragsbestaetigung', 'status' => 'festgeschrieben', 'cancelled' => false], ['type' => 'rechnung', 'status' => 'entwurf', 'cancelled' => false],
        ], 'trip_orders' => [['status' => $status, 'cancelled' => false, 'vehicle' => 'B-01', 'drivers' => ['Bauer'], 'date_from' => '2027-05-10', 'date_to' => '2027-05-10']]], '2027-05-11')['todo'];

        $this->assertSame(['Fahrt erfassen'], $todo('ausgegeben'));
        $this->assertSame(['Fahrt erfassen'], $todo('disponiert')); // nie ausgegeben, aber schon gefahren
        $this->assertSame(['Rechnung ist noch Entwurf: festschreiben'], $todo('erledigt'));
    }

    public function test_entwurf_und_fahrt_sind_zu_tun(): void
    {
        $draft = $this->as(Role::Buchhaltung)->postJson('/api/documents', [
            'type' => 'angebot', 'customer_id' => $this->customer->id, 'pickup_place' => 'Schulhof', 'destination' => 'Ulm', 'service_date_from' => '2027-06-10', 'service_date_to' => '2027-06-10',
            'lines' => [['title' => 'Busfahrt', 'quantity' => 1, 'unit' => 'Fahrt', 'unit_price' => '100', 'tax_rate' => 19]],
        ])->json('id');

        $this->assertSame(['Angebot ist noch Entwurf: festschreiben'], $this->row($draft)['attention']['todo']);
    }

    // ---------- Ansichten und Startseite ----------

    public function test_ansichten_zu_tun_und_nachfassen_und_der_ueberblick(): void
    {
        $quiet = $this->offer();                       // heute festgeschrieben: weder noch
        $follow = $this->offer('2027-07-01');          // wird nachfassen
        Carbon::setTestNow('2027-03-22 12:00:00');
        $this->contact($quiet, ['contacted_on' => '2027-03-22'])->assertCreated();
        $todo = $this->offer('2027-08-01');
        $this->contact($todo, ['contacted_on' => '2027-03-22', 'result' => 'zugesagt'])->assertCreated();

        $ids = fn (string $view) => collect($this->as(Role::Disponent)->getJson("/api/processes?view={$view}")->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([$this->journeyOf($follow)], $ids('nachfassen'));
        $this->assertSame([$this->journeyOf($todo)], $ids('zu_tun'));
        $this->assertEqualsCanonicalizing(array_map($this->journeyOf(...), [$quiet, $follow, $todo]), $ids('laufende'));

        // Dieselben Aufgaben stehen in der Arbeitsliste der Startseite, je mit Grund und Taste
        $work = collect($this->as(Role::Disponent)->getJson('/api/worklist')->assertOk()->json('data'))->pluck('text', 'action');
        $this->assertCount(2, $work);
        $this->assertSame('Kunde hat zugesagt', $work['Auftrag bestätigen']);
        $this->assertStringContainsString('ohne Antwort', $work['Nachfassen']);
        $this->as(Role::Fahrer)->getJson('/api/worklist')->assertForbidden();
    }

    /** Grundlage für Ablaufbalken und „Nächster Schritt“, auch bei einem Angebot von Hand */
    public function test_jeder_beleg_kennt_alle_belege_seiner_reise(): void
    {
        $offer = $this->offer();
        $this->contact($offer, ['result' => 'zugesagt'])->assertCreated();
        $convert = function (string $from, string $type): string {
            $id = $this->as(Role::Buchhaltung)->postJson("/api/documents/{$from}/convert", ['type' => $type])->assertCreated()->json('id');
            $this->as(Role::Buchhaltung)->postJson("/api/documents/{$id}/finalize")->assertOk();
            Carbon::setTestNow(now()->addMinute());

            return $id;
        };
        Carbon::setTestNow(now()->addMinute());
        $order = $convert($offer, 'auftragsbestaetigung');
        $advance = $convert($order, 'anzahlung');
        $other = $this->offer();

        // Von jedem Beleg aus dieselbe Kette, fremde Vorgänge kommen nicht vor
        foreach ([$offer, $order, $advance] as $id) {
            $chain = $this->as(Role::Disponent)->getJson("/api/documents/{$id}")->assertOk()->json('journey.documents');
            $this->assertSame([$offer, $order, $advance], array_column($chain, 'id'));
            $this->assertSame([null, 'offen'], [$chain[1]['payment_state'], $chain[2]['payment_state']]);
        }
        $this->assertSame([$other], array_column($this->as(Role::Disponent)->getJson("/api/documents/{$other}")->json('journey.documents'), 'id'));

        // Der Storno gehört dazu, die stornierte Anzahlung ist gekennzeichnet
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$advance}/cancel")->assertCreated();
        $chain = $this->as(Role::Disponent)->getJson("/api/documents/{$order}")->json('journey.documents');
        $this->assertSame(['angebot', 'auftragsbestaetigung', 'anzahlung', 'gutschrift'], array_column($chain, 'type'));
        $this->assertTrue($chain[2]['cancelled']);
    }

    public function test_die_regel_rechnet_nur_fuer_laufende_vorgaenge(): void
    {
        $row = ['state' => 'abgeschlossen', 'documents' => [['type' => 'angebot', 'status' => 'entwurf', 'cancelled' => false]], 'trip_orders' => []];

        $this->assertSame(['todo' => [], 'follow_up' => []], ProcessAttention::of($row, '2027-03-15'));
    }
}
