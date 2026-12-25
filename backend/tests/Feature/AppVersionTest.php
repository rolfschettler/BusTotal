<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_ohne_deploy_fehlt_die_angabe(): void
    {
        config(['app.version' => null]);

        $this->getJson('/api/branding')->assertOk()->assertHeaderMissing('X-App-Version');
    }
}
