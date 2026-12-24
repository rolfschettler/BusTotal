<?php

namespace App\Services\Backup;

use App\Tenancy\TenantManager;
use Illuminate\Support\Facades\File;

/**
 * Wessen Daten gerade gesichert oder zurückgespielt werden: die der aktuellen Firma, sonst die zentrale Datenbank.
 *
 * Alle Dienste der Datensicherung fragen hier nach Ordner, Kennung und Migrationen. Der Datenbankzugriff selbst läuft über die
 * Standardverbindung, die der TenantManager auf die Firma eingestellt hat. So kann keine Firma an den Ordner einer anderen kommen.
 */
class BackupScope
{
    private const CENTRAL = 'zentral';

    /** Nur ohne Mandanten (Tests, Einzelbetrieb): eine einzige Datenbank */
    private const SINGLE = 'einzeln';

    public function __construct(private TenantManager $tenants) {}

    /** Unveränderliche Kennung, zugleich Name des Unterordners. */
    public function id(): string
    {
        if (! $this->tenants->enabled()) {
            return self::SINGLE;
        }

        return $this->tenants->current()?->id ?? self::CENTRAL;
    }

    public function isCentral(): bool
    {
        return $this->id() === self::CENTRAL;
    }

    /** Kurzer Name für Dateinamen, z. B. die Unterdomäne. */
    public function slug(): string
    {
        return $this->tenants->current()?->subdomain ?? $this->id();
    }

    public function directory(): string
    {
        $dir = config('backup.path').'/'.$this->id();
        File::ensureDirectoryExists($dir);

        return $dir;
    }

    public function migrationsPath(): string
    {
        return $this->isCentral() ? 'database/migrations/central' : 'database/migrations';
    }

    /** Angaben für `artisan migrate`, damit nur diese eine Datenbank aufgebaut wird. */
    public function migrateOptions(): array
    {
        if (! $this->tenants->enabled()) {
            return ['--force' => true];
        }

        return $this->isCentral()
            ? ['--database' => config('tenancy.central_connection'), '--path' => $this->migrationsPath(), '--force' => true]
            : ['--database' => config('tenancy.tenant_connection'), '--force' => true];
    }
}
