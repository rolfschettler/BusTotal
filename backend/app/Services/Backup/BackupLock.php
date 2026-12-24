<?php

namespace App\Services\Backup;

use App\Exceptions\ConflictException;
use Closure;

/**
 * Je Firma läuft immer nur ein Eingriff: sichern, zurückspielen oder aktualisieren. Sonst könnte die nächtliche Sicherung einen
 * halb zurückgespielten Stand mitnehmen. Verschachtelte Aufrufe (Sicherheitskopie beim Zurückspielen) sind erlaubt.
 * Bricht PHP ab, gibt das Betriebssystem die Sperre von selbst frei.
 */
class BackupLock
{
    /** @var array<string, true> */
    private static array $held = [];

    public function __construct(private BackupScope $scope) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $action
     * @return T
     */
    public function run(Closure $action): mixed
    {
        $file = $this->scope->directory().'/.sperre';
        if (isset(self::$held[$file])) {
            return $action();
        }

        $handle = fopen($file, 'c');
        if ($handle === false || ! flock($handle, LOCK_EX | LOCK_NB)) {
            throw new ConflictException('Gerade läuft schon eine Sicherung oder ein Wiederherstellen. Bitte in einigen Minuten noch einmal versuchen.');
        }

        self::$held[$file] = true;
        try {
            return $action();
        } finally {
            unset(self::$held[$file]);
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
