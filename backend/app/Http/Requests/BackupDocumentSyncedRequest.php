<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BackupDocumentSyncedRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'documents' => ['required', 'integer', 'min:0'],
            'missing' => ['required', 'integer', 'min:0'],
        ];
    }
}
