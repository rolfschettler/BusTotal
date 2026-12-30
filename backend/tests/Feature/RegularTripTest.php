<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\TripOrderStatus;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\Document;
use App\Models\TripOrder;
use App\Models\User;
use App\Services\DocumentPdf;
use App\Services\EInvoiceService;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Etappe 4d: regelmäßige Fahrten (Werksverkehr) anlegen und als Monatsrechnung mit Fahrtenliste abrechnen. */
class RegularTripTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(SettingsSeeder::class);
        CompanySetting::current()->update([
            'name' => 'Busreisen Muster GmbH', 'street' => 'Hafenstr. 5', 'postal_code' => '20457', 'city' => 'Hamburg', 'country' => 'DE',
            'phone' => '040 123456', 'email' => 'rechnung@muster.test', 'tax_number' => '12/345/67890', 'vat_id' => 'DE123456789',
            'iban' => 'DE02120300000000202051', 'payment_term_days' => 14,
        ]);
        $this->customer = Customer::factory()->create([
            'company_name' => 'Werke Nord', 'email' => 'einkauf@nord.test', 'street' => 'Hauptstr. 1',
            'postal_code' => '80331', 'city' => 'München', 'country' => 'DE',
        ]);
    }

    private function as(Role $role): static
    {
        return $this->actingAs(User::factory()->create(['role' => $role]), 'sanctum');
    }

    private function series(array $over = [])
    {
        return $this->as(Role::Disponent)->postJson('/api/trip-orders/series', $over + [
            'customer_id' => $this->customer->id, 'title' => 'Werksfahrt Frühschicht', 'destination' => 'Werk 2', 'unit_price' => '180', 'trip_kind' => 'gelegenheit',
            'dates' => ['2020-05-04', '2020-05-05', '2020-05-06'], 'depot_time' => '05:00', 'time' => '05:30', 'return_time' => '07:15',
        ]);
    }

    private function openGroups(): array
    {
        return $this->as(Role::Buchhaltung)->getJson('/api/trip-orders/billing')->assertOk()->json();
    }

    private function monthInvoice(?array $ids = null): Document
    {
        $ids ??= array_column($this->openGroups()[0]['trips'], 'id');
        $id = $this->as(Role::Buchhaltung)->postJson('/api/trip-orders/billing', ['ids' => $ids])->assertCreated()->json('id');

        return Document::with('lines')->findOrFail($id);
    }

    private function finalize(Document $document)
    {
        return $this->as(Role::Buchhaltung)->postJson("/api/documents/{$document->id}/finalize");
    }

    public function test_series_creates_one_trip_per_date_and_never_twice(): void
    {
        $this->series()->assertCreated()->assertJson(['created' => 3, 'skipped' => 0]);
        $this->series(['dates' => ['2020-05-06', '2020-05-07']])->assertCreated()->assertJson(['created' => 1, 'skipped' => 1]);

        $order = TripOrder::orderBy('date_from')->firstOrFail();
        $this->assertSame('180.00', $order->unit_price);
        $this->assertTrue($order->collective_only);
        $this->assertNull($order->journey_id);
        $leg = $order->legs()->sole();
        $this->assertSame(TripOrderStatus::Entwurf, $order->status);
        // 05:30 Uhr deutscher Sommerzeit
        $this->assertSame('03:30', $leg->departure_at->format('H:i'));
        $this->assertSame(['2020-05-04 03:00', '2020-05-04 05:15'], [$order->starts_at->format('Y-m-d H:i'), $order->ends_at->format('Y-m-d H:i')]);

        $this->as(Role::Disponent)->getJson("/api/trip-orders/{$order->id}")->assertOk()->assertJson(['journey_id' => null]);
        $this->as(Role::Disponent)->get("/api/trip-orders/{$order->id}/pdf")->assertOk();
        $this->as(Role::Buchhaltung)->postJson('/api/trip-orders/series', [])->assertForbidden();
    }

    public function test_series_needs_depot_times_and_returns_after_midnight(): void
    {
        $this->series(['depot_time' => null, 'return_time' => ''])->assertUnprocessable()->assertJsonValidationErrors(['depot_time', 'return_time']);
        $this->series(['staging_time' => '05:45'])->assertUnprocessable()->assertJsonValidationErrors(['trips']);   // nach der Abfahrt beim Kunden
        $this->assertSame(0, TripOrder::count());

        // Nachtschicht: Abfahrt beim Kunden und Rückkehr liegen am nächsten Tag
        $this->series(['dates' => ['2020-05-04'], 'depot_time' => '23:30', 'staging_time' => '23:50', 'time' => '00:10', 'return_time' => '01:00'])->assertCreated();
        $order = TripOrder::firstOrFail();
        $this->assertSame(['2020-05-04', '2020-05-05'], [$order->date_from->toDateString(), $order->date_to->toDateString()]);
        $this->assertSame('2020-05-04 22:10', $order->legs()->sole()->departure_at->format('Y-m-d H:i'));
        $this->series(['dates' => ['2020-05-04'], 'depot_time' => '23:30', 'staging_time' => '23:50', 'time' => '00:10', 'return_time' => '01:00'])->assertCreated()->assertJson(['created' => 0, 'skipped' => 1]);
    }

    public function test_month_invoice_groups_trips_and_finalizing_locks_them(): void
    {
        $this->series();
        $this->series(['title' => 'Werksfahrt Spätschicht', 'unit_price' => '200', 'dates' => ['2020-05-04']]);
        $this->series(['dates' => ['2020-06-01']]);

        $groups = $this->openGroups();
        $this->assertSame(['2020-05', '2020-06'], array_column($groups, 'month'));
        $this->assertSame('740.00', $groups[0]['net']);

        $invoice = $this->monthInvoice();
        $this->assertSame('2020-05-01', $invoice->service_date_from->toDateString());
        $this->assertSame('2020-05-31', $invoice->service_date_to->toDateString());
        $this->assertEqualsCanonicalizing([['Werksfahrt Frühschicht', 3.0], ['Werksfahrt Spätschicht', 1.0]],
            $invoice->lines->map(fn ($l) => [$l->title, (float) $l->quantity])->all());
        $this->assertSame('740.00', (string) $invoice->net_total);
        // Die Fahrten des Entwurfs werden nicht noch einmal angeboten
        $this->assertSame(['2020-06'], array_column($this->openGroups(), 'month'));
        $this->as(Role::Buchhaltung)->getJson("/api/documents/{$invoice->id}")->assertJson(['regular_trips' => 4]);

        $html = app(DocumentPdf::class)->html($invoice);
        $this->assertStringContainsString('Anlage Fahrtenliste', $html);
        $this->assertStringContainsString('05.05.2020', $html);
        $this->assertStringContainsString('stehen in der Anlage', $html);

        $this->finalize($invoice)->assertOk();
        $this->assertCount(4, $invoice->fresh()->trip_list);
        $this->assertSame(4, TripOrder::where('billing_status', 'abgerechnet')->count());

        $billed = TripOrder::where('billing_document_id', $invoice->id)->firstOrFail();
        $this->as(Role::Disponent)->putJson("/api/trip-orders/{$billed->id}", ['notes' => 'x'])->assertUnprocessable();
        $this->as(Role::Disponent)->postJson("/api/trip-orders/{$billed->id}/drop", ['dropped' => true])->assertUnprocessable();

        // Storno gibt die Fahrten frei, die Liste des alten Belegs bleibt
        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$invoice->id}/cancel")->assertSuccessful();
        $this->assertSame('740.00', $this->openGroups()[0]['net']);
        $this->assertCount(4, $invoice->fresh()->trip_list);
        $this->assertStringContainsString('05.05.2020', app(DocumentPdf::class)->html($invoice->fresh()));
    }

    public function test_deleting_the_draft_frees_the_trips(): void
    {
        $this->series();
        $invoice = $this->monthInvoice();

        $this->as(Role::Buchhaltung)->deleteJson("/api/documents/{$invoice->id}")->assertSuccessful();

        $this->assertCount(3, $this->openGroups()[0]['trips']);
    }

    public function test_dropped_and_future_trips_are_not_billed(): void
    {
        $this->series(['dates' => ['2020-05-04', '2020-05-05', now()->addYear()->toDateString()]]);
        $order = TripOrder::whereDate('date_from', '2020-05-05')->firstOrFail();

        $this->as(Role::Disponent)->postJson("/api/trip-orders/{$order->id}/drop", ['dropped' => true])->assertOk();
        $this->assertSame(['2020-05-04'], array_column($this->openGroups()[0]['trips'], 'date'));

        $this->as(Role::Disponent)->postJson("/api/trip-orders/{$order->id}/drop", ['dropped' => false])->assertOk();
        $this->assertCount(2, $this->openGroups()[0]['trips']);
    }

    public function test_serie_mit_gestrichenem_termin_ohne_rueckerfassung_bis_bezahlt(): void
    {
        $this->series()->assertSuccessful();
        $this->as(Role::Disponent)->postJson('/api/trip-orders/'.TripOrder::whereDate('date_from', '2020-05-05')->sole()->id.'/drop', ['dropped' => true])->assertOk();

        $invoice = $this->monthInvoice();
        $this->finalize($invoice)->assertOk()->assertJsonPath('net_total', '360.00');
        $this->assertCount(2, $invoice->fresh()->trip_list);
        $this->assertSame(0, Document::where('type', '!=', 'rechnung')->count());

        $this->as(Role::Buchhaltung)->postJson("/api/documents/{$invoice->id}/payments", [
            'paid_on' => now()->toDateString(), 'amount' => $invoice->fresh()->payable_total, 'method' => 'ueberweisung', 'kind' => 'eingang',
        ])->assertSuccessful();
        $this->assertSame('bezahlt', $this->getJson("/api/documents/{$invoice->id}")->json('payment.state'));
        $this->assertSame([], $this->openGroups());
    }

    public function test_other_customer_on_the_draft_is_refused(): void
    {
        $this->series();
        $invoice = $this->monthInvoice();
        $invoice->update(['customer_id' => Customer::factory()->create(['street' => 'A 1', 'postal_code' => '1', 'city' => 'B'])->id]);

        $this->finalize($invoice)->assertUnprocessable()->assertJsonFragment(['document' => [
            'Der Kunde passt nicht zu den Fahrten dieser Rechnung. Bitte den Entwurf löschen und die Monatsrechnung neu erstellen.',
        ]]);
    }

    public function test_einvoice_carries_the_list_as_attachment(): void
    {
        $this->customer->update(['einvoice' => true]);
        $this->series();
        $invoice = $this->monthInvoice();
        $this->finalize($invoice)->assertOk();

        $xml = app(EInvoiceService::class)->read($invoice->fresh());
        $this->assertStringContainsString('Fahrtenliste.pdf', $xml);
        $this->assertStringContainsString('application/pdf', $xml);
    }
}
