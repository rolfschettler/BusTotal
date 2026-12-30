<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Document;
use App\Models\Journey;
use App\Models\PricingSetting;
use App\Models\User;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\StartsJourneys;
use Tests\TestCase;

/** Abreise und Rückkehr im Angebot und das Datum der Strecken bleiben gleich, egal wo man es einträgt. */
class SectionDateTest extends TestCase
{
    use RefreshDatabase;
    use StartsJourneys;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->seed(SettingsSeeder::class);
        PricingSetting::current()->update(['price_per_km' => 2, 'empty_km_percent' => 100, 'tax_rate' => 19, 'hourly_rate' => 0, 'day_rate' => 0, 'overnight_rate' => 0, 'minimum_price' => 0]);
    }

    private function as(Role $role = Role::Disponent): static
    {
        return $this->actingAs(User::factory()->create(['role' => $role]), 'sanctum');
    }

    /** Angebot aus einer gespeicherten Tour ohne Datum: Reise mit einer Strecke, deren Preis sich neu bilden lässt. */
    private function quote(): array
    {
        $trip = $this->as()->postJson('/api/trips', [
            'title' => 'München – Wien', 'trip_kind' => 'gelegenheit', 'vehicle_count' => 1, 'loaded_km' => 400, 'empty_km' => 0,
            'drive_s' => 18000, 'elapsed_s' => 30000, 'days' => 1,
            'stops' => [['label' => 'München', 'lat' => 48.1, 'lon' => 11.5], ['label' => 'Wien', 'lat' => 48.2, 'lon' => 16.3]],
        ])->assertCreated()->json('id');

        return $this->asJourney($this->as()->postJson('/api/quotes/from-tour', [
            'trip_id' => $trip, 'loaded_km' => 400, 'empty_km' => 0, 'drive_s' => 18000, 'days' => 1, 'label' => 'München – Wien', 'vehicle_type' => 'reisebus',
        ])->assertCreated()->json());
    }

    private function save(string $documentId, string $from, ?string $to = null): void
    {
        $lines = $this->as()->getJson("/api/documents/{$documentId}")->json('lines');
        $this->as()->putJson("/api/documents/{$documentId}", ['service_date_from' => $from, 'service_date_to' => $to ?? $from, 'lines' => $lines])->assertOk();
    }

    private function addSection(Journey $journey, string $kind, array $over = []): string
    {
        $this->as()->postJson("/api/journeys/{$journey->id}/sections", $over + [
            'kind' => $kind, 'own' => ['title' => $kind, 'loaded_km' => 50, 'drive_minutes' => 60, 'days' => 1], 'vehicles' => [['type' => 'reisebus', 'count' => 1]],
        ])->assertCreated();

        return $journey->sections()->reorder()->orderByDesc('position')->value('id');
    }

    private function dates(Journey $journey): array
    {
        return $journey->sections()->get()->map(fn ($s) => $s->start_on?->toDateString())->all();
    }

    public function test_die_abreise_im_angebot_gilt_fuer_die_einzige_strecke(): void
    {
        $quote = $this->quote();
        $journey = Journey::findOrFail($quote['journey_id']);

        $this->save($quote['id'], '2027-05-12');
        $this->assertSame(['2027-05-12'], $this->dates($journey));
        $this->as()->getJson("/api/journeys/{$journey->id}")->assertJsonPath('quote.sections.0.state', 'aktuell');

        $this->save($quote['id'], '2027-05-19');
        $this->assertSame(['2027-05-19'], $this->dates($journey));

        // Ohne Zuschläge ändert das Datum keinen Preis: Die Strecke bleibt aktuell.
        $this->as()->getJson("/api/journeys/{$journey->id}")->assertJsonPath('quote.pending', 0);
    }

    public function test_ein_datum_mit_anderem_preis_macht_die_strecke_geaendert_ohne_neu_zu_rechnen(): void
    {
        PricingSetting::current()->update(['surcharge_saturday_percent' => 20]);
        $quote = $this->quote();
        $journey = Journey::findOrFail($quote['journey_id']);
        $net = Document::findOrFail($quote['id'])->net_total;

        $this->save($quote['id'], '2027-05-15'); // Samstag

        $this->assertSame($net, Document::findOrFail($quote['id'])->net_total);
        $this->as()->getJson("/api/journeys/{$journey->id}")->assertJsonPath('quote.pending', 1);
    }

    public function test_das_datum_der_strecke_gilt_auch_im_angebotsentwurf(): void
    {
        $quote = $this->quote();
        $journey = Journey::findOrFail($quote['journey_id']);
        $section = $journey->sections()->firstOrFail();

        $this->as()->putJson("/api/journeys/{$journey->id}/sections/{$section->id}", [
            'title' => $section->title, 'start_on' => '2027-06-01',
        ])->assertOk();

        $this->assertSame('2027-06-01', Document::findOrFail($quote['id'])->service_date_from->toDateString());
    }

    public function test_bei_mehreren_strecken_bekommen_hinfahrt_und_rueckfahrt_ihr_datum_vor_ort_bleibt_offen(): void
    {
        $quote = $this->quote();
        $journey = Journey::findOrFail($quote['journey_id']);
        $this->addSection($journey, 'vor_ort');
        $this->addSection($journey, 'rueckfahrt');

        $this->save($quote['id'], '2027-05-12', '2027-05-16');

        $this->assertSame(['2027-05-12', null, '2027-05-16'], $this->dates($journey));
        $this->assertSame('2027-05-16', $journey->fresh()->date_to->toDateString());
    }

    public function test_eine_neue_rueckfahrt_uebernimmt_die_rueckkehr_aus_dem_angebot(): void
    {
        $quote = $this->quote();
        $journey = Journey::findOrFail($quote['journey_id']);
        $this->save($quote['id'], '2027-05-12', '2027-05-16');

        $this->addSection($journey, 'rueckfahrt');

        $this->assertSame(['2027-05-12', '2027-05-16'], $this->dates($journey));
    }
}
