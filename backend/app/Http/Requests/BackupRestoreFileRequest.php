<?php

namespace App\Http\Requests;

/** Stand vom PC wiederherstellen: Sicherungsdatei und Bestätigungswort in einer Anfrage. */
class BackupRestoreFileRequest extends BackupRestoreRequest
{
    public function rules(): array
    {
        return [...parent::rules(), ...(new BackupUploadRequest)->rules()];
    }

    public function messages(): array
    {
        return [...parent::messages(), ...(new BackupUploadRequest)->messages()];
    }
}
