<?php

namespace App\Services\Backup;

use Illuminate\Support\Facades\File;

/**
 * Programmstand. Das Deploy-Skript schreibt `build-info.json` (Git-Stand, Zeitpunkt) in den Backend-Ordner.
 * Lokal gibt es die Datei nicht, dann gilt „Entwicklung“.
 */
class SystemInfo
{
    /** @return array{commit: ?string, deployed_at: ?string, label: string} */
    public static function build(): array
    {
        $file = base_path('build-info.json');
        $data = File::exists($file) ? (json_decode(File::get($file), true) ?: []) : [];
        $commit = $data['commit'] ?? null;

        return [
            'commit' => $commit,
            'deployed_at' => $data['deployed_at'] ?? null,
            'label' => $commit ? "Stand {$commit}" : 'Entwicklung (nicht deployt)',
        ];
    }

    public static function version(): string
    {
        return self::build()['commit'] ?? 'entwicklung';
    }
}
