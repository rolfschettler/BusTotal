<?php

namespace App\Services\Backup;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Das Änderungsprotokoll wird nie zurückgesetzt (GoBD: Einträge werden weder geändert noch gelöscht).
 *
 * Vor dem Zurückspielen legt `setAside()` die Protokolltabellen unter anderem Namen beiseite, danach ergänzt `putBack()` alle
 * Einträge, die der gesicherte Stand noch nicht kannte. Bricht das Zurückspielen ab, bleibt die beiseitegelegte Tabelle liegen
 * und wird beim nächsten Mal eingearbeitet.
 */
class LogKeeper
{
    public const SUFFIX = '_behalten';

    public function setAside(): void
    {
        foreach (config('backup.log_tables') as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            if (Schema::hasTable($table.self::SUFFIX)) {
                // Rest eines abgebrochenen Versuchs: Dort steht das vollständige Protokoll, hier nur, was seitdem dazukam.
                $this->merge($table, $table.self::SUFFIX);
            } else {
                Schema::rename($table, $table.self::SUFFIX);
            }
        }
    }

    public function putBack(): void
    {
        foreach (config('backup.log_tables') as $table) {
            if (! Schema::hasTable($table.self::SUFFIX)) {
                continue;
            }
            if (Schema::hasTable($table)) {
                $this->merge($table.self::SUFFIX, $table);
                Schema::drop($table.self::SUFFIX);
            } else {
                Schema::rename($table.self::SUFFIX, $table);
            }
        }
    }

    /** Einträge aus $from, die in $to fehlen, mit ihrer Nummer übernehmen. Ist die Nummer dort anders vergeben, bekommt der Eintrag eine neue. */
    private function merge(string $from, string $to): void
    {
        $columns = array_values(array_intersect(Schema::getColumnListing($to), Schema::getColumnListing($from)));
        $list = fn (array $names, string $prefix = '') => implode(', ', array_map(fn (string $c) => $prefix.'`'.$c.'`', $names));
        $withoutId = array_values(array_diff($columns, ['id']));
        $last = (int) DB::table($to)->max('id');

        DB::insert("INSERT INTO `{$to}` ({$list($columns)}) SELECT {$list($columns, 'f.')} FROM `{$from}` f
            WHERE NOT EXISTS (SELECT 1 FROM `{$to}` t WHERE t.id = f.id) ORDER BY f.id");
        DB::insert("INSERT INTO `{$to}` ({$list($withoutId)}) SELECT {$list($withoutId, 'f.')} FROM `{$from}` f
            JOIN `{$to}` t ON t.id = f.id
            WHERE f.id <= ? AND NOT (t.event <=> f.event AND t.created_at <=> f.created_at) ORDER BY f.id", [$last]);
    }
}
