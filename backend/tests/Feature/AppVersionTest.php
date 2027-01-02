<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Der Stand des Servers steht in jeder Antwort, damit offene Fenster nach einem Update neu laden. */
class AppVersionTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_nennt_den_stand_auch_bei_fehlern(): void
    {
        config(['app.version' => '20261225-1700-abc1234']);

        $this->getJson('/api/branding')->assertOk()->assertHeader('X-App-Version', '20261225-1700-abc1234');
        $this->getJson('/api/customers')->assertUnauthorized()->assertHeader('X-App-Version', '20261225-1700-abc1234');
    }

    public function test_jeder_benutzer_sieht_den_stand_der_datenbank(): void
    {
        $this->getJson('/api/database-state')->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create(['role' => Role::Disponent]));
        $last = DB::table('migrations')->max('migration');
        $this->getJson('/api/database-state')->assertOk()->assertExactJson(['date' => str_replace('_', '-', substr($last, 0, 10)), 'current' => true]);

        DB::table('migrations')->where('migration', $last)->delete();
        $this->getJson('/api/database-state')->assertOk()->assertJsonPath('current', false);
    }

    public function test_ohne_deploy_fehlt_die_angabe(): void
    {
        config(['app.version' => null]);

        $this->getJson('/api/branding')->assertOk()->assertHeaderMissing('X-App-Version');
    }
}
