<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\BackupDocumentFileRequest;
use App\Http\Requests\BackupDocumentSyncedRequest;
use App\Http\Requests\BackupDocumentUploadRequest;
use App\Services\Backup\DocumentStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Dokumente für die Sicherung auf einen PC (nur Administratoren). Die Regeln stehen im DocumentStore. */
class BackupDocumentController extends Controller
{
    public function __construct(private DocumentStore $documents) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->documents->inventory()]);
    }

    public function show(BackupDocumentFileRequest $request): BinaryFileResponse
    {
        $path = $request->validated('path');

        return response()->download($this->documents->file($path), basename($path), [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Fehlendes Dokument vom PC zurückholen. */
    public function store(BackupDocumentUploadRequest $request): Response
    {
        $this->documents->putMissing($request->validated('path'), $request->file('file')->getRealPath());

        return response()->noContent();
    }

    /** Die Sicherung auf den PC ist vollständig. */
    public function synced(BackupDocumentSyncedRequest $request): Response
    {
        $this->documents->recordFullBackup(
            (int) $request->validated('documents'),
            (int) $request->validated('missing'),
            $request->user(),
        );

        return response()->noContent();
    }
}
