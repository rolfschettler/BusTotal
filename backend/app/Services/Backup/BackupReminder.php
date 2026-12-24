<?php

namespace App\Services\Backup;

use Carbon\CarbonImmutable;

/**
 * Aufforderung auf der Startseite, die Daten auf einen PC zu sichern (nur Administratoren).
 *
 * Der Termin wird aus der letzten vollständigen Sicherung berechnet und nicht in der Datenbank gespeichert: Dort stünde er
 * nach einer Rücksicherung auf altem Stand. Erledigen lässt er sich deshalb nur durch eine Sicherung.
 */
class BackupReminder
{
    public function __construct(private BackupJournal $journal) {}

    /** @return array{due: bool, due_on: string, last_full_backup_at: ?string} */
    public function state(): array
    {
        $zone = config('backup.timezone');
        $today = CarbonImmutable::now($zone)->toDateString();
        $last = $this->journal->get('last_full_backup_at');
        $dueOn = $last
            ? CarbonImmutable::parse($last)->setTimezone($zone)->addDays((int) config('backup.full_backup_days'))->toDateString()
            : $today;

        return ['due' => $dueOn <= $today, 'due_on' => $dueOn, 'last_full_backup_at' => $last];
    }
}
