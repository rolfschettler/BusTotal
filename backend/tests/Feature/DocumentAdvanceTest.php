<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\Journey;
use App\Models\User;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Anzahlungsrechnung und Schlussrechnung mit Abzug der Anzahlungen. */
class DocumentAdvanceTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(SettingsSeeder::class);
        CompanySetting::current()->update([
            'name' => 'Busreisen Muster GmbH', 'street' => 'Hafenstr. 5', 'postal_code' => '20457',
            'city' => 'Hamburg', 'tax_number' => '12/345/67890', 'payment_term_days' => 14,
        ]);
        $this->customer = Customer::factory()->create([
            'company_name' => 'Reisebüro Sonnenschein', 'street' => 'Hauptstr. 1', 'postal_code' => '80331', 'city' => 'München',
        ]);
    }

    private function as(Role $role): static
    {
        return $this->actingAs(User::factory()->create(['role' => $role]), 'sanctum');
    }

    /**
     * Festgeschriebene Auftragsbestätigung über 1000 € netto (19 %). Die Anzahlung gehört zur Auftragsbestätigung,
     * Angebot → Auftragsbestätigung ist der einzige Weg dorthin.
     */
    private function angebot(?array $lines = null): array
    {
        $id = $this->as(Role::Buchhaltung)->postJson('/api/documents', [
            'type' => 'angebot', 'customer_id' => $this->customer->id, 'pickup_place' => 'Schulhof', 'destination' => 'Ulm', 'service_date_from' => '2027-05-10', 'service_date_to' => '2027-05-10',
            'lines' => $lines ?? [['title' => 'Busfahrt', 'quantity' => 1, 'unit' => 'Fahrt', 'unit_price' => '1000', 'tax_rate' => 19]],
        ])->assertCreated()->json('id');
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$id}/finalize")->assertOk();
        $ab = $this->as(Role::Buchhaltung)->postJson("/api/documents/{$id}/convert", ['type' => 'auftragsbestaetigung'])
            ->assertCreated()->json('id');

        return $this->as(Role::Buchhaltung)->postJson("/api/documents/{$ab}/finalize")->assertOk()->json();
    }

    private function convert(string $id, string $type, ?float $percent = null): array
    {
        return $this->as(Role::Buchhaltung)
            ->postJson("/api/documents/{$id}/convert", array_filter(['type' => $type, 'percent' => $percent]))
            ->assertCreated()->json();
    }

    private function finalize(string $id): array
    {
        // Um die Rückerfassung geht es hier nicht (TripBillingTest)
        return $this->as(Role::Buchhaltung)->postJson("/api/documents/{$id}/finalize", ['without_trip_values' => true])->assertOk()->json();
    }

    /** Festgeschriebene Anzahlungsrechnung zum Auftrag; ohne $pay ist sie voll bezahlt, mit $pay genau dieser Betrag. */
    private function anzahlung(string $abId, float $percent = 30, ?string $pay = null): array
    {
        $doc = $this->finalize($this->convert($abId, 'anzahlung', $percent)['id']);
        $amount = $pay ?? $doc['gross_total'];
        if ((float) $amount > 0) {
            $this->pay($doc['id'], $amount)->assertCreated();
        }

        return $doc;
    }

    private function pay(string $id, string $amount, string $kind = 'eingang')
    {
        return $this->as(Role::Buchhaltung)->postJson("/api/documents/{$id}/payments", [
            'kind' => $kind, 'paid_on' => now()->toDateString(), 'amount' => $amount,
        ]);
    }

    /** Festschreiben muss scheitern; gibt die erste Meldung zurück. */
    private function blocked(string $id, array $data = []): string
    {
        return (string) $this->as(Role::Buchhaltung)->postJson("/api/documents/{$id}/finalize", $data + ['without_trip_values' => true])
            ->assertUnprocessable()->json('errors.document.0');
    }

    // ---------- Anzahlungsrechnung ----------

    public function test_anzahlung_hat_standardmaessig_30_prozent_des_auftrags(): void
    {
        $angebot = $this->angebot();

        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$angebot['id']}/convert", ['type' => 'anzahlung'])
            ->assertCreated()
            ->assertJsonCount(1, 'lines')
            ->assertJsonPath('lines.0.unit_price', '300.00')
            ->assertJsonPath('lines.0.tax_rate', '19.00')
            ->assertJsonPath('net_total', '300.00')
            ->assertJsonPath('gross_total', '357.00');
    }

    public function test_geaenderte_anzahlung_nennt_keinen_falschen_prozentsatz(): void
    {
        $ab = $this->angebot();
        $doc = $this->convert($ab['id'], 'anzahlung');
        $title = "Anzahlung 30 % auf Auftragsbestätigung {$ab['number']}";
        $save = fn (string $price, string $title) => $this->as(Role::Buchhaltung)->putJson("/api/documents/{$doc['id']}", ['customer_id' => $this->customer->id,
            'lines' => [['title' => $title, 'quantity' => 1, 'unit' => 'pauschal', 'unit_price' => $price, 'tax_rate' => 19]]])->assertOk();

        // Unverändert gespeichert: Die Angabe stimmt und bleibt
        $save('300.00', $title)->assertJsonPath('lines.0.title', $title);
        $save('500.00', $title)->assertJsonPath('lines.0.title', "Anzahlung auf Auftragsbestätigung {$ab['number']}");
        // Ein passender Satz und eigene Texte bleiben
        $save('500.00', "Anzahlung 50 % auf Auftragsbestätigung {$ab['number']}")->assertJsonPath('lines.0.title', "Anzahlung 50 % auf Auftragsbestätigung {$ab['number']}");
        $save('500.00', 'Anzahlung wie besprochen')->assertJsonPath('lines.0.title', 'Anzahlung wie besprochen');
    }

    public function test_anzahlung_mit_eigenem_prozentsatz_und_mehreren_steuersaetzen(): void
    {
        $angebot = $this->angebot([
            ['title' => 'Fahrt', 'quantity' => 1, 'unit' => 'Fahrt', 'unit_price' => '1000', 'tax_rate' => 19],
            ['title' => 'Transfer', 'quantity' => 1, 'unit' => 'Fahrt', 'unit_price' => '200', 'tax_rate' => 7],
        ]);

        $doc = $this->convert($angebot['id'], 'anzahlung', 50);

        $this->assertCount(2, $doc['lines']);        // je Steuersatz eine Position
        $this->assertSame('500.00', $doc['lines'][0]['unit_price']);
        $this->assertSame('100.00', $doc['lines'][1]['unit_price']);
        $this->assertSame('600.00', $doc['net_total']);
    }

    public function test_ungueltiger_prozentsatz_wird_abgelehnt(): void
    {
        $angebot = $this->angebot();

        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$angebot['id']}/convert", ['type' => 'anzahlung', 'percent' => 0])
            ->assertUnprocessable();
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$angebot['id']}/convert", ['type' => 'anzahlung', 'percent' => 150])
            ->assertUnprocessable();
    }

    // ---------- Schlussrechnung ----------

    public function test_schlussrechnung_zieht_festgeschriebene_anzahlung_getrennt_ab(): void
    {
        $angebot = $this->angebot();
        $anzahlung = $this->anzahlung($angebot['id']);

        $schluss = $this->convert($angebot['id'], 'rechnung');

        $this->assertSame('1000.00', $schluss['net_total']);         // volle Leistung, nicht gekürzt
        $this->assertSame('1190.00', $schluss['gross_total']);
        $this->assertCount(1, $schluss['deductions']);
        $this->assertSame($anzahlung['id'], $schluss['deductions'][0]['document_id']);
        $this->assertSame($anzahlung['number'], $schluss['deductions'][0]['number']);
        $this->assertSame('300.00', $schluss['deduction_net']);
        $this->assertSame('57.00', $schluss['deduction_tax']);
        $this->assertSame('357.00', $schluss['deduction_gross']);
        $this->assertSame('833.00', $schluss['payable_total']);      // 1190 − 357
    }

    public function test_nicht_festgeschriebene_anzahlung_wird_nicht_abgezogen(): void
    {
        $angebot = $this->angebot();
        $this->convert($angebot['id'], 'anzahlung');                  // bleibt Entwurf

        $schluss = $this->convert($angebot['id'], 'rechnung');

        $this->assertSame([], $schluss['deductions']);
        $this->assertSame('1190.00', $schluss['payable_total']);
    }

    public function test_anzahlung_nach_dem_anlegen_der_schlussrechnung_zaehlt_beim_festschreiben(): void
    {
        $angebot = $this->angebot();
        $schluss = $this->convert($angebot['id'], 'rechnung');        // Entwurf zuerst
        $this->anzahlung($angebot['id']);

        $fest = $this->finalize($schluss['id']);

        $this->assertSame('357.00', $fest['deduction_gross']);
        $this->assertSame('833.00', $fest['payable_total']);
    }

    public function test_stornierte_anzahlung_wird_nicht_abgezogen(): void
    {
        $angebot = $this->angebot();
        $anzahlung = $this->finalize($this->convert($angebot['id'], 'anzahlung')['id']);
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$anzahlung['id']}/cancel")->assertCreated();

        $schluss = $this->convert($angebot['id'], 'rechnung');

        $this->assertSame([], $schluss['deductions']);
    }

    public function test_eine_anzahlung_wird_nur_von_einer_gueltigen_schlussrechnung_abgezogen(): void
    {
        $angebot = $this->angebot();
        $this->anzahlung($angebot['id']);
        $erste = $this->finalize($this->convert($angebot['id'], 'rechnung')['id']);

        // Je Auftrag eine Rechnung; auch eine neue Anzahlung ist nach der Rechnung nicht mehr möglich.
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$angebot['id']}/convert", ['type' => 'rechnung'])
            ->assertUnprocessable();

        // Nach dem Storno der ersten ist sie wieder frei.
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$erste['id']}/cancel")->assertCreated();
        $dritte = $this->convert($angebot['id'], 'rechnung');
        $this->assertCount(1, $dritte['deductions']);
    }

    public function test_jede_anzahlung_wird_genau_einmal_abgezogen_auch_bei_mehreren_auftraegen(): void
    {
        // Zwei Aufträge desselben Kunden (zum Beispiel zwei Strecken einer Reise), jeder mit eigener Anzahlung
        $a = $this->angebot();
        $b = $this->angebot();
        $advA = $this->anzahlung($a['id'], 30);
        $advB = $this->anzahlung($b['id'], 50);

        $invA = $this->convert($a['id'], 'rechnung');
        $invB = $this->convert($b['id'], 'rechnung');
        $this->assertSame([$advA['id']], array_column($invA['deductions'], 'document_id'));
        $this->assertSame([$advB['id']], array_column($invB['deductions'], 'document_id'));

        $festA = $this->finalize($invA['id']);
        $festB = $this->finalize($invB['id']);
        $this->assertSame('833.00', $festA['payable_total']);   // 1190 − 357
        $this->assertSame('595.00', $festB['payable_total']);   // 1190 − 595

        // Der Storno der einen Rechnung gibt nur ihre Anzahlung frei
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$festA['id']}/cancel")->assertCreated();
        $neu = $this->convert($a['id'], 'rechnung');
        $this->assertSame([$advA['id']], array_column($neu['deductions'], 'document_id'));
        $this->assertSame('595.00', $this->as(Role::Buchhaltung)->getJson("/api/documents/{$festB['id']}")->json('deduction_gross'));
    }

    public function test_abweichender_steuersatz_zwischen_anzahlung_und_rechnung_geht_auf(): void
    {
        $ab = $this->angebot([
            ['title' => 'Fahrt', 'quantity' => 1, 'unit' => 'Fahrt', 'unit_price' => '1000', 'tax_rate' => 19],
            ['title' => 'Transfer', 'quantity' => 1, 'unit' => 'Fahrt', 'unit_price' => '200', 'tax_rate' => 7],
        ]);
        $this->anzahlung($ab['id'], 50);   // 595 € (19 %) + 107 € (7 %) = 702 €
        $schluss = $this->convert($ab['id'], 'rechnung');

        // Die Leistung ändert sich: nur noch Nahverkehr zu 7 %, kein 19-%-Anteil mehr
        $this->as(Role::Buchhaltung)->putJson("/api/documents/{$schluss['id']}", [
            'customer_id' => $this->customer->id, 'service_date_from' => '2027-05-10', 'service_date_to' => '2027-05-10',
            'lines' => [['title' => 'Transfer', 'quantity' => 1, 'unit' => 'Fahrt', 'unit_price' => '1000', 'tax_rate' => 7]],
        ])->assertOk();
        $fest = $this->finalize($schluss['id']);

        // 1070 € brutto abzüglich 702 € Anzahlung: Der Abzug nennt seine eigenen Sätze (19 % und 7 %)
        $this->assertSame('1070.00', $fest['gross_total']);
        $this->assertSame('702.00', $fest['deduction_gross']);
        $this->assertSame('368.00', $fest['payable_total']);
        $this->assertSame(['19.00', '7.00'], array_column($fest['deductions'][0]['rates'], 'rate'));
        $this->assertSame('500.00', $fest['deductions'][0]['rates'][0]['net']);
    }

    public function test_hinweis_rueckzahlung_offen_bei_stornierter_bezahlter_anzahlung(): void
    {
        $ab = $this->angebot();
        $anzahlung = $this->anzahlung($ab['id'], 30);
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$anzahlung['id']}/cancel")->assertCreated();

        $schluss = $this->convert($ab['id'], 'rechnung');
        $this->assertSame([], $schluss['deductions']);   // zählt beim Abzug nie

        $hint = fn () => $this->as(Role::Buchhaltung)->getJson("/api/documents/{$schluss['id']}")->json('advance_check.refunds');
        $this->assertSame([['document_id' => $anzahlung['id'], 'type' => 'anzahlung', 'number' => $anzahlung['number'], 'amount' => '357.00']], $hint());

        // Nach der Rückzahlung ist der Hinweis weg; er blockiert das Festschreiben nie
        $this->pay($anzahlung['id'], '357.00', 'rueckzahlung')->assertCreated();
        $this->assertSame([], $hint());
        $this->finalize($schluss['id']);
    }

    public function test_die_auftragsbestaetigung_zeigt_den_zahlstand_der_anzahlung(): void
    {
        $ab = $this->angebot();
        $anzahlung = $this->anzahlung($ab['id'], 30, '0');
        $state = fn () => $this->as(Role::Buchhaltung)->getJson("/api/documents/{$ab['id']}")->assertOk()->json('existing_followups.anzahlung');

        $this->assertSame(['offen', '357.00', '0.00'], [$state()['payment']['state'], $state()['payment']['open'], $state()['payment']['paid']]);
        $this->assertSame($anzahlung['id'], $state()['id']);

        $this->pay($anzahlung['id'], '100.00')->assertCreated();
        $this->assertSame(['teilweise', '257.00'], [$state()['payment']['state'], $state()['payment']['open']]);

        $this->pay($anzahlung['id'], '257.00')->assertCreated();
        $this->assertSame('bezahlt', $state()['payment']['state']);
    }

    public function test_storno_der_schlussrechnung_spiegelt_den_abzug(): void
    {
        $angebot = $this->angebot();
        $this->anzahlung($angebot['id']);
        $schluss = $this->finalize($this->convert($angebot['id'], 'rechnung')['id']);

        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$schluss['id']}/cancel")
            ->assertCreated()
            ->assertJsonPath('gross_total', '-1190.00')
            ->assertJsonPath('deduction_gross', '-357.00')
            ->assertJsonPath('payable_total', '-833.00');
    }

    public function test_anzahlungen_ueber_dem_rechnungsbetrag_ergeben_ein_guthaben(): void
    {
        $angebot = $this->angebot();
        $this->anzahlung($angebot['id'], 100);
        $schluss = $this->convert($angebot['id'], 'rechnung');

        // Die Leistung wird nachträglich gekürzt: Die Anzahlung (1190 €) übersteigt jetzt den Rechnungsbetrag.
        $this->as(Role::Buchhaltung)->putJson("/api/documents/{$schluss['id']}", [
            'customer_id' => $this->customer->id, 'service_date_from' => '2027-05-10', 'service_date_to' => '2027-05-10',
            'lines' => [['title' => 'Busfahrt', 'quantity' => 1, 'unit' => 'Fahrt', 'unit_price' => '500', 'tax_rate' => 19]],
        ])->assertOk();

        $fest = $this->finalize($schluss['id']);

        $this->assertSame('-595.00', $fest['payable_total']);        // 595 − 1190
        $this->assertSame('guthaben', $fest['payment']['state']);
        $this->assertSame('595.00', $fest['payment']['credit']);
        $this->assertSame('0.00', $fest['payment']['open']);

        // Auf ein Guthaben geht nichts ein; zurückgezahlt wird höchstens das Guthaben.
        $this->pay($fest['id'], '1.00')->assertUnprocessable();
        $this->pay($fest['id'], '595.01', 'rueckzahlung')->assertUnprocessable();
        $this->pay($fest['id'], '100.00', 'rueckzahlung')->assertCreated()
            ->assertJsonPath('summary.state', 'guthaben')->assertJsonPath('summary.credit', '495.00');
        $this->pay($fest['id'], '495.00', 'rueckzahlung')->assertCreated()
            ->assertJsonPath('summary.state', 'bezahlt')->assertJsonPath('summary.credit', '0.00');

        // Eine gebuchte Rückzahlung lässt sich als Fehlbuchung zurücknehmen.
        $id = $this->as(Role::Buchhaltung)->getJson("/api/documents/{$fest['id']}/payments")->json('payments.0.id');
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$fest['id']}/payments/{$id}/cancel", ['reason' => 'Irrtum'])->assertOk();
    }

    public function test_nach_dem_storno_einer_rechnung_mit_zurueckgezahltem_guthaben_kann_das_geld_wieder_eingehen(): void
    {
        $ab = $this->angebot();
        $this->anzahlung($ab['id'], 100);
        $schluss = $this->convert($ab['id'], 'rechnung');
        $this->as(Role::Buchhaltung)->putJson("/api/documents/{$schluss['id']}", [
            'customer_id' => $this->customer->id, 'service_date_from' => '2027-05-10', 'service_date_to' => '2027-05-10',
            'lines' => [['title' => 'Busfahrt', 'quantity' => 1, 'unit' => 'Fahrt', 'unit_price' => '500', 'tax_rate' => 19]],
        ])->assertOk();
        $this->finalize($schluss['id']);
        $this->pay($schluss['id'], '595.00', 'rueckzahlung')->assertCreated();
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$schluss['id']}/cancel")->assertCreated();

        $this->pay($schluss['id'], '595.01')->assertUnprocessable();
        $this->pay($schluss['id'], '595.00')->assertCreated();
    }

    // ---------- Teilweise bezahlt: nur mit ausdrücklicher Zustimmung ----------

    public function test_mit_haekchen_wird_nur_der_bezahlte_betrag_abgezogen_und_die_anzahlung_ist_erledigt(): void
    {
        $ab = $this->angebot();
        $anzahlung = $this->anzahlung($ab['id'], 30, '100.00');
        DB::table('documents')->where('id', $anzahlung['id'])->update(['due_date' => now()->subDay()->toDateString()]);
        $schluss = $this->convert($ab['id'], 'rechnung');
        $this->assertStringContainsString('Nur den bezahlten Betrag abziehen', $this->blocked($schluss['id']));

        $fest = $this->as(Role::Buchhaltung)->postJson("/api/documents/{$schluss['id']}/finalize", ['accept_partial_advance' => true, 'without_trip_values' => true])
            ->assertOk()->json();

        $this->assertSame('100.00', $fest['deduction_gross']);
        $this->assertSame('1090.00', $fest['payable_total']);
        $this->as(Role::Buchhaltung)->getJson("/api/documents/{$anzahlung['id']}")->assertOk()
            ->assertJsonPath('payment.state', 'erledigt')->assertJsonPath('payment.open', '0.00')
            ->assertJsonPath('payment.overdue', false)->assertJsonPath('payment.settled_by.number', $fest['number']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'advance_partial_accepted', 'auditable_id' => $fest['id']]);

        $list = $this->as(Role::Buchhaltung)->getJson('/api/documents?type=anzahlung')->assertOk();
        $list->assertJsonPath('data.0.payment.state', 'erledigt');

        // Erst der Storno der Rechnung macht den Rest wieder offen.
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$fest['id']}/cancel")->assertCreated();
        $this->as(Role::Buchhaltung)->getJson("/api/documents/{$anzahlung['id']}")
            ->assertJsonPath('payment.state', 'teilweise')->assertJsonPath('payment.open', '257.00');
    }

    public function test_das_haekchen_hilft_nicht_bei_unbezahlter_anzahlung(): void
    {
        $ab = $this->angebot();
        $this->finalize($this->convert($ab['id'], 'anzahlung')['id']);

        $this->assertStringContainsString('noch nicht bezahlt', $this->blocked($this->convert($ab['id'], 'rechnung')['id'], ['accept_partial_advance' => true]));
    }

    public function test_schlussrechnung_ohne_anzahlung_zahlt_den_vollen_betrag(): void
    {
        $angebot = $this->angebot();

        $fest = $this->finalize($this->convert($angebot['id'], 'rechnung')['id']);

        $this->assertSame('1190.00', $fest['gross_total']);
        $this->assertSame('1190.00', $fest['payable_total']);
        $this->assertSame('0.00', $fest['deduction_gross']);
    }

    public function test_normale_belege_haben_den_zahlbetrag_gleich_brutto(): void
    {
        $angebot = $this->angebot();

        $this->assertSame('1190.00', $angebot['payable_total']);
    }

    // ---------- Abgezogen wird nur, was eingegangen ist ----------

    public function test_unbezahlte_anzahlung_wird_nicht_abgezogen_und_sperrt_das_festschreiben(): void
    {
        $ab = $this->angebot();
        $anzahlung = $this->finalize($this->convert($ab['id'], 'anzahlung')['id']);
        $schluss = $this->convert($ab['id'], 'rechnung');

        $this->assertSame([], $schluss['deductions']);
        $message = $this->blocked($schluss['id']);
        $this->assertStringContainsString($anzahlung['number'], $message);
        $this->assertStringContainsString('noch nicht bezahlt', $message);
    }

    public function test_entwurf_einer_anzahlung_sperrt_das_festschreiben(): void
    {
        $ab = $this->angebot();
        $this->convert($ab['id'], 'anzahlung');

        $this->assertStringContainsString('Entwurf', $this->blocked($this->convert($ab['id'], 'rechnung')['id']));
    }

    public function test_teilweise_bezahlte_anzahlung_sperrt_das_festschreiben(): void
    {
        $ab = $this->angebot();
        $this->anzahlung($ab['id'], 30, '100.00');
        $schluss = $this->convert($ab['id'], 'rechnung');

        $this->assertSame('100.00', $schluss['deduction_gross']);
        $this->assertStringContainsString('100,00 €', $this->blocked($schluss['id']));
    }

    public function test_abzug_folgt_den_zahlungen_minus_rueckzahlungen(): void
    {
        $ab = $this->angebot();
        $anzahlung = $this->anzahlung($ab['id']);
        $this->pay($anzahlung['id'], '357.00', 'rueckzahlung')->assertCreated();

        $this->assertSame([], $this->convert($ab['id'], 'rechnung')['deductions']);
    }

    public function test_abzug_je_steuersatz_anteilig_zum_eingang(): void
    {
        $ab = $this->angebot([
            ['title' => 'Fahrt', 'quantity' => 1, 'unit' => 'Fahrt', 'unit_price' => '1000', 'tax_rate' => 19],
            ['title' => 'Transfer', 'quantity' => 1, 'unit' => 'Fahrt', 'unit_price' => '200', 'tax_rate' => 7],
        ]);
        // Anzahlung 50 %: 595,00 € (19 %) + 107,00 € (7 %) = 702,00 €, davon die Hälfte bezahlt.
        $this->anzahlung($ab['id'], 50, '351.00');

        $d = $this->convert($ab['id'], 'rechnung')['deductions'][0];

        $this->assertEquals([
            ['rate' => '19.00', 'net' => '250.00', 'tax' => '47.50', 'gross' => '297.50'],
            ['rate' => '7.00', 'net' => '50.00', 'tax' => '3.50', 'gross' => '53.50'],
        ], $d['rates']);
        $this->assertSame(['300.00', '51.00', '351.00', '702.00'], [$d['net'], $d['tax'], $d['gross'], $d['billed']]);
    }

    public function test_rundung_je_steuersatz_geht_auf_den_cent_auf(): void
    {
        $ab = $this->angebot([
            ['title' => 'Fahrt', 'quantity' => 1, 'unit' => 'Fahrt', 'unit_price' => '1000', 'tax_rate' => 19],
            ['title' => 'Transfer', 'quantity' => 1, 'unit' => 'Fahrt', 'unit_price' => '200', 'tax_rate' => 7],
        ]);
        $this->anzahlung($ab['id'], 50, '100.01');

        $d = $this->convert($ab['id'], 'rechnung')['deductions'][0];

        $cents = fn (string $v) => (int) round($v * 100);
        $this->assertSame('100.01', $d['gross']);
        $this->assertSame(10001, $cents($d['net']) + $cents($d['tax']));
        $this->assertSame(10001, array_sum(array_map(fn ($r) => $cents($r['gross']), $d['rates'])));
    }

    public function test_entwurf_zeigt_beim_oeffnen_den_neuen_zahlungsstand(): void
    {
        $ab = $this->angebot();
        $anzahlung = $this->finalize($this->convert($ab['id'], 'anzahlung')['id']);
        $schluss = $this->convert($ab['id'], 'rechnung');
        $this->pay($anzahlung['id'], '357.00')->assertCreated();

        $this->as(Role::Buchhaltung)->getJson("/api/documents/{$schluss['id']}")
            ->assertOk()->assertJsonPath('deduction_gross', '357.00')->assertJsonPath('payable_total', '833.00')
            ->assertJsonPath('advance_check.open', []);
    }

    // ---------- Abgezogene Anzahlungen sind gesperrt ----------

    public function test_abgezogene_anzahlung_ist_bis_zum_storno_der_rechnung_gesperrt(): void
    {
        $ab = $this->angebot();
        $anzahlung = $this->anzahlung($ab['id']);
        $schluss = $this->finalize($this->convert($ab['id'], 'rechnung')['id']);

        $payment = $this->as(Role::Buchhaltung)->getJson("/api/documents/{$anzahlung['id']}/payments")->json('payments.0.id');

        $this->pay($anzahlung['id'], '10.00', 'rueckzahlung')->assertUnprocessable()
            ->assertJsonPath('errors.amount.0', fn (string $m) => str_contains($m, $schluss['number']));
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$anzahlung['id']}/payments/{$payment}/cancel", ['reason' => 'Irrtum'])
            ->assertUnprocessable();
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$anzahlung['id']}/cancel")->assertUnprocessable();

        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$schluss['id']}/cancel")->assertCreated();

        $this->pay($anzahlung['id'], '10.00', 'rueckzahlung')->assertCreated();
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$anzahlung['id']}/cancel")->assertCreated();
    }

    // ---------- Rechnung aus der Auftragsbestätigung ----------

    public function test_rechnung_uebernimmt_kunde_positionen_und_reisedaten_des_auftrags(): void
    {
        $ab = $this->angebot();

        $r = $this->convert($ab['id'], 'rechnung');

        $this->assertSame(['rechnung', 'entwurf', $ab['id']], [$r['type'], $r['status'], $r['source_id']]);
        $this->assertSame($this->customer->id, $r['customer_id']);
        $this->assertSame('2027-05-10', $r['service_date_from']);
        $this->assertSame('Busfahrt', $r['lines'][0]['title']);
        $this->as(Role::Buchhaltung)->getJson("/api/documents/{$ab['id']}")
            ->assertJsonPath('existing_followups.rechnung.id', $r['id']);
        // Keine zweite Rechnung neben dem Entwurf
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$ab['id']}/convert", ['type' => 'rechnung'])->assertUnprocessable();
    }

    public function test_nach_der_rechnung_gibt_es_keine_anzahlung_mehr(): void
    {
        $ab = $this->angebot();
        $this->finalize($this->convert($ab['id'], 'rechnung')['id']);

        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$ab['id']}/convert", ['type' => 'anzahlung'])->assertUnprocessable();
    }

    public function test_anzahlungsentwurf_von_vor_der_rechnung_laesst_sich_danach_nicht_festschreiben(): void
    {
        $ab = $this->angebot();
        $rechnung = $this->convert($ab['id'], 'rechnung');
        $anzahlung = $this->convert($ab['id'], 'anzahlung');
        // Nur ein Entwurf, der nach der Rechnung übrig bleibt, ist hier möglich (die Rechnung selbst wäre sonst gesperrt).
        DB::table('documents')->where('id', $anzahlung['id'])->update(['journey_id' => null, 'source_id' => null]);
        $this->finalize($rechnung['id']);
        DB::table('documents')->where('id', $anzahlung['id'])->update(['journey_id' => $ab['journey_id'], 'source_id' => $ab['id']]);

        $this->assertStringContainsString('abgerechnet', $this->blocked($anzahlung['id']));
    }

    public function test_auch_mit_reise_entsteht_die_rechnung_aus_der_auftragsbestaetigung_und_zieht_ab(): void
    {
        $ab = $this->angebot();
        $this->anzahlung($ab['id']);

        $r = $this->finalize($this->convert($ab['id'], 'rechnung')['id']);

        $this->assertSame($ab['journey_id'], $r['journey_id']);
        $this->assertSame('833.00', $r['payable_total']);
    }

    // ---------- Neuer Beleg ----------

    public function test_anzahlungsrechnung_entsteht_nur_aus_der_auftragsbestaetigung(): void
    {
        $this->as(Role::Buchhaltung)->postJson('/api/documents', [
            'type' => 'anzahlung', 'customer_id' => $this->customer->id,
            'lines' => [['title' => 'Anzahlung', 'quantity' => 1, 'unit' => 'pauschal', 'unit_price' => '100', 'tax_rate' => 19]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['type']);
    }

    private function offeneAuftraege(): array
    {
        return $this->as(Role::Disponent)->getJson("/api/documents/open-orders?customer_id={$this->customer->id}")->assertOk()->json();
    }

    public function test_offene_auftraege_eines_kunden_bis_zur_festgeschriebenen_rechnung(): void
    {
        $ab = $this->angebot();
        $this->assertSame([[$ab['id'], null]], array_map(fn (array $o) => [$o['id'], $o['invoice_draft_id']], $this->offeneAuftraege()));

        $r = $this->convert($ab['id'], 'rechnung');
        $this->assertSame($r['id'], $this->offeneAuftraege()[0]['invoice_draft_id']);

        $this->finalize($r['id']);
        $this->assertSame([], $this->offeneAuftraege());
    }

    public function test_auftrag_einer_abgesagten_reise_ist_nicht_offen(): void
    {
        $ab = $this->angebot();
        $journey = Journey::create(['title' => 'Salzburg', 'customer_id' => $this->customer->id]);
        $journey->forceFill(['cancelled_on' => now()->toDateString()])->save();
        DB::table('documents')->where('id', $ab['id'])->update(['journey_id' => $journey->id]);

        $this->assertSame([], $this->offeneAuftraege());
    }
}
