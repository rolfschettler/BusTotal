<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Exceptions\ConflictException;
use App\Models\AuditLog;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\Document;
use App\Models\NumberRange;
use App\Models\User;
use App\Services\Backup\BackupJournal;
use App\Services\Backup\BackupLock;
use App\Services\Backup\BackupScope;
use App\Services\Backup\BackupService;
use App\Services\Backup\DatabaseExporter;
use App\Services\Backup\DatabaseImporter;
use App\Services\Backup\DocumentStore;
use App\Services\Backup\LogKeeper;
use App\Services\Backup\Maintenance;
use App\Services\Backup\MigrationState;
use Database\Seeders\SettingsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesBackups;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;
use ZipArchive;

/**
 * Datensicherung und Rücksicherung (docs/DATENSICHERUNG.md). ResetsDatabase statt RefreshDatabase,
 * weil das Zurückspielen Tabellen löscht und anlegt (DDL beendet in MySQL jede Transaktion).
 */
class BackupTest extends TestCase
{
    use MakesBackups, ResetsDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetDatabase();
        Storage::fake('local');
        $this->seed(SettingsSeeder::class);
        CompanySetting::current()->update([
            'name' => 'Busreisen Muster GmbH', 'street' => 'Hafenstr. 5', 'postal_code' => '20457', 'city' => 'Hamburg',
            'tax_number' => '12/345/67890', 'payment_term_days' => 14,
        ]);
    }

    /** Alle fachlichen Tabellen samt Inhalt, zum Vergleichen. Das Protokoll läuft immer weiter und zählt nicht mit. */
    private function snapshot(): array
    {
        $tables = array_diff(app(DatabaseExporter::class)->tables(), ['audit_logs']);
        $state = [];
        foreach ($tables as $table) {
            $rows = DB::table($table)->get()->map(fn ($r) => json_encode($r))->sort()->values()->all();
            // MySQL nennt den Zeichensatz einer Spalte mal ausdrücklich, mal nicht. Gemeint ist dasselbe.
            $create = ((array) DB::selectOne("SHOW CREATE TABLE `{$table}`"))['Create Table'];
            $state[$table] = ['create' => preg_replace('/ AUTO_INCREMENT=\d+| CHARACTER SET utf8mb4/', '', $create), 'rows' => $rows];
        }

        return $state;
    }

    private function draft(?Customer $customer = null): string
    {
        $customer ??= Customer::factory()->create(['company_name' => 'Reisebüro', 'street' => 'Hauptstr. 1', 'postal_code' => '80331', 'city' => 'München']);

        return $this->postJson('/api/documents', [
            'type' => 'rechnung', 'customer_id' => $customer->id, 'service_date_from' => '2027-05-10', 'service_date_to' => '2027-05-10',
            'subject' => 'Busfahrt', 'lines' => [['title' => 'Fahrt', 'quantity' => 1, 'unit' => 'Fahrt', 'unit_price' => '1000', 'tax_rate' => 19]],
        ])->assertCreated()->json('id');
    }

    private function finalize(string $id): array
    {
        return $this->postJson("/api/documents/{$id}/finalize")->assertOk()->json();
    }

    // ---------- Der vollständige Durchlauf ----------

    public function test_sichern_aendern_zurueckspielen_stellt_den_stand_genau_wieder_her(): void
    {
        $this->artisan('bustotal:demo-daten', ['--anzahl' => 60])->assertSuccessful();
        $this->artisan('bustotal:demo-daten', ['--art' => 'belege'])->assertSuccessful();
        $before = $this->snapshot();
        $this->assertCount(60, $before['customers']['rows']);
        $this->assertNotEmpty($before['document_lines']['rows']);
        $backup = $this->backups()->create('manuell')['name'];
        $this->assertSame($before, $this->snapshot(), 'Sichern verändert nichts');

        Customer::query()->limit(5)->get()->each->update(['city' => 'Geändert']);
        Customer::factory()->create(['last_name' => 'Nachher']);
        DB::table('document_lines')->limit(10)->delete();
        DB::table('vehicles')->update(['notes' => 'überschrieben']);
        Schema::create('spaeter_dazu', fn ($t) => $t->id());
        $this->assertNotEquals($before, $this->snapshot());

        $result = $this->restores()->restore($backup);

        $this->assertEquals($before, $this->snapshot());
        $this->assertFileExists($this->backupFile($result['safety_backup']));
        $this->assertFalse(app(Maintenance::class)->active());
        $this->assertTrue(AuditLog::where('event', 'backup_restored')->exists());
    }

    public function test_sicherung_enthaelt_nur_manifest_und_datenbank(): void
    {
        Customer::factory()->count(3)->create();
        $user = $this->signIn();

        $info = $this->backups()->create('manuell', $user);

        $this->assertSame('ok', $info['status']);
        $this->assertSame(3, $info['counts']['customers']);
        $this->assertSame($user->email, $info['created_by']['email']);
        foreach (config('backup.runtime_tables') as $table) {
            $this->assertArrayNotHasKey($table, $info['counts']);
        }
        $zip = new ZipArchive;
        $zip->open($this->backupFile($info['name']));
        $this->assertSame(2, $zip->numFiles);
        $zip->close();
        $this->assertTrue($this->backups()->inspect($info['name'], verify: true)['verified']);
        $this->assertStringContainsString('erstellt', File::get($this->backupFile('protokoll.log')));
    }

    public function test_die_sicherheitskopie_macht_das_zurueckspielen_rueckgaengig(): void
    {
        $backup = $this->backups()->create('manuell')['name'];
        Customer::factory()->create(['last_name' => 'Wichtig']);

        $safety = $this->restores()->restore($backup)['safety_backup'];
        $this->assertSame(0, Customer::count());

        $this->restores()->restore($safety, null, safetyBackup: false);
        $this->assertSame(['Wichtig'], Customer::pluck('last_name')->all());
    }

    public function test_aeltere_sicherung_wird_danach_auf_den_heutigen_stand_gebracht(): void
    {
        // Bewusst ohne festen Namen, damit der Test mit jeder neuen Migration weiter stimmt.
        $latest = DB::table('migrations')->orderByDesc('id')->value('migration');
        $this->artisan('migrate:rollback', ['--step' => 1, '--force' => true])->assertSuccessful();
        $backup = $this->backups()->create('manuell')['name'];
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        $this->assertSame([$latest], $this->backups()->inspect($backup)['pending_after_restore']);
        $result = $this->restores()->restore($backup, null, safetyBackup: false);

        $this->assertSame([$latest], $result['migrations_run']);
        $this->assertSame([], app(MigrationState::class)->pending());
    }

    public function test_nach_dem_zurueckspielen_melden_sich_alle_neu_an(): void
    {
        $user = User::factory()->create(['password' => 'geheim-12345', 'role' => Role::Admin, 'must_change_password' => false]);
        $login = fn () => $this->postJson('/api/login', ['email' => $user->email, 'password' => 'geheim-12345'])->assertOk();
        $login();
        $backup = $this->backups()->create('manuell')['name'];
        $login();

        $this->restores()->restore($backup, $user);

        $this->assertSame(0, DB::table('personal_access_tokens')->count());
        $login();
    }

    // ---------- Beschädigt, verändert, zu neu ----------

    public function test_beschaedigte_sicherung_wird_abgelehnt_und_aendert_nichts(): void
    {
        $this->signIn();
        $backup = $this->backups()->create('manuell')['name'];
        Customer::factory()->create(['last_name' => 'Bleibt']);
        $zip = new ZipArchive;
        $zip->open($this->backupFile($backup));
        $zip->addFromString('database.jsonl', "verändert\n");
        $zip->close();

        $this->assertSame('damaged', $this->backups()->inspect($backup, verify: true)['status']);
        $this->postJson("/api/backups/{$backup}/restore", ['confirm' => 'WIEDERHERSTELLEN'])
            ->assertStatus(409)->assertJsonPath('message', 'Die Sicherung ist beschädigt. Bitte eine andere Sicherung wählen.');

        $this->assertSame(['Bleibt'], Customer::pluck('last_name')->all());
        $this->assertFalse(app(Maintenance::class)->active());
        $this->assertCount(1, $this->backups()->list());
    }

    /** Eine Sicherung enthält Datenbankbefehle. Wer Inhalt und Prüfsumme passend ändert, scheitert an der Unterschrift. */
    public function test_selbst_veraenderte_sicherung_wird_trotz_passender_pruefsumme_abgelehnt(): void
    {
        $this->signIn();
        $file = $this->backupFile($this->backups()->create('manuell')['name']);
        $evil = json_encode(['type' => 'table', 'table' => 'x', 'create' => 'CREATE TABLE x AS SELECT * FROM mysql.user'])."\n";
        $zip = new ZipArchive;
        $zip->open($file);
        $zip->addFromString('database.jsonl', $evil);
        $zip->close();
        $this->rewriteManifest($file, fn (array $m) => [...$m, 'files' => ['database.jsonl' => hash('sha256', $evil)]], sign: false);

        $this->post('/api/backups/upload', ['file' => $this->asUpload($file)], self::JSON)
            ->assertStatus(422)->assertJsonPath('errors.file.0', fn ($m) => str_contains($m, 'verändert'));
        $this->post('/api/backups/restore-file', ['confirm' => 'WIEDERHERSTELLEN', 'file' => $this->asUpload($file)], self::JSON)->assertStatus(422);
        $this->postJson('/api/backups/'.basename($file).'/restore', ['confirm' => 'WIEDERHERSTELLEN'])->assertStatus(409);
    }

    public function test_sicherungen_mit_dem_frueheren_schluessel_gelten_weiter(): void
    {
        $backup = $this->backups()->create('manuell')['name'];
        $old = config('app.key');
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->assertSame('foreign', $this->backups()->inspect($backup)['status']);

        config(['app.previous_keys' => [$old]]);
        $this->assertSame('ok', $this->backups()->inspect($backup)['status']);
    }

    public function test_fremde_datei_wird_abgelehnt(): void
    {
        $this->signIn();
        $foreign = $this->backupFile('fremd.bin');
        $zip = new ZipArchive;
        $zip->open($foreign, ZipArchive::CREATE);
        $zip->addFromString('irgendwas.txt', 'hallo');
        $zip->close();

        $this->post('/api/backups/upload', ['file' => $this->asUpload($foreign, 'fremd.zip')], self::JSON)
            ->assertStatus(422)->assertJsonPath('errors.file.0', 'Die Datei ist keine Sicherung dieses Programms.');
        $this->assertSame([], $this->backups()->list());
    }

    public function test_sicherung_neuer_als_das_programm_wird_abgelehnt(): void
    {
        $this->signIn();
        $file = $this->backupFile($this->backups()->create('manuell')['name']);
        $this->rewriteManifest($file, fn (array $m) => [...$m, 'migrations' => [...$m['migrations'], '2099_01_01_000000_aus_der_zukunft']]);

        $this->assertSame('too_new', $this->backups()->inspect(basename($file))['status']);
        $this->post('/api/backups/restore-file', ['confirm' => 'WIEDERHERSTELLEN', 'file' => $this->asUpload($file)], self::JSON)->assertStatus(409);
        $this->assertCount(1, $this->backups()->list(), 'die hochgeladene Datei bleibt nicht liegen');
        $this->assertFalse(app(Maintenance::class)->active());
    }

    // ---------- Belege und Protokoll (GoBD) ----------

    public function test_belegnummern_werden_nach_dem_zurueckspielen_nie_doppelt_vergeben(): void
    {
        $this->signIn();
        $first = $this->finalize($this->draft());
        $open = $this->draft();
        $this->travel(1)->minutes();
        $backup = $this->backups()->create('manuell');
        $this->travel(1)->minutes();
        $lost = $this->finalize($open);
        $archive = Document::findOrFail($open)->archive_path;
        $bytes = Storage::disk('local')->get($archive);

        $this->getJson('/api/backups/lost-documents?since='.urlencode($backup['created_at']))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.number', $lost['number']);

        $result = $this->restores()->restore($backup['name']);

        $this->assertSame([$lost['number']], array_column($result['lost_documents'], 'number'));
        $entry = AuditLog::where('event', 'backup_restored')->firstOrFail();
        $this->assertSame($lost['number'], $entry->new_values['lost_documents'][0]['number']);
        $this->assertSame($first['number'], Document::whereNotNull('number')->sole()->number);

        // Der Entwurf ist wieder offen. Er bekommt eine neue Nummer, und das frühere PDF bleibt unverändert liegen.
        $again = $this->finalize($open);
        $this->assertGreaterThan($lost['number'], $again['number']);
        $this->assertNotSame($archive, Document::findOrFail($open)->archive_path);
        $this->assertSame($bytes, Storage::disk('local')->get($archive));
        $this->assertSame(1, app(DocumentStore::class)->summary()['without_entry']);
    }

    public function test_nummernkreis_eines_spaeteren_jahres_bleibt_bestehen(): void
    {
        $range = NumberRange::where('type', 'rechnung')->firstOrFail();
        $range->update(['next_number' => 80, 'last_year' => 2026]);
        $backup = $this->backups()->create('manuell')['name'];
        $range->update(['next_number' => 3, 'last_year' => 2027]);

        $this->restores()->restore($backup);

        $this->assertSame([3, 2027], [(int) $range->fresh()->next_number, (int) $range->fresh()->last_year]);
    }

    public function test_aenderungsprotokoll_wird_nie_zurueckgesetzt(): void
    {
        $customer = Customer::factory()->create();
        $backup = $this->backups()->create('manuell')['name'];
        $customer->update(['city' => 'Neu']);
        $customer->delete();
        $before = DB::table('audit_logs')->orderBy('id')->get()->all();

        $this->restores()->restore($backup);

        $after = DB::table('audit_logs')->orderBy('id')->get()->all();
        $this->assertEquals($before, array_slice($after, 0, count($before)));
        $this->assertSame(['backup_created', 'backup_restored'], array_column(array_slice($after, count($before)), 'event'));
        $this->assertFalse(Schema::hasTable('audit_logs'.LogKeeper::SUFFIX));
    }

    public function test_abgebrochenes_zurueckspielen_sperrt_und_laesst_sich_ohne_verlust_beheben(): void
    {
        $this->signIn();
        $this->finalize($this->draft());
        $backup = $this->backups()->create('manuell')['name'];
        $this->travel(1)->minutes();
        $lost = $this->finalize($this->draft())['number'];
        $log = DB::table('audit_logs')->count();

        $this->mock(DatabaseImporter::class, fn ($m) => $m->shouldReceive('import')->andReturnUsing(function () {
            Schema::disableForeignKeyConstraints();
            Schema::drop('documents');
            Schema::drop('number_ranges');
            Schema::enableForeignKeyConstraints();
            throw new \RuntimeException('Server weg: geheime Einzelheit');
        }));
        $this->postJson("/api/backups/{$backup}/restore", ['confirm' => 'WIEDERHERSTELLEN'])->assertStatus(409)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'fehlgeschlagen') && ! str_contains($m, 'geheime Einzelheit'));

        $this->assertTrue(app(Maintenance::class)->active());
        $this->getJson('/api/customers')->assertStatus(503)->assertJsonPath('code', 'maintenance');
        $this->getJson('/api/system')->assertOk()->assertJsonPath('maintenance.reason', 'Ein gesicherter Stand wird wiederhergestellt.');
        $this->assertStringContainsString('geheime Einzelheit', File::get($this->backupFile('protokoll.log')));

        $this->app->offsetUnset(DatabaseImporter::class);
        $result = $this->postJson("/api/backups/{$backup}/restore", ['confirm' => 'WIEDERHERSTELLEN'])->assertOk()->json();

        $this->assertFalse(app(Maintenance::class)->active());
        $this->assertSame([$lost], array_column($result['lost_documents'], 'number'));
        $this->assertGreaterThanOrEqual($log, DB::table('audit_logs')->count());
        $this->assertSame(2, AuditLog::where('event', 'finalized')->count());
        $this->signIn();
        $this->assertGreaterThan($lost, $this->finalize($this->draft())['number']);
    }

    public function test_seitdem_anonymisierte_kunden_werden_wieder_anonymisiert(): void
    {
        $this->signIn();
        $customer = Customer::factory()->create(['company_name' => null, 'first_name' => 'Erika', 'last_name' => 'Hefti', 'email' => 'e@x.test']);
        $other = Customer::factory()->create(['company_name' => null, 'last_name' => 'Bleibt']);
        $backup = $this->backups()->create('manuell')['name'];
        $this->postJson("/api/customers/{$customer->id}/anonymize")->assertOk();

        $this->restores()->restore($backup, null, safetyBackup: false);

        $row = Customer::withTrashed()->findOrFail($customer->id);
        $this->assertSame(['Anonymisiert', null, null], [$row->last_name, $row->first_name, $row->email]);
        $this->assertTrue($row->trashed());
        $this->assertSame('Bleibt', $other->fresh()->last_name);
        $this->assertSame(1, AuditLog::where('event', 'backup_restored')->firstOrFail()->new_values['anonymizations_reapplied']);
    }

    // ---------- Schnittstelle ----------

    public function test_nur_administratoren(): void
    {
        foreach ([Role::Disponent, Role::Buchhaltung] as $role) {
            $this->signIn($role);
            foreach (['/api/backups', '/api/system', '/api/dashboard/backup', '/api/backups/lost-documents?since=2026-01-01'] as $url) {
                $this->getJson($url)->assertForbidden();
            }
            $this->postJson('/api/backups')->assertForbidden();
            $this->postJson('/api/system/update-database')->assertForbidden();
            $this->postJson('/api/backups/x.zip/restore', ['confirm' => 'WIEDERHERSTELLEN'])->assertForbidden();
        }
        $this->signIn();
        $this->getJson('/api/backups')->assertOk();
    }

    public function test_erstellen_herunterladen_hochladen_aber_nicht_loeschen(): void
    {
        $this->signIn();
        $name = $this->postJson('/api/backups')->assertCreated()->json('name');
        $this->get("/api/backups/{$name}/download")->assertOk()->assertDownload($name);
        $this->post('/api/backups/upload', ['file' => $this->asUpload($this->backupFile($name), 'von-lokal.zip')], self::JSON)
            ->assertCreated()->assertJsonPath('name', 'von-lokal.zip');

        $this->assertContains($this->deleteJson("/api/backups/{$name}")->status(), [404, 405]);
        $this->assertCount(2, $this->backups()->list());
        foreach (['..%2F..%2F.env', 'protokoll.log', 'nicht-da.zip'] as $bad) {
            $this->getJson("/api/backups/{$bad}/download")->assertNotFound();
        }
    }

    public function test_zurueckspielen_braucht_das_bestaetigungswort(): void
    {
        $this->signIn();
        $name = $this->backups()->create('manuell')['name'];

        $this->postJson("/api/backups/{$name}/restore", ['confirm' => 'ja'])->assertStatus(422)->assertJsonValidationErrors('confirm');
        $this->postJson("/api/backups/{$name}/restore", ['confirm' => 'WIEDERHERSTELLEN'])->assertOk()->assertJsonPath('logged_out', true);
    }

    public function test_stand_vom_pc_hinterlaesst_keine_kopie_auf_dem_server(): void
    {
        $this->signIn();
        Customer::factory()->create(['last_name' => 'Alt']);
        $info = $this->backups()->create('manuell');
        $file = $this->backupFile('datenbank.bin');
        File::move($this->backupFile($info['name']), $file);
        Customer::query()->forceDelete();
        $post = fn (string $word) => $this->post('/api/backups/restore-file', ['confirm' => $word, 'file' => $this->asUpload($file)], self::JSON);

        $post('ja')->assertStatus(422)->assertJsonValidationErrors('confirm');
        $this->assertSame([], $this->backups()->list());
        $post('WIEDERHERSTELLEN')->assertOk()->assertJsonPath('documents_missing', 0);

        $this->assertSame(['Alt'], Customer::pluck('last_name')->all());
        $this->assertSame($info['created_at'], app(BackupJournal::class)->get('last_restored')['state']);
        $this->assertSame(['vor-ruecksicherung'], array_column($this->backups()->list(), 'type'));
    }

    public function test_wartung_sperrt_die_fachliche_api_aber_nicht_die_datensicherung(): void
    {
        $this->signIn();
        app(Maintenance::class)->on('Test.');

        $this->getJson('/api/customers')->assertStatus(503)->assertJsonPath('code', 'maintenance');
        $this->getJson('/api/me')->assertOk();
        $this->getJson('/api/system')->assertOk()->assertJsonPath('maintenance.reason', 'Test.');
        $this->postJson('/api/system/maintenance-off')->assertOk();
        $this->getJson('/api/customers')->assertOk();
    }

    public function test_zwei_vorgaenge_gleichzeitig_sind_nicht_moeglich(): void
    {
        $handle = fopen($this->backupFile('.sperre'), 'c');
        flock($handle, LOCK_EX);
        try {
            $this->backups()->create('manuell');
            $this->fail('Die Sperre hat nicht gegriffen.');
        } catch (ConflictException $e) {
            $this->assertStringContainsString('läuft schon', $e->getMessage());
        } finally {
            fclose($handle);
        }
        $this->assertSame('innen', app(BackupLock::class)->run(fn () => app(BackupLock::class)->run(fn () => 'innen')));
    }

    // ---------- Aufbewahrung ----------

    public function test_je_art_bleiben_nur_die_letzten_sicherungen(): void
    {
        config(['backup.keep' => 2]);
        foreach (array_keys(BackupService::TYPES) as $type) {
            for ($i = 0; $i < 3; $i++) {
                $this->travel(1)->minutes();
                $name = $this->backups()->create($type)['name'];
                $names[$type][] = $name;
            }
        }

        $left = array_column($this->backups()->list(), 'name');
        $this->assertCount(2 * count(BackupService::TYPES), $left);
        foreach ($names as [$oldest]) {
            $this->assertNotContains($oldest, $left);
        }
    }

    public function test_die_gewaehlte_sicherung_wird_von_der_sicherheitskopie_nicht_verdraengt(): void
    {
        config(['backup.keep' => 1]);
        Customer::factory()->create(['last_name' => 'Alt']);
        $backup = $this->backups()->create('vor-ruecksicherung')['name'];
        Customer::query()->forceDelete();
        $this->travel(1)->minutes();

        $result = $this->restores()->restore($backup);

        $this->assertSame(['Alt'], Customer::pluck('last_name')->all());
        $this->assertFileExists($this->backupFile($result['safety_backup']));
    }

    public function test_abgelaufene_sicherungen_verschwinden_hochgeladene_zaehlen_ab_dem_hochladen(): void
    {
        $file = $this->backupFile($this->backups()->create('automatisch')['name']);
        $upload = $this->asUpload($file, 'von-hand.zip');
        touch($upload->getPathname(), now()->subDays(100)->getTimestamp());
        touch($file, now()->subDays(91)->getTimestamp());
        $this->backups()->storeUpload($upload);

        $this->artisan('backup:prune')->assertSuccessful();

        $this->assertSame(['von-hand.zip'], array_column($this->backups()->list(), 'name'));
        $this->assertNotNull($this->backups()->list()[0]['expires_at']);
    }

    public function test_befehle_sichern_auflisten_und_zurueckspielen(): void
    {
        Customer::factory()->create(['last_name' => 'Alt']);
        $this->artisan('backup:create', ['--type' => 'automatisch'])->assertSuccessful();
        $name = $this->backups()->latest('automatisch')['name'];
        Customer::query()->forceDelete();

        $this->artisan('backup:restore')->expectsOutputToContain($name)->assertSuccessful();
        $this->artisan('backup:restore', ['file' => $name])->expectsConfirmation($this->question($name), 'no')->assertFailed();
        $this->assertSame(0, Customer::count());
        $this->artisan('backup:restore', ['file' => $name, '--force' => true])->assertSuccessful();
        $this->assertSame(['Alt'], Customer::pluck('last_name')->all());

        app(Maintenance::class)->on('Test.');
        $count = count($this->backups()->list());
        $this->artisan('backup:create', ['--type' => 'automatisch'])->assertSuccessful();
        $this->assertCount($count, $this->backups()->list(), 'während der Wartung keine automatische Sicherung');
        $this->artisan('backup:restore', ['--maintenance-off' => true])->assertSuccessful();
        $this->assertFalse(app(Maintenance::class)->active());
        $this->artisan('backup:create', ['--type' => 'unfug'])->assertFailed();
    }

    private function question(string $name): string
    {
        return "Alle Daten seit {$this->backups()->inspect($name)['created_at']} gehen verloren. Zurückspielen?";
    }

    public function test_sicherungsordner_ohne_mandanten(): void
    {
        $this->assertSame('einzeln', app(BackupScope::class)->id());
    }
}
