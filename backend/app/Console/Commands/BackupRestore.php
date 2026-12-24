<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\SelectsTenant;
use App\Services\Backup\BackupService;
use App\Services\Backup\Maintenance;
use App\Services\Backup\RestoreService;
use App\Tenancy\TenantManager;
use Illuminate\Console\Command;
use Throwable;

/**
 * Notweg des Betreibers, falls die App selbst nicht läuft: Sicherung zurückspielen oder den Wartungsmodus einer Firma beenden.
 * Im Alltag geht beides über die Seite Datensicherung. Die zentrale Datenbank lässt sich nur hier zurückspielen.
 *
 *   php artisan backup:restore --tenant=<firma>                      Sicherungen auflisten
 *   php artisan backup:restore <datei> --tenant=<firma>              zurückspielen
 *   php artisan backup:restore --maintenance-off --tenant=<firma>    Wartungsmodus beenden
 *   php artisan backup:restore <datei> --zentral                     zentrale Datenbank
 */
class BackupRestore extends Command
{
    use SelectsTenant;

    protected $signature = 'backup:restore
        {file? : Dateiname im Sicherungsordner der Firma}
        {--tenant= : Unterdomäne der Firma}
        {--zentral : Zentrale Datenbank statt einer Firma}
        {--force : ohne Rückfrage}
        {--andere-herkunft : Auch Sicherungen eines anderen Servers oder einer anderen Firma (Umzug)}
        {--maintenance-off : nur den Wartungsmodus beenden}';

    protected $description = 'Datensicherung zurückspielen (Notweg ohne Oberfläche)';

    public function handle(TenantManager $manager, BackupService $backups, RestoreService $restore, Maintenance $maintenance): int
    {
        if ($this->option('zentral') && $manager->enabled()) {
            $manager->useCentral();
            $this->line('Zentrale Datenbank');
        } elseif (($code = $this->selectTenant()) !== null) {
            return $code;
        }

        try {
            return $this->perform($backups, $restore, $maintenance);
        } finally {
            $manager->current() && $manager->deactivate();
        }
    }

    private function perform(BackupService $backups, RestoreService $restore, Maintenance $maintenance): int
    {
        if ($this->option('maintenance-off')) {
            $maintenance->off();
            $this->info('Wartungsmodus beendet.');

            return self::SUCCESS;
        }

        $file = $this->argument('file');
        if (! $file) {
            $this->table(['Datei', 'Erstellt', 'Art', 'Herkunft', 'Zustand'], array_map(fn (array $b) => [
                $b['name'], $b['created_at'], $b['type_label'], $b['origin'], $b['problem'] ?? 'ok',
            ], $backups->list()));

            return self::SUCCESS;
        }

        try {
            $anyOrigin = (bool) $this->option('andere-herkunft');
            $info = $backups->inspect($file, verify: true, anyOrigin: $anyOrigin);
            if ($info['status'] !== 'ok') {
                $this->error($info['problem']);

                return self::FAILURE;
            }
            if ($anyOrigin) {
                $this->warn('Die Herkunft wird nicht geprüft. Eine Sicherung enthält Datenbankbefehle: nur Dateien verwenden, die aus einer eigenen Installation stammen.');
            }
            if (! $this->option('force') && ! $this->confirm("Alle Daten seit {$info['created_at']} gehen verloren. Zurückspielen?")) {
                return self::FAILURE;
            }

            $result = $restore->restore($file, anyOrigin: $anyOrigin);
        } catch (Throwable $e) {
            $this->error($e->getMessage() ?: 'Die Sicherung wurde nicht gefunden.');

            return self::FAILURE;
        }

        $this->info("Zurückgespielt: {$result['restored']}. Sicherheitskopie: {$result['safety_backup']}.");
        if ($result['lost_documents'] !== []) {
            $this->warn('Nicht mehr im Programm: '.implode(', ', array_column($result['lost_documents'], 'number')));
        }

        return self::SUCCESS;
    }
}
