<?php

namespace App\Services\Backup;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Programmstand. Das Deploy-Skript schreibt `build-info.json` (Version, Git-Stand, Zeitpunkt) in den Backend-Ordner.
 *
 * Version „60.11“: Das Programm braucht den Datenbankstand 60 (Zahl der Firmen-Migrationen) und hat seit der letzten neuen
 * Migration 11 Commits. Beide Zahlen steigen nur, solange Migrationen nie gelöscht oder zusammengelegt werden.
 */
class SystemInfo
{
    /** @return array{commit: ?string, deployed_at: ?string, label: string} */
    public static function build(): array
    {
        $data = self::info();
        $commit = $data['commit'] ?? null;
        $release = isset($data['release']) ? "Version {$data['release']}, " : '';

        return [
            'commit' => $commit,
            'deployed_at' => $data['deployed_at'] ?? null,
            'label' => $commit ? "{$release}Stand {$commit}" : 'Entwicklung (nicht deployt)',
        ];
    }

    public static function version(): string
    {
        return self::build()['commit'] ?? 'entwicklung';
    }

    public static function isDeployed(): bool
    {
        return isset(self::info()['commit']);
    }

    /** Version des Programms; in der Entwicklung aus Git gerechnet, mit derselben Formel wie in deploy/deploy.ps1 */
    public static function release(): ?string
    {
        if (self::isDeployed()) {
            return self::info()['release'] ?? null;
        }
        $git = fn (array $args) => trim(Process::path(base_path('..'))->run(['git', ...$args])->output());
        $last = $git(['log', '-1', '--diff-filter=A', '--format=%H', '--', ':(glob)backend/database/migrations/*.php']);
        $changes = $last === '' ? '' : $git(['rev-list', '--count', "{$last}..HEAD"]);

        return $changes === '' ? null : count(File::glob(database_path('migrations/*.php'))).".{$changes}";
    }

    /** @return array{commit?: string, release?: string, deployed_at?: string, version?: string} */
    private static function info(): array
    {
        $file = base_path('build-info.json');

        return File::exists($file) ? (json_decode(File::get($file), true) ?: []) : [];
    }
}
