<?php

namespace App\Services\Backup;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/** Welche Migrationen kennt das Programm, welche sind in der Datenbank ausgeführt? */
class MigrationState
{
    public function __construct(private BackupScope $scope) {}

    /** @return list<string> Namen aller Migrationen im Programm, sortiert */
    public function known(): array
    {
        return collect(File::glob(base_path($this->scope->migrationsPath()).'/*.php'))
            ->map(fn (string $f) => pathinfo($f, PATHINFO_FILENAME))
            ->sort()->values()->all();
    }

    /** @return list<string> */
    public function ran(): array
    {
        if (! Schema::hasTable('migrations')) {
            return [];
        }

        return DB::table('migrations')->orderBy('migration')->pluck('migration')->all();
    }

    /** Tag der neuesten ausgeführten Migration (JJJJ-MM-TT), steht vorn in ihrem Namen */
    public function date(): ?string
    {
        $ran = $this->ran();

        return preg_match('/^(20\d\d)_(\d\d)_(\d\d)_/', (string) end($ran), $m) ? "$m[1]-$m[2]-$m[3]" : null;
    }

    /** @return list<string> */
    public function pending(): array
    {
        return array_values(array_diff($this->known(), $this->ran()));
    }

    /**
     * Migrationen einer Sicherung, die das Programm nicht kennt. Nicht leer heißt: Die Sicherung ist neuer als das Programm.
     *
     * @param  list<string>  $migrations
     * @return list<string>
     */
    public function unknown(array $migrations): array
    {
        return array_values(array_diff($migrations, $this->known()));
    }
}
