<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\MailSetting;
use App\Models\ServiceCredential;
use App\Models\SuperadminAuditLog;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Backup\BackupJournal;
use App\Services\Backup\Maintenance;
use App\Tenancy\TenantProvisioner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Concerns\MakesBackups;
use Tests\Concerns\UsesTenantDatabases;
use Tests\TestCase;

/** Datensicherung mit echten, getrennten Firmen-Datenbanken: Keine Firma erhält oder verliert Daten durch eine andere. */
class BackupTenancyTest extends TestCase
{
    use MakesBackups, UsesTenantDatabases;

    private Tenant $a;

    private Tenant $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenancy();
        $this->a = $this->makeTenant('a', 'bustotal_test_a');
        $this->b = $this->makeTenant('b', 'bustotal_test_b');
        foreach ([$this->a, $this->b] as $t) {
            $this->inTenant($t, fn () => Customer::factory()->create(['last_name' => 'Kunde '.$t->subdomain, 'company_name' => null]));
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownTenancy();
        parent::tearDown();
    }

    /** Meldet den Administrator der Firma an und liefert eine Funktion für Anfragen. */
    private function api(string $sub): callable
    {
        $token = $this->postJson("http://{$sub}.localhost/api/login", ['email' => "admin@{$sub}.test", 'password' => 'geheim-12345'])
            ->assertOk()->json('token');

        return function (string $method, string $url, array $data = [], array $files = []) use ($sub, $token) {
            return $this->call($method, "http://{$sub}.localhost/api{$url}", $data, [], $files, [
                'HTTP_AUTHORIZATION' => "Bearer {$token}", 'HTTP_ACCEPT' => 'application/json',
            ]);
        };
    }

    private function names(Tenant $t): array
    {
        return $this->inTenant($t, fn () => Customer::orderBy('last_name')->pluck('last_name')->all());
    }

    private function file(Tenant $t, string $name): string
    {
        return config('backup.path')."/{$t->id}/{$name}";
    }

    public function test_eine_firma_sieht_und_erhaelt_nie_daten_einer_anderen(): void
    {
        $a = $this->api('a');
        $name = $a('POST', '/backups')->assertCreated()->json('name');
        $this->assertFileExists($this->file($this->a, $name));

        $b = $this->api('b');
        $b('GET', '/backups')->assertOk()->assertJsonPath('data', []);
        $b('GET', "/backups/{$name}/download")->assertNotFound();
        $b('POST', "/backups/{$name}/restore", ['confirm' => 'WIEDERHERSTELLEN'])->assertNotFound();
        $this->assertNotSame($a('GET', '/system')->json('company'), $b('GET', '/system')->json('company'));

        // Auch von Hand hochgeladen oder vom PC wiederhergestellt: abgelehnt, nichts verändert
        $upload = fn () => ['file' => $this->asUpload($this->file($this->a, $name))];
        $b('POST', '/backups/upload', [], $upload())->assertStatus(422)
            ->assertJsonPath('errors.file.0', fn ($m) => str_contains($m, 'anderen Firma'));
        $b('POST', '/backups/restore-file', ['confirm' => 'WIEDERHERSTELLEN'], $upload())->assertStatus(422);
        $b('GET', '/backups')->assertJsonPath('data', []);

        // Selbst eine Datei, die im falschen Ordner liegt
        File::copy($this->file($this->a, $name), $this->file($this->b, 'verirrt.zip'));
        $b('POST', '/backups/verirrt.zip/restore', ['confirm' => 'WIEDERHERSTELLEN'])->assertStatus(409);
        $this->assertSame(['Kunde b'], $this->names($this->b));
        $this->assertStringNotContainsString('admin@a.test', $b('GET', '/backups')->getContent());
    }

