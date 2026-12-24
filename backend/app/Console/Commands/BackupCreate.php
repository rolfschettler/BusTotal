<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsForBackupScopes;
use App\Services\Backup\BackupScope;
use App\Services\Backup\BackupService;
use App\Services\Backup\Maintenance;
use App\Services\Backup\MigrationState;
use Illuminate\Console\Command;

/**
 * Sicherung erstellen (docs/DATENSICHERUNG.md): zentrale Datenbank und alle Firmen. Wird vom Deploy und täglich vom Zeitplan
 * aufgerufen; im Alltag erstellt jede Firma ihre Sicherungen auf der Seite Datensicherung.
 */
class BackupCreate extends Command
{
    use RunsForBackupScopes;

    protected $signature = 'backup:create
        {--type=manuell : manuell, automatisch oder deploy}
        {--tenant= : Nur diese Firma (Unterdomäne)}
        {--zentral : Nur die zentrale Datenbank}';

    protected $description = 'Datenbanken sichern (Dokumente sichert die Seite Datensicherung auf den PC)';

    public function handle(BackupScope $scope, BackupService $backups, Maintenance $maintenance, MigrationState $migrations): int
    {
        $type = (string) $this->option('type');
        if (! in_array($type, ['manuell', 'automatisch', 'deploy'], true)) {
            $this->error('--type muss manuell, automatisch oder deploy sein.');

            return self::FAILURE;
        }

        return $this->forBackupScopes(function () use ($scope, $backups, $maintenance, $migrations, $type) {
            if ($maintenance->active() && $type !== 'manuell') {
                // Ein halb zurückgespielter Stand würde sonst nach und nach die guten Sicherungen verdrängen.
                $this->warn("  {$scope->slug()}: übersprungen, der Wartungsmodus ist an.");

                return;
            }
            if ($migrations->ran() === []) {
                $this->line("  {$scope->slug()}: noch leer, nichts zu sichern.");

                return;
            }
            $info = $backups->create($type);
            $this->line("  {$scope->slug()}: {$info['name']} (".number_format($info['size'] / 1024, 0, ',', '.').' KB)');
        }, activeOnly: $type === 'deploy');
    }
}
