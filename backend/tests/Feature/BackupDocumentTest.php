<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\Document;
use App\Services\Backup\BackupJournal;
use App\Services\Backup\Maintenance;
use Database\Seeders\SettingsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MakesBackups;
use Tests\Concerns\ResetsDatabase;
use Tests\TestCase;

/** Dokumente für die Sicherung auf einen PC und die Aufforderung dazu auf der Startseite (docs/DATENSICHERUNG.md). */
class BackupDocumentTest extends TestCase
{
    use MakesBackups, ResetsDatabase;

    private const CONTENT = "%PDF-1.4\nInhalt";

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetDatabase();
        Storage::fake('local');
        $this->seed(SettingsSeeder::class);
        $this->signIn();
    }

    /** Legt einen archivierten Beleg an und liefert seinen Pfad in der Sicherung. */
    private function archived(string $number = 'RE-2027-00001', string $content = self::CONTENT): string
    {
        $doc = Document::query()->make();
        $doc->forceFill([
            'type' => 'rechnung', 'status' => 'festgeschrieben', 'number' => $number, 'finalized_at' => now(),
            'customer_id' => Customer::factory()->create()->id, 'recipient' => [], 'document_date' => '2027-01-01',
        ])->save();
        $path = "archive/documents/{$doc->id}.pdf";
        DB::table('documents')->where('id', $doc->id)->update(['archive_path' => $path, 'archive_sha256' => hash('sha256', $content)]);
        Storage::disk('local')->put($path, $content);

        return "belege/{$doc->id}.pdf";
    }

    private function disk(string $path): string
    {
        return str_replace('belege/', 'archive/documents/', $path);
    }

    private function putBack(string $path, string $content = self::CONTENT): TestResponse
    {
        return $this->post('/api/backup-documents/file', ['path' => $path, 'file' => UploadedFile::fake()->createWithContent('egal.pdf', $content)], self::JSON);
    }

    private function fileUrl(string $path): string
    {
        return '/api/backup-documents/file?path='.urlencode($path);
    }

    private function logo(): string
    {
        $this->post('/api/settings/logo', ['logo' => UploadedFile::fake()->image('logo.png', 20, 20)], self::JSON)->assertOk();

        return CompanySetting::current()->logo_path;
    }

    public function test_bestand_und_abruf_von_belegen_und_logo(): void
    {
        $path = $this->archived();
        $logo = $this->logo();
        $bytes = Storage::disk('local')->get($logo);

        $this->getJson('/api/backup-documents')->assertOk()->assertExactJson(['data' => [
            ['path' => $path, 'size' => strlen(self::CONTENT), 'sha256' => hash('sha256', self::CONTENT), 'name' => 'Rechnung RE-2027-00001', 'missing' => false],
            ['path' => $logo, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'name' => 'Logo', 'missing' => false],
        ]]);
        $this->assertSame(self::CONTENT, $this->get($this->fileUrl($path))->assertOk()->streamedContent());
        $this->assertSame($bytes, $this->get($this->fileUrl($logo))->assertOk()->streamedContent());
    }

    public function test_fehlender_beleg_wird_gemeldet_und_kommt_unveraendert_zurueck(): void
    {
        $path = $this->archived();
        Storage::disk('local')->delete($this->disk($path));

        $this->getJson('/api/backup-documents')->assertJsonPath('data.0.missing', true)->assertJsonPath('data.0.size', 0);
        $this->getJson('/api/system')->assertJsonPath('documents.count', 1)->assertJsonPath('documents.missing', 1);
        $this->getJson($this->fileUrl($path))->assertStatus(409);

        $this->putBack($path, 'verändert')->assertStatus(422)->assertJsonValidationErrors('file');
        Storage::disk('local')->assertMissing($this->disk($path));

        $this->putBack($path)->assertNoContent();
        $this->assertSame(self::CONTENT, Storage::disk('local')->get($this->disk($path)));
        $this->assertCount(1, Storage::disk('local')->files('archive/documents'), 'keine Zwischendatei');
        $this->putBack($path)->assertStatus(409);
    }

    public function test_fehlendes_logo_kommt_zurueck_und_fruehere_bleiben_im_bestand(): void
    {
        $logo = $this->logo();
        $bytes = Storage::disk('local')->get($logo);
        Storage::disk('local')->delete($logo);

        $this->getJson('/api/backup-documents')->assertJsonPath('data.0.missing', true);
        $this->putBack($logo, $bytes)->assertNoContent();
        $this->deleteJson('/api/settings/logo')->assertOk();
        $this->getJson('/api/backup-documents')->assertJsonCount(1, 'data')->assertJsonPath('data.0.missing', false);
    }

    public function test_beschaedigter_beleg_wird_nicht_ausgeliefert(): void
    {
        $path = $this->archived();
        Storage::disk('local')->put($this->disk($path), 'kaputt');

        $this->getJson($this->fileUrl($path))->assertStatus(409)->assertJsonPath('message', 'Das Dokument auf dem Server ist beschädigt.');
    }

    public function test_nur_pfade_aus_dem_bestand(): void
    {
        $this->archived();
        Storage::disk('local')->put('archive/documents/fremd.pdf', 'fremd');
        Storage::disk('local')->put('geheim.txt', 'geheim');

        foreach (['belege/fremd.pdf', 'belege/../../geheim.txt', '../geheim.txt', 'belege', 'logos/logo.png', 'archive/documents/fremd.pdf', 'belege/unbekannt.pdf'] as $path) {
            $this->getJson($this->fileUrl($path))->assertNotFound();
            $this->putBack($path)->assertNotFound();
        }
        $this->getJson('/api/backup-documents/file')->assertStatus(422);
    }

    public function test_nur_fuer_administratoren_und_auch_waehrend_der_wartung(): void
    {
        $path = $this->archived();
        app(Maintenance::class)->on('Test.');
        $this->getJson('/api/backup-documents')->assertOk();
        $this->get($this->fileUrl($path))->assertOk();

        $this->signIn(Role::Buchhaltung);
        $this->getJson('/api/backup-documents')->assertForbidden();
        $this->getJson($this->fileUrl($path))->assertForbidden();
        $this->putBack($path)->assertForbidden();
        $this->postJson('/api/backup-documents/synced', ['documents' => 1, 'missing' => 0])->assertForbidden();
    }

    public function test_archivierte_belege_bleiben_nach_dem_zurueckspielen_liegen_und_kommen_wieder_dazu(): void
    {
        $kept = $this->archived();
        $name = $this->backups()->create('manuell')['name'];
        $later = $this->archived('RE-2027-00002', 'nach der Sicherung');

        $safety = $this->restores()->restore($name)['safety_backup'];
        $this->signIn();

        $this->getJson('/api/system')->assertJsonPath('documents.count', 1)->assertJsonPath('documents.without_entry', 1);
        File::copy($this->backupFile($safety), $this->backupFile('kopie.bin'));
        $this->travel(200)->days();
        $this->artisan('backup:prune')->assertSuccessful();
        Storage::disk('local')->assertExists([$this->disk($kept), $this->disk($later)]);
        $this->travelBack();
        File::move($this->backupFile('kopie.bin'), $this->backupFile($safety));

        $this->restores()->restore($safety);
        $this->signIn();
        $this->getJson('/api/system')->assertJsonPath('documents.count', 2)->assertJsonPath('documents.without_entry', 0);
    }

    public function test_startseite_erinnert_bis_gesichert_ist(): void
    {
        $this->travelTo('2027-03-01 09:00');
        $state = fn () => $this->getJson('/api/dashboard/backup')->assertOk()->json();

        $this->assertSame(['due' => true, 'due_on' => '2027-03-01', 'last_full_backup_at' => null], $state());

        $this->postJson('/api/backup-documents/synced', ['documents' => 12, 'missing' => 0])->assertNoContent();
        $this->assertSame([false, '2027-03-08'], [$state()['due'], $state()['due_on']]);
        $this->assertEquals(['documents' => 12, 'missing' => 0], AuditLog::where('event', 'backup_saved_to_pc')->firstOrFail()->new_values);

        $this->travelTo('2027-03-07 12:00');
        $this->assertFalse($state()['due']);
        $this->travelTo('2027-03-07 23:30');   // in Deutschland schon der 8. März
        $this->assertTrue($state()['due']);
    }

    public function test_einzelner_download_zaehlt_nicht_und_zurueckspielen_behaelt_das_datum(): void
    {
        $name = $this->backups()->create('manuell')['name'];
        $this->get("/api/backups/{$name}/download")->assertOk();
        $this->assertNull(app(BackupJournal::class)->get('last_full_backup_at'));

        $this->postJson('/api/backup-documents/synced', ['documents' => 0, 'missing' => 0])->assertNoContent();
        $saved = app(BackupJournal::class)->get('last_full_backup_at');
        $this->restores()->restore($name, null, safetyBackup: false);
        $this->assertSame($saved, app(BackupJournal::class)->get('last_full_backup_at'));
    }

    public function test_vorhandenes_logo_bekommt_seine_pruefsumme_als_namen(): void
    {
        Storage::disk('local')->put('logos/ab12cd34ef567890.png', 'bild');
        CompanySetting::current()->forceFill(['logo_path' => 'logos/ab12cd34ef567890.png'])->save();

        (require database_path('migrations/2026_12_24_110000_name_logos_by_checksum.php'))->up();

        $this->assertSame('logos/logo-'.hash('sha256', 'bild').'.png', CompanySetting::current()->logo_path);
        Storage::disk('local')->assertExists([CompanySetting::current()->logo_path, 'logos/ab12cd34ef567890.png']);
    }
}
