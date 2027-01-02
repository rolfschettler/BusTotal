<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\Backup\BackupJournal;
use App\Services\Backup\BackupReminder;
use App\Services\Backup\BackupScope;
use App\Services\Backup\BackupService;
use App\Services\Backup\DatabaseUpdater;
use App\Services\Backup\DocumentStore;
use App\Services\Backup\Maintenance;
use App\Services\Backup\MigrationState;
use App\Services\Backup\SystemInfo;
use App\Support\UploadLimit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Zustand von Datensicherung, Programm und Datenbank der Firma (nur Administratoren, außer version). */
class SystemController extends Controller
{
    public function status(
        BackupScope $scope,
        BackupService $backups,
        MigrationState $migrations,
        Maintenance $maintenance,
        BackupJournal $journal,
        DocumentStore $documents,
    ): JsonResponse {
        return response()->json([
            // Kennung der Firma: Der Ordner auf dem PC merkt sich, zu welcher Firma er gehört.
            'company' => $scope->id(),
            'build' => SystemInfo::build(),
            'environment' => app()->environment(),
            'migrations' => [
                'ran' => count($migrations->ran()),
                'pending' => $migrations->pending(),
            ],
            'maintenance' => $maintenance->state(),
            'upload_limit' => UploadLimit::php(),
            // Letzte vollständige Sicherung auf einen PC (Datenbank und Dokumente)
            'last_full_backup_at' => $journal->get('last_full_backup_at'),
            // Zuletzt wiederhergestellt: wann (at) und welcher Stand (state)
            'last_restored' => $journal->get('last_restored'),
            'documents' => $documents->summary(),
            'last_automatic_at' => $backups->latest('automatisch')['created_at'] ?? null,
        ]);
    }

    /** Für die Hilfeseite, jeder angemeldete Benutzer: Version des Programms, Stand der Datenbank und ob beide zusammenpassen. */
    public function version(MigrationState $migrations): JsonResponse
    {
        $missing = count($migrations->pending());

        return response()->json([
            'program' => SystemInfo::release(),
            'development' => ! SystemInfo::isDeployed(),
            'database' => count($migrations->known()) - $missing,
            'missing' => $missing,
            'unknown' => count($migrations->unknown($migrations->ran())),
        ]);
    }

    /** Nur die Datenbank der eigenen Firma; vorher wird sie gesichert. */
    public function updateDatabase(Request $request, DatabaseUpdater $updater, Maintenance $maintenance): JsonResponse
    {
        try {
            return response()->json(['migrations_run' => $updater->update($request->user())]);
        } catch (\RuntimeException $e) {
            // Ohne Sperre ist an der Datenbank nichts passiert (z. B. „Es läuft schon ein Vorgang“): übliche Fehlerantwort.
            if ($e instanceof HttpExceptionInterface || ! $maintenance->active()) {
                throw $e;
            }
            report($e);

            return response()->json(['message' => 'Die Datenbank konnte nicht aktualisiert werden. Das Programm bleibt gesperrt. Bitte den Betreiber informieren. Ihre Daten sind vorher gesichert worden.'], 500);
        }
    }

    public function maintenanceOff(Request $request, Maintenance $maintenance, BackupJournal $journal): JsonResponse
    {
        $maintenance->off();
        $journal->write('wartung-aus', 'über die Oberfläche', $request->user());
        Schema::hasTable('audit_logs') && AuditLog::record('maintenance_ended');

        return response()->json(['maintenance' => null]);
    }

    /** Kachel der Startseite: Ist die Sicherung auf den PC fällig? */
    public function reminder(BackupReminder $reminder): JsonResponse
    {
        return response()->json($reminder->state());
    }
}
