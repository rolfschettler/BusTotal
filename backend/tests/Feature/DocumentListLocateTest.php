<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\User;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Belegliste: Rücksprung aus einem Beleg landet auf der Seite, auf der er steht (locate). */
class DocumentListLocateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(SettingsSeeder::class);
        CompanySetting::current()->update([
            'name' => 'Busreisen Muster GmbH', 'street' => 'Hafenstr. 5', 'postal_code' => '20457',
            'city' => 'Hamburg', 'tax_number' => '12/345/67890', 'payment_term_days' => 14,
        ]);
        $this->actingAs(User::factory()->create(['role' => Role::Buchhaltung]), 'sanctum');
    }

    private function angebot(Customer $c): string
    {
        return $this->postJson('/api/documents', [
            'type' => 'angebot', 'customer_id' => $c->id, 'pickup_place' => 'Schulhof', 'destination' => 'Ulm', 'service_date_from' => '2027-05-10', 'service_date_to' => '2027-05-10',
            'lines' => [['title' => 'Busfahrt', 'quantity' => 1, 'unit' => 'Fahrt', 'unit_price' => '1000', 'tax_rate' => 19]],
        ])->assertCreated()->json('id');
    }

    private function folge(string $id, string $type): string
    {
        return $this->postJson("/api/documents/{$id}/convert", ['type' => $type])->assertCreated()->json('id');
    }

    public function test_locate_liefert_die_seite_mit_dem_beleg(): void
    {
        $c = Customer::factory()->create(['company_name' => 'Alpha Tours']);
        $first = $this->angebot($c);
        for ($i = 0; $i < 24; $i++) {
            $this->angebot($c);
        }
        // Nach Datum (neueste zuerst) steht der älteste Beleg auf Seite 2, das gibt locate zurück
        $res = $this->getJson("/api/documents?locate={$first}")->assertOk()->assertJsonPath('current_page', 2);
        $this->assertContains($first, collect($res->json('data'))->pluck('id')->all());

        // Unbekannter Beleg: die angefragte Seite bleibt
        $this->getJson('/api/documents?page=2&locate='.(string) Str::uuid())->assertOk()->assertJsonPath('current_page', 2);
        $this->getJson('/api/documents?locate=kein-uuid')->assertStatus(422);
    }
}
