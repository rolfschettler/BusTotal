<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BackupDocumentFileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'path' => ['required', 'string', 'max:255'],
        ];
    }
}
