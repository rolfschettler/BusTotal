<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BackupDocumentUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'path' => ['required', 'string', 'max:255'],
            'file' => ['required', 'file'],
        ];
    }
}
