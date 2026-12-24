<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsForBackupScopes;
use App\Services\Backup\BackupService;
use Illuminate\Console\Command;

/**
 * Entfernt Sicherungen, die älter als `backup.max_age_days` sind. Läuft täglich: Gelöschte Personendaten sollen auch dann nicht
 * länger in Sicherungen bleiben, wenn keine neuen dazukommen.
 */
class BackupPrune extends Command
{
    use RunsForBackupScopes;

    protected $signature = 'backup:prune
        {--tenant= : Nur diese Firma (Unterdomäne)}
        {--zentral : Nur die zentrale Datenbank}';

    protected $description = 'Abgelaufene Sicherungen entfernen';

    public function handle(BackupService $backups): int
    {
        $removed = 0;
        $result = $this->forBackupScopes(function () use ($backups, &$removed) {
            $removed += $backups->prune();
        });
        $this->info("{$removed} Sicherung(en) entfernt.");

        return $result;
    }
}
