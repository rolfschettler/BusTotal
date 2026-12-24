<?php

namespace App\Console\Commands\Concerns;

use App\Models\Tenant;
use App\Services\Backup\BackupScope;
use App\Tenancy\TenantManager;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Für Befehle der Datensicherung: Sie laufen für die zentrale Datenbank und für jede Firma einzeln.
 * Optionen des Befehls: {--tenant= : Unterdomäne} und {--zentral}. Ohne beides: alles nacheinander.
 */
trait RunsForBackupScopes
{
    /**
     * Führt $action je Datenbank aus. Fällt eine aus, laufen die übrigen trotzdem.
     *
     * @param  callable(): void  $action
     * @return int Fehlercode des Befehls
     */
    protected function forBackupScopes(callable $action, bool $activeOnly = false): int
    {
        $manager = app(TenantManager::class);
        if (! $manager->enabled()) {
            return $this->guarded($action) ? self::SUCCESS : self::FAILURE;
        }

        $ok = true;
        $only = $this->option('tenant') ?: null;

        if ($only === null) {
            $manager->useCentral();
            // Erste Einrichtung: Es gibt noch nichts zu sichern.
            if (! Schema::hasTable('tenants')) {
                $this->line('Die zentrale Datenbank ist noch nicht eingerichtet, es gibt nichts zu tun.');

                return self::SUCCESS;
            }
            $ok = $this->guarded($action);
            if ($this->option('zentral')) {
                return $ok ? self::SUCCESS : self::FAILURE;
            }
        }

        // Auch gesperrte Firmen: Ihre Daten bleiben aufbewahrungspflichtig.
        $tenants = Tenant::query()->orderBy('subdomain')
            ->when($only, fn ($q) => $q->where('subdomain', $only))
            ->when($activeOnly && ! $only, fn ($q) => $q->where('is_active', true))
            ->get();
        if ($only !== null && $tenants->isEmpty()) {
            $this->error("Es gibt keine Firma mit der Unterdomäne \"{$only}\".");

            return self::FAILURE;
        }

        foreach ($tenants as $tenant) {
            try {
                $manager->activate($tenant);
                $ok = $this->guarded($action) && $ok;
            } finally {
                $manager->deactivate();
            }
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function guarded(callable $action): bool
    {
        try {
            $action();

            return true;
        } catch (Throwable $e) {
            report($e);
            $this->error('  '.app(BackupScope::class)->slug().': FEHLER – '.$e->getMessage());

            return false;
        }
    }
}
