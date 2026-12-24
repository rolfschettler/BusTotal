<?php

namespace Tests\Concerns;

use App\Enums\Role;
use App\Models\User;
use App\Services\Backup\BackupScope;
use App\Services\Backup\BackupService;
use App\Services\Backup\BackupSignature;
use App\Services\Backup\RestoreService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use ZipArchive;

/** Hilfen für die Tests der Datensicherung. */
trait MakesBackups
{
    private const JSON = ['Accept' => 'application/json'];

    protected function backups(): BackupService
    {
        return app(BackupService::class);
    }

    protected function restores(): RestoreService
    {
        return app(RestoreService::class);
    }

    protected function backupFile(string $name): string
    {
        return app(BackupScope::class)->directory().'/'.$name;
    }

    protected function signIn(Role $role = Role::Admin): User
    {
        $user = User::factory()->create(['role' => $role]);
        $this->actingAs($user, 'sanctum');

        return $user;
    }

    /** Als hochgeladene Datei; das Original bleibt liegen. */
    protected function asUpload(string $file, string $name = 'stand.zip'): UploadedFile
    {
        $copy = $file.'.'.uniqid().'.kopie';
        File::copy($file, $copy);

        return new UploadedFile($copy, $name, null, null, true);
    }

    /** @param  bool  $sign  wie der Server neu unterschreiben (sonst: von fremder Hand verändert) */
    protected function rewriteManifest(string $file, callable $change, bool $sign = true): void
    {
        $zip = new ZipArchive;
        $zip->open($file);
        $manifest = $change(json_decode($zip->getFromName('manifest.json'), true));
        if ($sign) {
            unset($manifest['signature']);
            $manifest['signature'] = app(BackupSignature::class)->sign($manifest);
        }
        $zip->addFromString('manifest.json', json_encode($manifest));
        $zip->close();
    }
}
