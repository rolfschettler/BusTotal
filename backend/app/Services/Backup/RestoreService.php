<?php

namespace App\Services\Backup;

use App\Exceptions\ConflictException;
use App\Models\AuditLog;
use App\Models\SuperadminAuditLog;
use App\Models\User;
use App\Services\CustomerAnonymizer;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Spielt eine Sicherung zurück (docs/DATENSICHERUNG.md, Abschnitt 4), immer nur für die aktuelle Firma:
 * prüfen → Sicherheitskopie → Wartungsmodus → Datenbank ersetzen → fehlende Migrationen → Protokoll und Belegnummern
 * fortführen → Anonymisierungen erneut anwenden → alle abmelden → Wartungsmodus aus.
 *
 * Archivierte Belege bleiben liegen, wie sie sind. Fehlen danach welche, kommen sie vom PC zurück (`DocumentStore::putMissing`).
 *
 * Schlägt ein Schritt nach dem Einschalten des Wartungsmodus fehl, bleibt er an. Die Sicherheitskopie lässt sich dann
 * über die Seite „Weitere Sicherungen“ oder `php artisan backup:restore` zurückspielen.
 */
class RestoreService
{
    public const CONFIRM_WORD = 'WIEDERHERSTELLEN';

    public function __construct(
        private BackupScope $scope,
        private BackupService $backups,
        private DatabaseImporter $importer,
        private LogKeeper $logs,
        private DocumentNumbers $numbers,
        private Maintenance $maintenance,
        private BackupJournal $journal,
        private CustomerAnonymizer $anonymizer,
        private DocumentStore $documents,
        private BackupLock $lock,
    ) {}

    /**
     * @param  bool  $anyOrigin  auch eine Sicherung eines anderen Servers oder einer anderen Firma; nur für den Betreiber auf der Konsole
     * @return array{restored: string, safety_backup: ?string, migrations_run: list<string>, documents_missing: ?int, lost_documents: list<array{number: string, label: string, finalized_at: string}>}
     *                                                                                                                                                                                                  documents_missing: Dokumente dieses Stands, die auf dem Server fehlen; null: nicht feststellbar
     */
    public function restore(string $name, ?User $actor = null, bool $safetyBackup = true, bool $anyOrigin = false): array
    {
        return $this->lock->run(fn () => $this->run($name, $actor, $safetyBackup, $anyOrigin));
    }

    private function run(string $name, ?User $actor, bool $safetyBackup, bool $anyOrigin): array
    {
        @set_time_limit(0);
        ignore_user_abort(true);

        $info = $this->backups->inspect($name, verify: true, anyOrigin: $anyOrigin);
        $this->backups->assertRestorable($info);
        $central = $this->scope->isCentral();
        $who = $actor ? ['name' => $actor->name, 'email' => $actor->email] : null;

        $safety = $safetyBackup ? $this->backups->create('vor-ruecksicherung', $actor, protect: $name)['name'] : null;

        $this->maintenance->on('Ein gesicherter Stand wird wiederhergestellt.');
        $this->journal->write('rücksicherung-start', $name.($safety ? ", Sicherheitskopie {$safety}" : ''), $actor);

        $work = $this->backups->directory().'/.ruecksicherung-'.Str::random(8);
        try {
            // Erst entpacken: Ist kein Platz mehr, ist noch nichts verändert.
            $this->extractDatabase($this->backups->path($name), $work);

            $central || $this->numbers->remember($info['created_at']);
            $this->logs->setAside();
            $this->importer->import($work.'/database.jsonl');
            $migrations = $info['pending_after_restore'];
            if ($migrations !== []) {
                Artisan::call('migrate', $this->scope->migrateOptions());
            }
            $this->logs->putBack();

            $lost = [];
            $reapplied = 0;
            if (! $central) {
                $this->numbers->carryForward();
                $lost = $this->numbers->lost();
                $reapplied = $this->anonymizer->reapply();
                if ($anyOrigin) {
                    $this->dropUnreadableSecrets();
                    // Mit den Daten einer anderen Firma kommen auch echte Kunden: Ihr Postfach darf von hier aus nie senden
                    DB::table('mail_settings')->update(['password' => null]);
                }
            }

            // Danach gelten die Benutzer der Sicherung: Alle melden sich neu an.
            if (Schema::hasTable('personal_access_tokens')) {
                DB::table('personal_access_tokens')->delete();
            }

            $details = [
                'file' => $name,
                'state' => $info['created_at'],
                'safety_backup' => $safety,
                'by' => $who,
                'migrations_run' => $migrations,
                'anonymizations_reapplied' => $reapplied,
                'lost_documents' => $lost,
            ];
            $central
                ? SuperadminAuditLog::record('backup_restored', null, null, $details)
                : AuditLog::record('backup_restored', null, null, $details);
            $this->journal->set('last_restored', ['at' => now()->toIso8601String(), 'state' => $info['created_at']]);
            $this->numbers->forget();
            $this->journal->write('rücksicherung-ende', $name.' erfolgreich'
                .($lost !== [] ? ', nicht mehr enthalten: '.implode(', ', array_column($lost, 'number')) : ''), $actor);
        } catch (Throwable $e) {
            // Die technische Ursache steht im Protokoll, nicht in der Meldung.
            $this->journal->write('rücksicherung-fehler', $name.': '.$e->getMessage(), $actor);
            report($e);
            throw new ConflictException(
                'Das Wiederherstellen ist fehlgeschlagen. Das Programm bleibt für alle gesperrt, bis ein Stand vollständig wiederhergestellt ist.'
                .($safety ? " Der Stand von vorher liegt in der Sicherung {$safety} (Datensicherung, Weitere Sicherungen)." : ''),
                $e,
            );
        } finally {
            File::deleteDirectory($work);
        }

        $this->maintenance->off();

        return [
            'restored' => $name,
            'safety_backup' => $safety,
            'migrations_run' => $migrations,
            'documents_missing' => $central ? null : rescue(fn () => $this->documents->summary()['missing']),
            'lost_documents' => $lost,
        ];
    }

    /**
     * Zugangsschlüssel sind mit dem APP_KEY des Servers verschlüsselt. Aus der Sicherung eines anderen Servers sind sie nicht
     * lesbar und würden die Einstellungen mit einem Fehler sperren. Sie müssen neu eingetragen werden.
     */
    private function dropUnreadableSecrets(): void
    {
        foreach (DB::table('service_credentials')->pluck('api_key', 'id') as $id => $value) {
            $this->readable($value) || DB::table('service_credentials')->where('id', $id)->delete();
        }
        foreach (DB::table('users')->whereNotNull('temporary_password')->pluck('temporary_password', 'id') as $id => $value) {
            $this->readable($value) || DB::table('users')->where('id', $id)->update(['temporary_password' => null]);
        }
    }

    private function readable(string $value): bool
    {
        try {
            Crypt::decryptString($value);

            return true;
        } catch (DecryptException) {
            return false;
        }
    }

    private function extractDatabase(string $zipPath, string $target): void
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Die Sicherung ist nicht lesbar.');
        }
        try {
            File::ensureDirectoryExists($target);
            if (! $zip->extractTo($target, 'database.jsonl')) {
                throw new RuntimeException('Die Sicherung konnte nicht entpackt werden.');
            }
        } finally {
            $zip->close();
        }
    }
}
