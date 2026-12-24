<?php

namespace App\Services\Backup;

use Illuminate\Support\Facades\File;

/**
 * Wartungsmodus EINER Firma, solange ihre Daten zurückgespielt oder aktualisiert werden. Alle anderen Firmen arbeiten weiter.
 *
 * Anders als `artisan down` sperrt er nur die fachliche API dieser Firma (Middleware `EnsureNoMaintenance`). Anmeldung und die Seite
 * Datensicherung bleiben für Administratoren erreichbar, damit sich ein abgebrochener Vorgang über die Oberfläche
 * beheben lässt. Gespeichert als Datei im Sicherungsordner, damit er eine Rücksicherung der Datenbank übersteht.
 */
class Maintenance
{
    public function __construct(private BackupScope $scope) {}

    private function file(): string
    {
        // Ohne Anlegen des Ordners: active() läuft bei jeder Anfrage.
        return config('backup.path').'/'.$this->scope->id().'/wartung.json';
    }

    public function on(string $reason): void
    {
        File::ensureDirectoryExists(dirname($this->file()));
        File::put($this->file(), json_encode(['reason' => $reason, 'since' => now()->toIso8601String()], JSON_UNESCAPED_UNICODE));
    }

    public function off(): void
    {
        File::delete($this->file());
    }

    public function active(): bool
    {
        return is_file($this->file());
    }

    /** @return array{reason: string, since: string}|null */
    public function state(): ?array
    {
        return $this->active() ? json_decode(File::get($this->file()), true) : null;
    }
}