    public function test_zurueckspielen_bei_einer_firma_laesst_die_andere_unberuehrt(): void
    {
        $a = $this->api('a');
        $name = $a('POST', '/backups')->json('name');
        $this->inTenant($this->a, fn () => Customer::factory()->create(['last_name' => 'Zu viel', 'company_name' => null]));
        $this->inTenant($this->b, fn () => Customer::factory()->create(['last_name' => 'Neu b', 'company_name' => null]));
        $b = $this->api('b');

        $a('POST', "/backups/{$name}/restore", ['confirm' => 'WIEDERHERSTELLEN'])->assertOk();

        $this->assertSame(['Kunde a'], $this->names($this->a));
        $this->assertSame(['Kunde b', 'Neu b'], $this->names($this->b));
        $a('GET', '/me')->assertUnauthorized();
        $b('GET', '/me')->assertOk();
        $this->api('a')('GET', '/customers')->assertOk();
    }

    public function test_wartung_und_erinnerung_gelten_je_firma(): void
    {
        $this->inTenant($this->a, fn () => app(Maintenance::class)->on('Test.'));
        $a = $this->api('a');
        $b = $this->api('b');

        $a('GET', '/customers')->assertStatus(503);
        $b('GET', '/customers')->assertOk();
        $a('POST', '/system/maintenance-off')->assertOk();
        $a('GET', '/customers')->assertOk();

        $a('POST', '/backup-documents/synced', ['documents' => 0, 'missing' => 0])->assertNoContent();
        $a('GET', '/dashboard/backup')->assertJsonPath('due', false);
        $b('GET', '/dashboard/backup')->assertJsonPath('due', true);
    }

    public function test_naechtliche_sicherung_umfasst_zentrale_datenbank_und_gesperrte_firmen(): void
    {
        $this->b->update(['is_active' => false]);

        $this->artisan('backup:create', ['--type' => 'automatisch'])->assertSuccessful();
        foreach (['zentral', $this->a->id, $this->b->id] as $dir) {
            $this->assertCount(1, File::glob(config('backup.path')."/{$dir}/*.zip"), $dir);
        }
        $this->artisan('backup:create', ['--type' => 'deploy'])->assertSuccessful();
        $this->assertCount(1, File::glob($this->file($this->b, '*.zip')));
        $this->artisan('backup:prune')->assertSuccessful();
        $this->artisan('backup:create', ['--tenant' => 'gibtsnicht'])->assertFailed();
    }

    public function test_zentrale_datenbank_laesst_sich_nur_auf_der_konsole_zurueckspielen(): void
    {
        $this->artisan('backup:create', ['--zentral' => true])->assertSuccessful();
        $name = basename(File::glob(config('backup.path').'/zentral/*.zip')[0]);
        $this->a->update(['name' => 'Verändert']);
        SuperadminAuditLog::record('nach_der_sicherung');

        $this->artisan('backup:restore', ['file' => $name, '--zentral' => true, '--force' => true])->assertSuccessful();

        $this->assertSame('Firma A', $this->a->fresh()->name);
        $this->assertTrue(SuperadminAuditLog::where('event', 'nach_der_sicherung')->exists());
        $this->assertTrue(SuperadminAuditLog::where('event', 'backup_restored')->exists());
        $this->assertSame(['Kunde a'], $this->names($this->a));

        // Zentrale Sicherung und Firma lassen sich auch mit --andere-herkunft nicht vertauschen.
        File::ensureDirectoryExists(dirname($this->file($this->a, 'x')));
        File::copy(config('backup.path').'/zentral/'.$name, $this->file($this->a, 'zentral.zip'));
        $this->artisan('backup:restore', ['file' => 'zentral.zip', '--tenant' => 'a', '--force' => true, '--andere-herkunft' => true])->assertFailed();
        $this->assertSame(['Kunde a'], $this->names($this->a));
    }

