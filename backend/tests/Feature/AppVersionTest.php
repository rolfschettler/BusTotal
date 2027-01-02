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

    public function test_jeder_benutzer_sieht_ob_programm_und_datenbank_zusammenpassen(): void
    {
        $this->getJson('/api/version')->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create(['role' => Role::Disponent]));
        $state = fn () => $this->getJson('/api/version')->assertOk()->json();
        $count = count(glob(database_path('migrations/*.php')));

        $fits = $state();
        $this->assertSame([true, $count, 0, 0], [$fits['development'], $fits['database'], $fits['missing'], $fits['unknown']]);
        $this->assertMatchesRegularExpression("/^{$count}\\.\\d+$/", $fits['program']);

        DB::table('migrations')->where('migration', DB::table('migrations')->max('migration'))->delete();
        $behind = $state();
        $this->assertSame([$count - 1, 1, 0], [$behind['database'], $behind['missing'], $behind['unknown']]);

        DB::table('migrations')->insert(['migration' => '2099_01_01_000000_aus_der_zukunft', 'batch' => 99]);
        $this->assertSame(1, $state()['unknown']);
    }

    public function test_ohne_deploy_fehlt_die_angabe(): void
    {
        config(['app.version' => null]);

        $this->getJson('/api/branding')->assertOk()->assertHeaderMissing('X-App-Version');
    }
}
