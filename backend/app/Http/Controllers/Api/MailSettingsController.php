<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\CompanySetting;
use App\Models\MailSetting;
use App\Services\Mail\MailException;
use App\Services\Mail\MailSender;
use App\Services\Mail\MailTexts;
use App\Services\Mail\MailTransport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Einstellungen › E-Mail (nur Administratoren): Postfach, Archivpostfach und Texte. Das Passwort wird nie zurückgegeben und nie protokolliert. */
class MailSettingsController extends Controller
{
    private const BOX = ['from_address', 'from_name', 'host', 'port', 'username', 'copy_to'];

    public function __construct(private readonly MailTexts $texts, private readonly MailSender $sender) {}

    public function show(): JsonResponse
    {
        return response()->json($this->state());
    }

    public function update(Request $request): JsonResponse
    {
        $rules = [
            'from_address' => ['required', 'email', 'max:255'],
            'from_name' => ['required', 'string', 'max:255', 'not_regex:/[\r\n]/'],
            'host' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$/'],
            'port' => ['required', Rule::in(MailTransport::PORTS)],
            'username' => ['required', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:500'],
            'copy_to' => ['nullable', 'email', 'max:255'],
            'signature' => ['nullable', 'string', 'max:2000'],
            'templates' => ['required', 'array:'.implode(',', array_keys(MailTexts::KINDS))],
            'templates.*.subject' => ['required', 'string', 'max:200', 'not_regex:/[\r\n]/'],
            'templates.*.body' => ['required', 'string', 'max:5000'],
        ];
        $data = $request->validate($rules, [
            'from_address.required' => 'Bitte die Adresse eintragen, von der die Mails kommen sollen.',
            'host.required' => 'Bitte den Server eintragen, zum Beispiel smtp.ihr-anbieter.de.',
            'host.regex' => 'Bitte nur den Namen des Servers eintragen, zum Beispiel smtp.ihr-anbieter.de.',
            'templates.*.subject.required' => 'Bitte einen Betreff eingeben.',
            'templates.*.body.required' => 'Bitte einen Text eingeben.',
        ]);

        $box = MailSetting::first() ?? new MailSetting;
        $errors = [];
        if (blank($data['password'] ?? null)) {
            if (! $box->isComplete()) {
                $errors['password'] = 'Bitte das Passwort des Postfachs eintragen.';
            } elseif ($box->host !== $data['host'] || $box->username !== $data['username']) {
                // Das gespeicherte Passwort geht nie an einen anderen Server
                $errors['password'] = 'Server oder Benutzername sind neu. Bitte tragen Sie das Passwort noch einmal ein.';
            }
        }
        foreach ($data['templates'] as $kind => $text) {
            foreach (['subject', 'body'] as $field) {
                if ($unknown = MailTexts::unknown($kind, $text[$field])) {
                    $errors["templates.$kind.$field"] = 'Diesen Platzhalter gibt es hier nicht: {'.implode('}, {', $unknown).'}. Bitte nehmen Sie die Tasten darunter.';
                }
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        DB::transaction(function () use ($box, $data) {
            $old = $box->exists ? $box->only(self::BOX) : null;
            $newPassword = filled($data['password'] ?? null);
            $signature = trim(str_replace("\r\n", "\n", (string) ($data['signature'] ?? '')));
            $box->fill(array_intersect_key($data, array_flip(self::BOX)) + ['copy_to' => null]
                + ['signature' => $signature === '' || $signature === MailTexts::defaultSignature() ? null : $signature]
                + ($newPassword ? ['password' => $data['password']] : []))->save();
            foreach ($data['templates'] as $kind => $text) {
                $this->texts->save($kind, $text['subject'], $text['body']);
            }
            if ($old !== $box->only(self::BOX) || $newPassword) {
                AuditLog::record('mail_settings_changed', null, $old, $box->only(self::BOX) + ['password_changed' => $newPassword]);
            }
        });

        return response()->json($this->state());
    }

    /** Immer Status 200, damit die Oberfläche Erfolg und Ursache gleich behandelt (wie „Verbindung prüfen“ bei den Diensten). */
    public function test(Request $request): JsonResponse
    {
        $to = $request->validate(['to' => ['required', 'email', 'max:255']], ['to.required' => 'Bitte die E-Mail-Adresse eintragen.', 'to.email' => 'Bitte eine gültige E-Mail-Adresse angeben.'])['to'];
        try {
            return response()->json(['ok' => true, 'message' => $this->sender->test($to)]);
        } catch (MailException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()]);
        }
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        $box = MailSetting::first();
        $company = CompanySetting::current();

        return ($box ? $box->only(self::BOX) : [
            // Vorschlag vor dem ersten Speichern: die Firmenadresse, auch für die Kopie
            'from_address' => $company->email, 'from_name' => $company->name, 'host' => '', 'port' => 465, 'username' => $company->email, 'copy_to' => $company->email,
        ]) + [
            'configured' => (bool) $box?->isComplete(),
            'mode' => $this->sender->mode(),
            'test_to' => config('mail.test_to') ?: null,
            'signature' => $this->texts->signature(),
            'templates' => $this->texts->all(),
            'kinds' => collect(MailTexts::KINDS)->map(fn ($label, $kind) => [
                'value' => $kind, 'label' => $label, 'default' => MailTexts::default($kind),
                'placeholders' => collect(MailTexts::placeholders($kind))->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            ])->values(),
        ];
    }
}