    /** Umzug auf einen anderen Server: nur durch den Betreiber. Nicht mehr lesbare Zugangsschlüssel werden entfernt. */
    public function test_umzug_mit_anderer_herkunft_nur_auf_der_konsole(): void
    {
        $this->inTenant($this->a, fn () => ServiceCredential::create(['service' => 'openrouteservice', 'api_key' => 'nur-ein-testwert']));
        $this->inTenant($this->a, fn () => MailSetting::create(['from_address' => 'a@a.de', 'from_name' => 'A', 'host' => 'smtp.a.de', 'port' => 465, 'username' => 'a', 'password' => 'nur-ein-testwert']));
        $this->artisan('backup:create', ['--tenant' => 'a'])->assertSuccessful();
        $name = basename(File::glob($this->file($this->a, '*.zip'))[0]);
        $file = $this->file($this->a, $name);
        $this->rewriteManifest($file, fn (array $m) => [...$m, 'scope' => 'firma-auf-altem-server'], sign: false);
        // So sieht ein Wert aus, der mit einem anderen APP_KEY verschlüsselt wurde.
        $this->inTenant($this->b, fn () => DB::table('service_credentials')->insert([
            'id' => (string) str()->uuid(), 'service' => 'openrouteservice', 'api_key' => 'unlesbar', 'created_at' => now(), 'updated_at' => now(),
        ]));

        $this->artisan('backup:restore', ['file' => $name, '--tenant' => 'a', '--force' => true])->assertFailed();
        $this->artisan('backup:restore', ['file' => $name, '--tenant' => 'a', '--force' => true, '--andere-herkunft' => true])->assertSuccessful();
        $this->assertSame(1, $this->inTenant($this->a, fn () => ServiceCredential::count()), 'lesbare Schlüssel bleiben');
        $this->assertFalse($this->inTenant($this->a, fn () => MailSetting::sole()->isComplete()), 'das Postfach einer anderen Firma sendet nie');

        $this->artisan('backup:create', ['--tenant' => 'b'])->assertSuccessful();
        $nameB = basename(File::glob($this->file($this->b, '*.zip'))[0]);
        $this->artisan('backup:restore', ['file' => $nameB, '--tenant' => 'b', '--force' => true, '--andere-herkunft' => true])->assertSuccessful();
        $this->assertSame(0, $this->inTenant($this->b, fn () => ServiceCredential::count()));
    }

    /** Als käme die neueste Migration erst mit der nächsten Version: Eintrag und Tabellen sind weg. */
    private function undoLastMigration(): string
    {
        $name = DB::table('migrations')->where('migration', 'like', '%contact_notes%')->value('migration');
        (require database_path("migrations/$name.php"))->down();
        DB::table('migrations')->where('migration', $name)->delete();

        return $name;
    }

    public function test_administrator_aktualisiert_nur_die_datenbank_der_eigenen_firma(): void
    {
        $forget = $this->undoLastMigration(...);
        $latest = $this->inTenant($this->a, $forget);
        $this->inTenant($this->b, $forget);
        $a = $this->api('a');
        $a('GET', '/system')->assertJsonPath('migrations.pending', [$latest]);

        $a('POST', '/system/update-database')->assertOk()->assertJsonPath('migrations_run', [$latest]);

        $a('GET', '/system')->assertJsonPath('migrations.pending', [])->assertJsonPath('maintenance', null);
        $a('GET', '/backups')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'vor-aktualisierung')
            ->assertJsonPath('data.0.created_by.email', 'admin@a.test');
        $b = $this->api('b');
        $b('GET', '/system')->assertJsonPath('migrations.pending', [$latest]);
        $b('GET', '/backups')->assertJsonPath('data', []);
        $this->assertSame(['Kunde a'], $this->names($this->a));

        // Nichts offen: keine weitere Sicherung
        $a('POST', '/system/update-database')->assertOk()->assertJsonPath('migrations_run', []);
        $a('GET', '/backups')->assertJsonCount(1, 'data');
    }

    public function test_datenbank_aktualisieren_sichert_vorher_und_endet_ohne_sperre(): void
    {
        $latest = $this->inTenant($this->a, $this->undoLastMigration(...));

        app(TenantProvisioner::class)->migrate($this->a);

        $this->inTenant($this->a, function () use ($latest) {
            $this->assertTrue(DB::table('migrations')->where('migration', $latest)->exists());
            $this->assertSame('vor-aktualisierung', $this->backups()->list()[0]['type']);
            $this->assertFalse(app(Maintenance::class)->active());
        });
        app(TenantProvisioner::class)->migrate($this->a);
        $this->assertCount(1, File::glob($this->file($this->a, '*.zip')), 'ohne ausstehende Änderung keine weitere Sicherung');
        $this->inTenant($this->b, fn () => $this->assertNull(app(BackupJournal::class)->get('last_restored')));
        $this->assertSame(1, $this->inTenant($this->a, fn () => User::count()));
    }
}
