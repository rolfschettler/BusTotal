<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\BackupRestoreFileRequest;
use App\Http\Requests\BackupRestoreRequest;
use App\Http\Requests\BackupUploadRequest;
use App\Services\Backup\BackupService;
use App\Services\Backup\DocumentNumbers;
use App\Services\Backup\RestoreService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Datensicherung (nur Administratoren). Die Regeln stehen in BackupService und RestoreService. */
class BackupController extends Controller
{
    public function __construct(private BackupService $backups) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->backups->list()]);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json($this->backups->create('manuell', $request->user()), 201);
    }

    public function upload(BackupUploadRequest $request): JsonResponse
    {
        return response()->json($this->backups->storeUpload($request->file('file'), $request->user()), 201);
    }

    public function download(Request $request, string $name): BinaryFileResponse
    {
        $path = $this->backups->path($name);
        $this->backups->recordDownload($name, $request->user());

        return response()->download($path, $name, ['Content-Type' => 'application/zip', 'Cache-Control' => 'private, no-store']);
    }

    /** Welche festgeschriebenen Belege fehlen, wenn ein Stand von diesem Zeitpunkt wiederhergestellt wird? */
    public function lostDocuments(Request $request, DocumentNumbers $numbers): JsonResponse
    {
        $since = $request->validate(['since' => ['required', 'date']])['since'];

        return response()->json(['data' => array_map(
            fn (array $d) => ['number' => $d['number'], 'label' => $d['label'], 'finalized_at' => $d['finalized_at']],
            $numbers->finalizedSince(Carbon::parse($since)),
        )]);
    }

    /** Wiederherstellen aus einer Sicherung auf dem Server. */
    public function restore(BackupRestoreRequest $request, RestoreService $restore, string $name): JsonResponse
    {
        return $this->loggedOut($restore->restore($name, $request->user()));
    }

    /** Wiederherstellen eines Stands vom PC. Die hochgeladene Datei bleibt nicht auf dem Server: Sie liegt ja auf dem PC. */
    public function restoreFile(BackupRestoreFileRequest $request, RestoreService $restore): JsonResponse
    {
        $name = $this->backups->storeUpload($request->file('file'), $request->user())['name'];
        try {
            return $this->loggedOut($restore->restore($name, $request->user()));
        } finally {
            File::delete($this->backups->directory().'/'.$name);
        }
    }

    /** Danach gelten die Benutzer der Sicherung: Alle Anmeldungen sind beendet, auch die eigene (RestoreService). */
    private function loggedOut(array $result): JsonResponse
    {
        return response()->json([...$result, 'logged_out' => true]);
    }
}
