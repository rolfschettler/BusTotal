<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Customer;
use App\Models\Document;
use App\Models\Journey;
use App\Models\User;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Vorgangsliste: je Fahrt eine Zeile, aus Reisen und aus Belegketten ohne Reise. */
class ProcessListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::fake();
        $this->seed(SettingsSeeder::class);
        Carbon::setTestNow('2027-03-15 12:00:00');
    }

    private function as(Role $role): static
    {
        return $this->actingAs(User::factory()->create(['role' => $role]), 'sanctum');
    }

    private function list(array $query = []): array
    {
        return $this->as(Role::Disponent)->getJson('/api/processes?'.http_build_query($query))->assertOk()->json();
    }

    /** Beleg ohne Reise, wie „Neuer Beleg“ ihn anlegt. */
    private function document(array $data = []): string
    {
        return $this->as(Role::Buchhaltung)->postJson('/api/documents', $data + [
            'type' => 'angebot', 'service_date_from' => '2027-05-10',
            'lines' => [['title' => 'Busfahrt', 'quantity' => 1, 'unit' => 'Fahrt', 'unit_price' => '100', 'tax_rate' => 19]],
        ])->assertCreated()->json('id');
    }

    private function journey(string $title, ?string $from, array $data = []): Journey
    {
        return Journey::create(['title' => $title, 'date_from' => $from, 'date_to' => $from] + $data);
    }

    public function test_reise_und_beleg_ohne_reise_sind_je_ein_vorgang(): void
    {
        $journey = $this->journey('Weihnachtsmarkt Dresden', '2027-12-11');
        $id = $this->document(['subject' => 'Fahrt nach Prag']);

        $rows = collect($this->list()['data'])->keyBy('id');

        $this->assertCount(2, $rows);
        $this->assertSame('journey', $rows[$journey->id]['kind']);
        $this->assertSame('Weihnachtsmarkt Dresden', $rows[$journey->id]['title']);
        $this->assertSame('document', $rows[$id]['kind']);
        $this->assertSame('Fahrt nach Prag', $rows[$id]['title']);
        $this->assertSame('2027-05-10', $rows[$id]['date_from']);
        $this->assertSame('angebot', $rows[$id]['documents'][0]['type']);
    }

    public function test_eine_belegkette_ohne_reise_steht_in_einer_zeile(): void
    {
        $first = $this->document();
        $second = $this->document(['type' => 'auftragsbestaetigung', 'service_date_from' => '2027-06-01']);
        Document::findOrFail($second)->forceFill(['source_id' => $first, 'created_at' => now()->addMinute()])->save();

        $page = $this->list();

        $this->assertSame(1, $page['total']);
        $this->assertSame($first, $page['data'][0]['id']);
        $this->assertCount(2, $page['data'][0]['documents']);
        // Das Fahrtdatum kommt vom neuesten Beleg der Kette.
        $this->assertSame('2027-06-01', $page['data'][0]['date_from']);
    }

    public function test_nach_einem_storno_heisst_der_vorgang_weiter_nach_der_fahrt(): void
    {
        $invoice = $this->document(['type' => 'rechnung', 'subject' => 'Fahrt nach Prag']);
        $storno = $this->document(['type' => 'rechnung', 'subject' => 'Storno zu RE-2027-00001']);
        Document::findOrFail($storno)->forceFill(['type' => 'gutschrift', 'source_id' => $invoice, 'created_at' => now()->addMinute()])->saveQuietly();

        $this->assertSame('Fahrt nach Prag', $this->list()['data'][0]['title']);
    }

    public function test_die_naechste_abfahrt_steht_vorn_vergangene_am_ende(): void
    {
        $past = $this->journey('Alt', '2027-01-10');
        $older = $this->journey('Noch älter', '2026-11-01');
        $later = $this->journey('Später', '2027-08-01');
        $next = $this->journey('Bald', '2027-03-20');
        $open = $this->journey('Ohne Datum', null);

        $this->assertSame([$next->id, $later->id, $open->id, $past->id, $older->id], array_column($this->list()['data'], 'id'));
        $this->assertSame(
            [$older->id, $past->id, $next->id, $later->id, $open->id],
            array_column($this->list(['sort' => 'departure', 'dir' => 'asc'])['data'], 'id'),
        );
    }

    public function test_die_suche_findet_titel_zwischenhalt_kunde_und_betreff(): void
    {
        $customer = Customer::factory()->create(['last_name' => 'Mustermann', 'first_name' => 'Max', 'city' => 'Hamburg']);
        $journey = $this->journey('Adventsfahrt', '2027-12-11', ['customer_id' => $customer->id]);
        $journey->sections()->create([
            'position' => 1, 'kind' => 'hinfahrt', 'title' => 'Hinfahrt',
            'tour_data' => ['stops' => [['label' => 'Hamburg ZOB'], ['label' => 'Leipzig Hauptbahnhof'], ['label' => 'Dresden']]],
        ]);
        $document = $this->document(['subject' => 'Fahrt nach Prag']);

        $found = fn (string $q) => array_column($this->list(['q' => $q])['data'], 'id');

        $this->assertSame([$journey->id], $found('Advent'));
        $this->assertSame([$journey->id], $found('leipz'), 'Zwischenhalt, der nicht im Titel steht');
        $this->assertSame([$journey->id], $found('Haupt'), 'Wortanfang innerhalb eines Ortsnamens');
        $this->assertSame([$journey->id], $found('Mustermann,Max'));
        $this->assertSame([$journey->id], $found('muster dresden'));
        $this->assertSame([$document], $found('Prag'));
        $this->assertSame([], $found('ipzig'), 'nur am Wortanfang');
    }

    public function test_eine_geaenderte_strecke_aendert_die_suchwoerter(): void
    {
        $journey = $this->journey('Ausflug', '2027-05-01');
        $section = $journey->sections()->create(['position' => 1, 'kind' => 'hinfahrt', 'title' => 'Bremen']);
        $this->assertSame(1, $this->list(['q' => 'Bremen'])['total']);

        $section->update(['title' => 'Kiel']);
        $this->assertSame(0, $this->list(['q' => 'Bremen'])['total']);
        $this->assertSame(1, $this->list(['q' => 'Kiel'])['total']);

        $section->delete();
        $this->assertSame(0, $this->list(['q' => 'Kiel'])['total']);
    }

    public function test_ansichten_und_zeitraum(): void
    {
        $running = $this->journey('Fahrt Berlin', '2027-05-01');
        $cancelled = $this->journey('Fahrt Bonn', '2027-07-01');
        $cancelled->forceFill(['cancelled_on' => '2027-03-01'])->save();

        $page = $this->list(['q' => 'Fahrt']);
        $this->assertSame([$running->id], array_column($page['data'], 'id'));
        $this->assertSame(1, $page['other_matches']);

        $page = $this->list(['view' => 'abgesagt']);
        $this->assertSame([$cancelled->id], array_column($page['data'], 'id'));
        $this->assertSame('abgesagt', $page['data'][0]['state']);

        $this->assertSame([$cancelled->id], array_column($this->list(['view' => 'alle', 'from' => '2027-06-01'])['data'], 'id'));
        $this->assertSame([$running->id], array_column($this->list(['view' => 'alle', 'to' => '2027-06-01'])['data'], 'id'));
        $this->assertSame(0, $this->list(['view' => 'abgeschlossen'])['total']);
    }

    public function test_eine_vergangene_kette_mit_bezahlter_rechnung_ist_abgeschlossen(): void
    {
        $id = $this->document(['type' => 'rechnung', 'service_date_from' => '2027-02-01']);
        $this->assertSame(1, $this->list()['total'], 'Ein Entwurf der Rechnung ist noch offen.');

        // Festgeschrieben und nichts mehr zu zahlen
        Document::findOrFail($id)->forceFill(['status' => 'festgeschrieben', 'payable_total' => 0])->saveQuietly();

        $this->assertSame(0, $this->list()['total']);
        $page = $this->list(['view' => 'abgeschlossen']);
        $this->assertSame([$id], array_column($page['data'], 'id'));
        $this->assertSame('abgeschlossen', $page['data'][0]['state']);
    }

    public function test_unbekannte_sortierung_wird_abgelehnt(): void
    {
        $this->as(Role::Disponent)->getJson('/api/processes?sort=id')->assertUnprocessable();
    }
}
