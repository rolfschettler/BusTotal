<?php

/*
| Datensicherung (docs/DATENSICHERUNG.md). Aufbau und Werte folgen dem Vorbild aus dem MSS-Projekt.
*/
return [
    // Je Firma ein Unterordner (Kennung der Firma), dazu `zentral` für die zentrale Datenbank. Nicht über das Web erreichbar.
    'path' => storage_path('app/backups'),

    // So viele Sicherungen jeder Art bleiben auf dem Server, ältere werden entfernt.
    'keep' => 7,

    // Höchstalter jeder Sicherung in Tagen (gelöschte Personendaten bleiben sonst unbegrenzt in Sicherungen).
    'max_age_days' => 90,

    // So viele Tage nach einer vollständigen Sicherung auf einen PC fordert die Startseite zur nächsten auf.
    'full_backup_days' => 7,

    // Kalendertag („heute“) für die Erinnerung; Zeitpunkte werden in UTC gespeichert.
    'timezone' => 'Europe/Berlin',

    // Laufzeit-Tabellen: werden weder gesichert noch beim Zurückspielen angefasst.
    'runtime_tables' => [
        'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens', 'personal_access_tokens',
    ],

    // Protokolle (GoBD): werden gesichert, beim Zurückspielen aber nie zurückgesetzt. Spätere Einträge bleiben erhalten.
    'log_tables' => ['audit_logs', 'superadmin_audit_logs'],
];
