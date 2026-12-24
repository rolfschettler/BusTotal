<?php

namespace App\Services\Backup;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Schreibt alle fachlichen Tabellen (Aufbau und Inhalt) in eine JSON-Lines-Datei, eine Angabe je Zeile:
 *
 *   {"type":"table","table":"customers","create":"CREATE TABLE …"}
 *   {"type":"rows","table":"customers","columns":["id",…],"rows":[[…],…]}
 *
 * Läuft in Blöcken, braucht also auch bei großen Tabellen wenig Speicher. Laufzeit-Tabellen (Anmeldungen, Cache, Warteschlange)
 * werden ausgelassen. Der Tabellenaufbau kommt aus SHOW CREATE TABLE (MySQL).
 */
class DatabaseExporter
{
    private const CHUNK = 500;

    /**
     * @return array<string, int> Anzahl Datensätze je Tabelle
     */
    public function export(string $file): array
    {
        $handle = fopen($file, 'wb');

        try {
            // Eine Transaktion: Alle Tabellen stammen aus demselben Augenblick, auch wenn währenddessen jemand speichert.
            // Sonst könnte ein Beleg ohne seine Positionen in der Sicherung landen.
            return DB::transaction(function () use ($handle) {
                $counts = [];
                foreach ($this->tables() as $table) {
                    $counts[$table] = $this->table($handle, $table);
                }

                return $counts;
            });
        } finally {
            fclose($handle);
        }
    }

    /** Fachliche Tabellen der aktuellen Datenbank (ohne Laufzeit-Tabellen und beiseitegelegte Protokolle). */
    public function tables(): array
    {
        $skip = [
            ...config('backup.runtime_tables'),
            ...array_map(fn (string $t) => $t.LogKeeper::SUFFIX, config('backup.log_tables')),
        ];
        $database = DB::connection()->getDatabaseName();

        return collect(Schema::getTables())
            ->filter(fn (array $t) => ($t['schema'] ?? $database) === $database)
            ->pluck('name')
            ->reject(fn (string $name) => in_array($name, $skip, true))
            ->sort()
            ->values()
            ->all();
    }

    /** @param  resource  $handle */
    private function table($handle, string $table): int
    {
        $create = (array) DB::selectOne('SHOW CREATE TABLE `'.$table.'`');
        $this->write($handle, ['type' => 'table', 'table' => $table, 'create' => $create['Create Table']]);

        $columns = Schema::getColumnListing($table);
        $count = 0;
        $block = function ($rows) use ($handle, $table, $columns, &$count) {
            $values = $rows->map(fn ($row) => array_map(fn ($c) => $row->{$c}, $columns))->all();
            $this->write($handle, ['type' => 'rows', 'table' => $table, 'columns' => $columns, 'rows' => $values]);
            $count += count($values);
        };

        $key = collect(Schema::getIndexes($table))->firstWhere('primary', true)['columns'] ?? $columns;
        if (count($key) === 1) {
            // Blättern über den Schlüssel: bleibt auch bei Millionen Adressen schnell.
            DB::table($table)->chunkById(self::CHUNK, $block, $key[0]);
        } else {
            $query = DB::table($table);
            foreach ($key as $column) {
                $query->orderBy($column);
            }
            $query->chunk(self::CHUNK, $block);
        }

        return $count;
    }

    /** @param  resource  $handle */
    private function write($handle, array $line): void
    {
        $json = json_encode($line, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
        if (fwrite($handle, $json) !== strlen($json)) {
            throw new \RuntimeException('Die Sicherung konnte nicht geschrieben werden. Ist auf dem Server genug Platz?');
        }
    }
}
