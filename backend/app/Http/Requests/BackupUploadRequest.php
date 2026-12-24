<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BackupUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'extensions:zip'],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required' => 'Bitte eine Sicherungsdatei auswählen.',
            'file.uploaded' => 'Die Datei ist zu groß für das Hochladen. Bitte an den Betreiber wenden, er kann sie direkt auf dem Server ablegen.',
            'file.extensions' => 'Eine Sicherung ist eine ZIP-Datei.',
        ];
    }
}
