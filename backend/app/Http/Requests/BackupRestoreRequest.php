<?php

namespace App\Http\Requests;

use App\Services\Backup\RestoreService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BackupRestoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'confirm' => ['required', 'string', Rule::in([RestoreService::CONFIRM_WORD])],
        ];
    }

    public function messages(): array
    {
        return [
            'confirm.required' => 'Zur Bestätigung '.RestoreService::CONFIRM_WORD.' eintippen.',
            'confirm.in' => 'Zur Bestätigung genau '.RestoreService::CONFIRM_WORD.' eintippen.',
        ];
    }
}
