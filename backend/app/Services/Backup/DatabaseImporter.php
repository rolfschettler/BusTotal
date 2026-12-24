<?php

namespace App\Services\Backup;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Gegenstück zu DatabaseExporter: löscht alle fachlichen Tabellen und baut sie aus der Sicherung neu auf.
 * Laufzeit-Tabellen (Anmeldungen, Cache, Warteschlange) bleiben unberührt.
 *
 * Führt Befehle aus der Datei aus und darf deshalb nur mit einer geprüften Sicherung aufgerufen werden (BackupSignature).
 */
class DatabaseImporter
{
    /** Grenzen von MySQL je Befehl: 65535 Platzhalter und die Paketgröße des Servers */
    private const MAX_VALUES = 60000;

    private const MAX_BYTES = 4 * 1024 * 1024;

    public function __construct(private DatabaseExporter $exporter) {}

    public function import(string $file): void
    {
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Die Datenbankdatei der Sicherung ist nicht lesbar.');
        }

        Schema::disableForeignKeyConstraints();
        try {
            foreach ($this->exporter->tables() as $table) {
                Schema::drop($table);
            }

            while (($line = fgets($handle)) !== false) {
                if (trim($line) === '') {
                    continue;
                }
                $entry = json_decode($line, true, 512, JSON_THROW_ON_ERROR);

                if ($entry['type'] === 'table') {
                    DB::unprepared($entry['create']);
                } elseif ($entry['type'] === 'rows') {
                    $this->insert($entry, strlen($line));
                }
            }
        } finally {
            fclose($handle);
            Schema::enableForeignKeyConstraints();
        }
    }

    private function insert(array $entry, int $bytes): void
    {
        $rows = array_map(fn (array $values) => array_combine($entry['columns'], $values), $entry['rows']);
        $size = max(1, min(
            intdiv(self::MAX_VALUES, count($entry['columns'])),
            (int) floor(count($rows) * self::MAX_BYTES / $bytes),
        ));
        foreach (array_chunk($rows, $size) as $part) {
            DB::table($entry['table'])->insert($part);
        }
    }
}
