<?php

namespace App\Services\Backup;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Throwable;

/**
 * „Datenbank aktualisieren“ für eine Firma, durch den Betreiber oder ihren Administrator (docs/DATENSICHERUNG.md, Abschnitt 5):
 * Sicherung → Wartungsmodus → ausstehende Migrationen → Wartungsmodus aus.
 * Rückgängig machen oder Neuaufbau gibt es bewusst nicht; der Weg zurück ist die Rücksicherung.
 */
class DatabaseUpdater
{
    public function __construct(
        private BackupScope $scope,
        private BackupService $backups,
        private MigrationState $migrations,
        private Maintenance $maintenance,
        private BackupJournal $journal,
        private BackupLock $lock,
    ) {}

    /** @return list<string> ausgeführte Migrationen; leer: Die Datenbank war schon aktuell */
    public function update(?Model $user = null): array
    {
        return $this->lock->run(function () use ($user) {
            @set_time_limit(0);
            ignore_user_abort(true);

            $pending = $this->migrations->pending();
            if ($pending === []) {
                return [];
            }

            // Eine noch leere Datenbank (Firma unfertig angelegt) hat nichts zu sichern.
            $safety = $this->migrations->ran() === [] ? null : $this->backups->create('vor-aktualisierung', $user)['name'];
            $this->maintenance->on('Die Datenbank wird aktualisiert.');

            try {
                Artisan::call('migrate', $this->scope->migrateOptions());
            } catch (Throwable $e) {
                $this->journal->write('aktualisierung-fehler', $e->getMessage(), $user);
                throw new \RuntimeException(
                    $e->getMessage().' Die Firma bleibt gesperrt, bis die Aktualisierung gelingt.'
                    .($safety ? " Der Stand von vorher liegt in der Sicherung {$safety}." : ''),
                    previous: $e,
                );
            }

            $this->maintenance->off();
            $this->journal->write('aktualisiert', implode(', ', $pending), $user);
            AuditLog::record('database_updated', null, null, ['migrations' => $pending, 'safety_backup' => $safety]);

            return $pending;
        });
    }
}
