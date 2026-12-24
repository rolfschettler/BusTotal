<?php

namespace Tests\Concerns;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Für Tests, die Tabellen löschen und anlegen (DDL beendet in MySQL jede Transaktion, RefreshDatabase geht also nicht).
 * Die Tabellen werden einmal aufgebaut und vor jedem weiteren Test auf den Ausgangsinhalt gesetzt. Hat der Test davor
 * Tabellen oder Migrationen anders hinterlassen, wird neu aufgebaut.
 */
trait ResetsDatabase
{
    /** @var array<string, list<array<string, mixed>>>|null Inhalt aller Tabellen direkt nach den Migrationen */
    private static ?array $initial = null;

    protected function resetDatabase(): void
    {
        // Tests mit RefreshDatabase, die danach laufen, bauen für sich neu auf.
        RefreshDatabaseState::$migrated = false;

        $tables = array_column(Schema::getTables(DB::getDatabaseName()), 'name');
        sort($tables);
        if (self::$initial === null || $tables !== array_keys(self::$initial)
            || DB::table('migrations')->count() !== count(self::$initial['migrations'])) {
            $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
            self::$initial = [];
            $tables = array_column(Schema::getTables(DB::getDatabaseName()), 'name');
            sort($tables);
            foreach ($tables as $table) {
                self::$initial[$table] = DB::table($table)->get()->map(fn ($r) => (array) $r)->all();
            }

            return;
        }

        Schema::withoutForeignKeyConstraints(function () {
            foreach (self::$initial as $table => $rows) {
                DB::table($table)->delete();
                $rows === [] || DB::table($table)->insert($rows);
            }
        });
    }
}
