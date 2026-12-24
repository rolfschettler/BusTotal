<?php

namespace App\Services\Backup;

/**
 * Unterschrift des Servers unter jeder Sicherung.
 *
 * Eine Sicherung enthält Datenbankbefehle (CREATE TABLE). Bei mehreren Firmen auf einem Server darf deshalb nie eine selbst
 * gebaute oder veränderte Datei zurückgespielt werden: Sie könnte Daten anderer Firmen lesen. Prüfsummen allein genügen
 * nicht, denn die kann jeder neu berechnen. Die Unterschrift braucht den APP_KEY, und den kennt nur der Server.
 */
class BackupSignature
{
    public function sign(array $manifest): string
    {
        return $this->compute($manifest, (string) config('app.key'));
    }

    public function valid(array $manifest): bool
    {
        $given = $manifest['signature'] ?? null;
        if (! is_string($given)) {
            return false;
        }

        // Nach einem Schlüsselwechsel gelten die Sicherungen mit dem früheren Schlüssel (APP_PREVIOUS_KEYS) weiter.
        foreach ([(string) config('app.key'), ...(array) config('app.previous_keys')] as $key) {
            if ($key !== '' && hash_equals($this->compute($manifest, $key), $given)) {
                return true;
            }
        }

        return false;
    }

    private function compute(array $manifest, string $key): string
    {
        unset($manifest['signature']);

        return hash_hmac('sha256', 'datensicherung|'.json_encode($manifest, JSON_THROW_ON_ERROR), $key);
    }
}
