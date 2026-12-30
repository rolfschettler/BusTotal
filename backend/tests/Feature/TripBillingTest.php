<?php

namespace Tests\Feature;

use App\Enums\DocumentType;
use App\Enums\Role;
use App\Enums\TripOrderStatus;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\Document;
use App\Models\Journey;
use App\Models\JourneySection;
use App\Models\PricingSetting;
use App\Models\TripOrder;
use App\Models\TripOrderTime;
use App\Models\User;
use App\Services\DocumentPdf;
use App\Services\DocumentService;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesTripOrders;
use Tests\TestCase;

/** Etappe 4b: gefahrene Werte aus der Rückerfassung in die eine Rechnung des Auftrags. */
class TripBillingTest extends TestCase
{
    use MakesTripOrders, RefreshDatabase;

    private Customer $customer;

    private Journey $journey;

    private JourneySection $section;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(SettingsSeeder::class);
        PricingSetting::current()->update(['empty_km_percent' => 50]);
        CompanySetting::current()->update([
            'name' => 'Busreisen Muster GmbH', 'street' => 'Hafenstr. 5', 'postal_code' => '20457', 'city' => 'Hamburg', 'country' => 'DE',
            'phone' => '040 123456', 'email' => 'rechnung@muster.test', 'tax_number' => '12/345/67890', 'vat_id' => 'DE123456789',
            'iban' => 'DE02120300000000202051', 'payment_term_days' => 14,
        ]);
        $this->customer = Customer::factory()->create([
            'company_name' => 'Reisebüro Sonnenschein', 'email' => 'einkauf@sonnenschein.test', 'street' => 'Hauptstr. 1',
            'postal_code' => '80331', 'city' => 'München', 'country' => 'DE',
        ]);
        $this->journey = Journey::create(['title' => 'Wien', 'customer_id' => $this->customer->id]);
        $this->section = $this->journey->sections()->create(['position' => 1, 'kind' => 'hinfahrt', 'title' => 'München – Wien']);
    }

    private function as(Role $role): static
    {
        return $this->actingAs(User::factory()->create(['role' => $role]), 'sanctum');
    }

    /** Auftrag mit 530 km zu 2,00 € (1060 € netto) und einem Fahrtauftrag; liefert die ID der Auftragsbestätigung. */
    private function order(string $mode = 'fest'): string
    {
        $documents = app(DocumentService::class);
        $offer = $documents->createDraft(DocumentType::Angebot, [
            'customer_id' => $this->customer->id, 'service_date_from' => '2020-05-10', 'service_date_to' => '2020-05-10', 'price_mode' => $mode,
        ], [[
            'title' => 'Fahrstrecke', 'quantity' => '530', 'unit' => 'km', 'unit_price' => '2.00', 'tax_rate' => 19,
            'journey_section_id' => $this->section->id, 'vehicle_type' => 'reisebus',
        ]], $this->journey->id);
        $confirmation = $documents->finalize($documents->convert($documents->finalize($offer), DocumentType::Auftragsbestaetigung));

        TripOrder::query()->delete();
        $this->tripOrder(1);

        return $confirmation->id;
    }

    private function tripOrder(int $bus, array $over = []): TripOrder
    {
        return $this->makeTripOrder($over + [
            'status' => TripOrderStatus::Ausgegeben, 'bus_no' => $bus, 'journey_id' => $this->journey->id, 'journey_section_id' => $this->section->id,
            'date_from' => '2020-05-10', 'date_to' => '2020-05-12', 'route' => ['trip' => ['loaded_km' => 500, 'empty_km' => 60]],
        ]);
    }

    /** Rückerfassung eintragen und erledigen: 30 km leer hin und zurück, dazwischen mit Gästen. */
    private function drive(int $loaded = 560, array $extras = [], array $costs = [], ?TripOrder $order = null): TripOrder
    {
        $order ??= TripOrder::firstOrFail();
        $km = 1000;
        foreach ([[null, 0], ['betriebshof', 30], ['befoerderung', $loaded], ['betriebshof', 30]] as $i => [$leg, $driven]) {
            $km += $driven;
            $order->times()->create(['position' => $i + 1, 'event' => "Zeile $i", 'km' => $km, 'leg' => $leg, 'trip_order_leg_id' => $order->legs()->value('id')]);
        }
        foreach ($extras as $i => $e) {
            $order->extras()->create($e + ['position' => $i + 1, 'title' => 'Sonderfahrt', 'amount' => '119.00', 'payment' => 'rechnung', 'tax_rate' => 19]);
        }
        foreach ($costs as $i => $c) {
            $order->costs()->create($c + ['position' => $i + 1, 'category' => 'parken', 'amount' => '24.00', 'charge_customer' => true]);
        }
        $order->forceFill(['status' => TripOrderStatus::Erledigt])->save();

        return $order;
    }

    private function invoice(string $confirmationId): array
    {
        return $this->as(Role::Buchhaltung)->postJson("/api/documents/{$confirmationId}/convert", ['type' => 'rechnung'])
            ->assertCreated()->json();
    }

    private function show(string $id): array
    {
        return $this->as(Role::Buchhaltung)->getJson("/api/documents/{$id}")->assertOk()->json();
    }

    private function take(string $id, array $suggestion, array $more = [])
    {
        return $this->as(Role::Disponent)->postJson("/api/documents/{$id}/trip-lines", ['ref' => $suggestion['ref']] + $more);
    }

    private function finalize(string $id, array $body = [])
    {
        return $this->as(Role::Buchhaltung)->postJson("/api/documents/{$id}/finalize", $body);
    }

    private function html(string $id): string
    {
        return app(DocumentPdf::class)->html(Document::findOrFail($id));
    }

    public function test_die_preisart_geht_vom_angebot_bis_in_die_rechnung_und_steht_im_pdf(): void
    {
        $confirmation = $this->order('km');
        $this->assertStringContainsString('Abrechnung nach gefahrenen Kilometern', $this->html($confirmation));

        $invoice = $this->invoice($confirmation);
        $this->assertSame('km', $invoice['price_mode']);
        $this->assertStringNotContainsString('Abrechnung nach gefahrenen Kilometern', $this->html($invoice['id']));

        $other = $this->as(Role::Buchhaltung)->postJson('/api/documents', ['type' => 'angebot', 'service_date_from' => '2027-05-10', 'service_date_to' => '2027-05-10', 'lines' => []])
            ->assertCreated()->json('id');
        $this->assertStringContainsString('Festpreis', $this->html($other));
        $this->as(Role::Buchhaltung)->putJson("/api/documents/{$other}", ['price_mode' => 'egal', 'service_date_from' => '2027-05-10', 'service_date_to' => '2027-05-10', 'lines' => []])
            ->assertUnprocessable()->assertJsonValidationErrors(['price_mode']);
    }

    public function test_ohne_kilometerposition_steht_der_hinweis_nur_am_feld_preis(): void
    {
        $confirmation = $this->order('km');
        $this->drive(600);
        $id = $this->invoice($confirmation)['id'];
        $line = Document::findOrFail($id)->lines()->firstOrFail();

        $line->forceFill(['unit' => 'pauschal'])->save();
        $this->assertSame([], $this->show($id)['trip_check']['hints']);

        // Es gibt Kilometer, aber nur für einen anderen Bus: Das kann das Feld nicht wissen
        $line->forceFill(['unit' => 'km', 'vehicle_type' => 'minibus'])->save();
        $this->assertStringContainsString('nicht genau eine Position', $this->show($id)['trip_check']['hints'][0]);
    }

    public function test_beim_festpreis_kommen_nur_zusatzleistungen_und_kosten_dazu(): void
    {
        $confirmation = $this->order();
        $this->drive(600, [[]], [[], ['category' => 'maut', 'charge_customer' => false]]);
        $invoice = $this->invoice($confirmation);

        $suggestions = $invoice['trip_check']['suggestions'];
        $this->assertSame(['extra', 'cost'], array_column($suggestions, 'kind'));
        $this->assertSame(['100.00', '20.17'], array_column($suggestions, 'net'));

        $this->take($invoice['id'], $suggestions[0])->assertOk();
        $after = $this->take($invoice['id'], $suggestions[1])->assertOk()->json();
        $this->assertSame([], $after['trip_check']['suggestions']);
        $this->assertCount(3, $after['lines']);
        $this->assertSame('1180.17', $after['net_total']);
        $this->take($invoice['id'], $suggestions[0])->assertUnprocessable();

        // Speichern behält die Herkunft; eine entfernte Position wird wieder vorgeschlagen.
        $lines = array_slice($after['lines'], 0, 2);
        $saved = $this->as(Role::Buchhaltung)->putJson("/api/documents/{$invoice['id']}", [
            'customer_id' => $this->customer->id, 'service_date_from' => '2020-05-10', 'service_date_to' => '2020-05-10', 'lines' => $lines,
        ])->assertOk()->json();
        $this->assertSame(['cost'], array_column($saved['trip_check']['suggestions'], 'kind'));
    }

    public function test_nach_kilometern_wird_in_beide_richtungen_gerechnet(): void
    {
        $confirmation = $this->order('km');
        $order = $this->drive(560);   // 560 mit Gästen + 60 leer zu 50 % = 590 km
        $invoice = $this->invoice($confirmation);

        $km = $invoice['trip_check']['suggestions'][0];
        $this->assertSame('km', $km['kind']);
        $this->assertSame('120.00', $km['net']);
        $after = $this->take($invoice['id'], $km)->assertOk()->json();
        $this->assertSame(590.0, (float) $after['lines'][0]['quantity']);
        $this->assertSame('1180.00', $after['net_total']);
        $this->assertStringContainsString('590 km statt 530 km', $after['lines'][0]['description']);
        $this->assertSame([], $after['trip_check']['suggestions']);

        // Weniger gefahren: 440 + 30 = 470 km
        $this->as(Role::Buchhaltung)->deleteJson("/api/documents/{$invoice['id']}")->assertOk();
        $order->times()->where('position', 3)->update(['km' => 1470]);
        $order->times()->where('position', 4)->update(['km' => 1500]);
        $less = $this->invoice($confirmation)['trip_check']['suggestions'][0];
        $this->assertSame('-120.00', $less['net']);
    }

    public function test_festschreiben_rechnet_die_fahrt_ab_und_bucht_bar_bezahltes(): void
    {
        $confirmation = $this->order();
        $order = $this->drive(extras: [['payment' => 'bar']]);
        $invoice = $this->invoice($confirmation);
        $draft = $this->take($invoice['id'], $invoice['trip_check']['suggestions'][0])->assertOk()->json();
        $this->assertSame('119.00', $draft['cash_paid']);
        $this->assertStringContainsString('abzüglich bereits bar bezahlt', $this->html($invoice['id']));

        $done = $this->finalize($invoice['id'])->assertOk()->json();
        $this->assertSame('1380.40', $done['payable_total']);   // 1160 € netto
        $this->assertSame('teilweise', $done['payment']['state']);
        $this->assertSame('119.00', $done['payment']['paid']);
        $this->assertSame('1261.40', $done['payment']['open']);
        $this->assertDatabaseHas('document_payments', ['document_id' => $invoice['id'], 'method' => 'bar', 'from_trip' => true]);

        $order->refresh();
        $this->assertSame('abgerechnet', $order->billing_status);
        $this->assertSame($invoice['id'], $order->billing_document_id);
        $this->as(Role::Disponent)->postJson("/api/trip-orders/{$order->id}/report/reopen")->assertUnprocessable();

        // Der Storno gibt alles wieder frei, die neue Rechnung bietet es erneut an.
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$invoice['id']}/cancel")->assertCreated();
        $order->refresh();
        $this->assertSame('offen', $order->billing_status);
        $this->assertNull($order->billing_document_id);
        $this->assertDatabaseMissing('document_payments', ['document_id' => $invoice['id'], 'cancelled_at' => null]);
        $again = $this->invoice($confirmation);
        $this->assertCount(1, $again['trip_check']['suggestions']);
    }

    public function test_bar_bezahltes_steht_auch_in_der_e_rechnung(): void
    {
        $this->customer->update(['einvoice' => true]);
        $confirmation = $this->order();
        $this->drive(extras: [['payment' => 'bar']]);
        $invoice = $this->invoice($confirmation);
        $this->take($invoice['id'], $invoice['trip_check']['suggestions'][0])->assertOk();
        $this->finalize($invoice['id'])->assertOk();

        $xml = $this->as(Role::Buchhaltung)->get("/api/documents/{$invoice['id']}/einvoice")->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<ram:TotalPrepaidAmount>119(\.00)?</', $xml);
        $this->assertMatchesRegularExpression('/<ram:DuePayableAmount>1261\.40?</', $xml);
    }

    public function test_eine_nicht_erfasste_fahrt_haelt_das_festschreiben_an(): void
    {
        $invoice = $this->invoice($this->order());
        $this->assertCount(1, $invoice['trip_check']['open_orders']);
        $this->assertNull($invoice['trip_check']['open_orders'][0]['report_from']);

        // Kommt die Fahrt erst noch, nennt die Rechnung den Tag, ab dem sie sich erfassen lässt
        TripOrder::query()->update(['date_from' => '2099-01-30', 'date_to' => '2099-01-30']);
        $this->as(Role::Buchhaltung)->getJson("/api/documents/{$invoice['id']}")->assertJsonPath('trip_check.open_orders.0.report_from', '2099-01-30');
        TripOrder::query()->update(['date_from' => '2020-05-10', 'date_to' => '2020-05-12']);

        $this->finalize($invoice['id'])->assertUnprocessable()->assertJsonValidationErrors(['trips']);
        $this->finalize($invoice['id'], ['without_trip_values' => true])->assertOk();

        // Die Fahrt gehört zur Rechnung, bleibt aber offen und lässt sich noch erfassen.
        $order = TripOrder::firstOrFail();
        $this->assertSame($invoice['id'], $order->billing_document_id);
        $this->assertSame('offen', $order->billing_status);
        $this->drive();
        $this->assertDatabaseHas('audit_logs', ['event' => 'billed_without_trip_values', 'auditable_id' => $invoice['id']]);
    }

    /** Rückerfasste Leistungen gehen nicht verloren: übernehmen oder ausdrücklich weglassen. */
    public function test_fehlt_etwas_aus_der_rueckerfassung_haelt_das_festschreiben_an(): void
    {
        $confirmation = $this->order();
        $this->drive(560, [[]]);
        $invoice = $this->invoice($confirmation);
        $this->assertCount(1, $invoice['trip_check']['suggestions']);

        $errors = $this->finalize($invoice['id'])->assertUnprocessable()->json('errors.trips');
        $this->assertStringContainsString('fehlt noch in der Rechnung: Sonderfahrt', $errors[0]);

        $this->take($invoice['id'], $invoice['trip_check']['suggestions'][0])->assertOk();
        $done = $this->finalize($invoice['id'])->assertOk()->json();
        $this->assertCount(2, $done['lines']);
    }

    public function test_der_fahrtauftrag_fuehrt_direkt_zur_rechnung(): void
    {
        $confirmation = $this->order();
        $trip = TripOrder::firstOrFail();
        $trip->forceFill(['document_id' => $confirmation, 'date_from' => '2020-05-10', 'date_to' => '2020-05-10'])->save();
        $show = fn () => $this->as(Role::Disponent)->getJson("/api/trip-orders/$trip->id")->assertOk();

        $show()->assertJsonPath('invoice', null)->assertJsonPath('invoice_from', $confirmation);

        // Steht die Fahrt noch bevor, führt der Weg weiter über die Auftragsbestätigung
        $trip->forceFill(['date_from' => now()->addDays(5), 'date_to' => now()->addDays(5)])->save();
        $show()->assertJsonPath('invoice_from', null);
        $trip->forceFill(['date_from' => '2020-05-10', 'date_to' => '2020-05-10'])->save();

        // Die angebotene Taste funktioniert, danach steht dort der Entwurf
        $draft = $this->postJson("/api/documents/$confirmation/convert", ['type' => 'rechnung'])->assertSuccessful()->json('id');
        $show()->assertJsonPath('invoice.id', $draft)->assertJsonPath('invoice.number', null)->assertJsonPath('invoice_from', null)->assertJsonPath('invoice_buses', 1);
        $this->tripOrder(2);
        $show()->assertJsonPath('invoice_buses', 2);
    }

    public function test_fehlende_betraege_und_sammelrechnung(): void
    {
        $confirmation = $this->order();
        $this->drive(extras: [['payment' => 'bar', 'amount' => null]], costs: [['amount' => null]]);
        $this->tripOrder(2, ['collective_only' => true]);
        $invoice = $this->invoice($confirmation);

        // Der Bus der Sammelrechnung zählt nicht: nichts offen
        $this->assertSame([], $invoice['trip_check']['open_orders']);
        [$cash, $cost] = $invoice['trip_check']['suggestions'];
        $this->assertFalse($cash['takeable']);
        $this->take($invoice['id'], $cash)->assertUnprocessable();
        $this->take($invoice['id'], $cost)->assertUnprocessable();
        $this->assertSame('1070.00', $this->take($invoice['id'], $cost, ['price' => 11.9])->assertOk()->json('net_total'));
    }

    public function test_die_rechnung_erfasst_alle_auftraege_ihrer_reise_und_keine_andere(): void
    {
        $confirmation = $this->order();
        $this->drive();
        $second = $this->drive(order: $this->tripOrder(2));
        $other = $this->tripOrder(3, ['journey_id' => Journey::create(['title' => 'Rom'])->id, 'journey_section_id' => null]);
        $invoice = $this->invoice($confirmation);

        $this->assertSame([], $invoice['trip_check']['open_orders']);
        $this->finalize($invoice['id'])->assertOk();
        $this->assertSame('abgerechnet', $second->refresh()->billing_status);
        $this->assertNull($other->refresh()->billing_document_id);
    }

    public function test_kilometer_zwischen_zwei_strecken_werden_nicht_berechnet(): void
    {
        $confirmation = $this->order('km');
        $order = TripOrder::firstOrFail();
        $back = $this->journey->sections()->create(['position' => 2, 'kind' => 'rueckfahrt', 'title' => 'Wien – München']);
        $leg = $order->legs()->make();
        $leg->forceFill(['journey_section_id' => $back->id, 'vehicle_type' => 'reisebus', 'bus_no' => 1, 'position' => 2, 'title' => 'Wien – München', 'from_depot' => false])->save();
        $this->drive(300);   // 300 mit Gästen + 60 leer zu 50 % = 330
        // 80 km in Wien ohne Auftrag, dann 260 km zurück mit Gästen
        $order->times()->create(['position' => 5, 'event' => 'Abfahrt', 'km' => 1440, 'trip_order_leg_id' => $leg->id]);
        $order->times()->create(['position' => 6, 'event' => 'Ende', 'km' => 1700, 'leg' => 'befoerderung', 'trip_order_leg_id' => $leg->id]);

        // Hinfahrt 330 statt 530 km zu 2,00 €. Die 80 km dazwischen stehen nirgends.
        $check = $this->invoice($confirmation)['trip_check'];
        $this->assertSame('-400.00', $check['suggestions'][0]['net']);
        $this->assertStringContainsString('gefahren 330 km', $check['suggestions'][0]['detail']);
    }

    public function test_fahrt_ins_ausland_wird_nach_kilometern_aufgeteilt(): void
    {
        $confirmation = $this->order();
        // 560 km mit Gästen (ohne 2 × 30 km Betriebshof), davon 420 km in Österreich
        $order = $this->drive();
        // Eine Bereitstellung ohne km-Stand stört die Rechnung nicht (die geplante Leerfahrt würde sonst zählen, hier absichtlich falsch)
        $order->times()->where('position', '>', 1)->increment('position');
        $order->times()->create(['position' => 2, 'event' => TripOrderTime::STAGING, 'leg' => 'betriebshof', 'trip_order_leg_id' => $order->legs()->value('id')]);
        $order->legs()->first()->forceFill(['route' => ['trip' => ['loaded_km' => 500, 'empty_km' => 10]]])->save();
        $order->borders()->create(['position' => 1, 'country' => 'Österreich', 'km_in' => 1100, 'km_out' => 1520]);
        $invoice = $this->invoice($confirmation);

        [$abroad] = $invoice['trip_check']['suggestions'];
        $this->assertSame(['abroad', '420', '560'], [$abroad['kind'], $abroad['quantity'], $abroad['total']]);
        $this->take($invoice['id'], $abroad, ['km' => 561])->assertUnprocessable();

        $result = $this->take($invoice['id'], $abroad)->assertOk()->json();
        // 1060 € netto: ein Viertel Inland (265 €), drei Viertel Ausland (795 €)
        $this->assertSame(['265.00', '795.00'], array_column($result['lines'], 'net_amount'));
        $this->assertSame(['1060.00', '50.35', '1110.35'], [$result['net_total'], $result['tax_total'], $result['gross_total']]);
        $this->assertSame([], $result['trip_check']['suggestions']);
        $this->assertSame([], $result['trip_check']['hints']);

        $this->finalize($invoice['id'])->assertOk();
        $this->assertStringContainsString('§ 3b', $this->html($invoice['id']));
        // In der E-Rechnung steht „O“ nie neben besteuerten Zeilen
        $xml = $this->as(Role::Buchhaltung)->get("/api/documents/{$invoice['id']}/einvoice")->assertOk()->getContent();
        $this->assertStringContainsString('<ram:CategoryCode>E</ram:CategoryCode>', $xml);
        $this->assertStringNotContainsString('<ram:CategoryCode>O</ram:CategoryCode>', $xml);
    }

    public function test_beim_auslandsanteil_zaehlt_die_eingabe_und_zuerst_die_kilometer(): void
    {
        $confirmation = $this->order('km');
        $this->drive()->borders()->create(['position' => 1, 'country' => 'Österreich']);
        $invoice = $this->invoice($confirmation);

        [$km, $abroad] = $invoice['trip_check']['suggestions'];
        $this->assertNull($abroad['quantity']);   // Grenzstände fehlen
        $this->assertFalse($abroad['takeable']);
        $this->take($invoice['id'], $abroad, ['km' => 140])->assertUnprocessable();
        $this->take($invoice['id'], $km)->assertOk();

        [$abroad] = $this->show($invoice['id'])['trip_check']['suggestions'];
        $this->take($invoice['id'], $abroad)->assertUnprocessable();   // ohne Kilometer
        $result = $this->take($invoice['id'], $abroad, ['km' => 140])->assertOk()->json();
        $this->assertSame($result['net_total'], number_format(array_sum(array_column($result['lines'], 'net_amount')), 2, '.', ''));
        $this->assertCount(2, $result['lines']);
        $this->assertSame([], $result['trip_check']['hints']);
    }

    public function test_ohne_fahrtauftraege_gibt_es_den_kasten_nicht(): void
    {
        $confirmation = $this->order();
        TripOrder::query()->delete();

        $this->assertNull($this->invoice($confirmation)['trip_check']);
    }
}
