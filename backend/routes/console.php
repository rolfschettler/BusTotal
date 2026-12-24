<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Tägliche Sicherung aller Datenbanken (docs/DATENSICHERUNG.md, Abschnitt 7). Läuft über den Cronjob
// `php artisan schedule:run` (docs/DEPLOY.md).
Schedule::command('backup:create --type=automatisch')->dailyAt('02:30')->timezone(config('backup.timezone'))->withoutOverlapping();
Schedule::command('backup:prune')->dailyAt('03:00')->timezone(config('backup.timezone'))->withoutOverlapping();
