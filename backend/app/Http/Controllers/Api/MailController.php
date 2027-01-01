<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\MailSetting;
use App\Models\SentMail;
use App\Models\TripOrder;
use App\Services\Mail\DocumentMail;
use App\Services\Mail\MailException;
use App\Services\Mail\MailSender;
use App\Services\Mail\TripOrderMail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Versandfenster: Vorschlag holen und senden. Belege: Administrator, Disponent, Buchhaltung; Fahrtaufträge: Administrator, Disponent. */
class MailController extends Controller
{
    public function __construct(private readonly MailSender $sender) {}

    public function document(Request $request, Document $document, DocumentMail $mail): JsonResponse
    {
        return $this->compose($request, $document, $mail);
    }

    public function sendDocument(Request $request, Document $document, DocumentMail $mail): JsonResponse
    {
        return $this->send($request, $document, $mail);
    }

    public function tripOrder(Request $request, TripOrder $tripOrder, TripOrderMail $mail): JsonResponse
    {
        return $this->compose($request, $tripOrder, $mail);
    }

    public function sendTripOrder(Request $request, TripOrder $tripOrder, TripOrderMail $mail): JsonResponse
    {
        return $this->send($request, $tripOrder, $mail);
    }

    private function compose(Request $request, Document|TripOrder $subject, DocumentMail|TripOrderMail $mail): JsonResponse
    {
        $this->assertSendable($subject, $mail);
        $last = collect(SentMail::history($subject))->firstWhere('state', SentMail::SENT);

        return response()->json($mail->compose($subject) + [
            'status' => $this->sender->status(),
            'can_setup' => $request->user()->role === Role::Admin,
            'mode' => $this->sender->mode(),
            'test_to' => $this->sender->mode() === 'test' ? config('mail.test_to') : null,
            'copy_to' => MailSetting::first()?->copy_to,
            'last' => $last,
        ]);
    }

    private function send(Request $request, Document|TripOrder $subject, DocumentMail|TripOrderMail $mail): JsonResponse
    {
        $this->assertSendable($subject, $mail);
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'to' => ['required', 'string', 'max:1000'],
            'subject' => ['required', 'string', 'max:200', 'not_regex:/[\r\n]/'],
            'body' => ['required', 'string', 'max:20000'],
            'save_address' => ['sometimes', 'boolean'],
        ], ['to.required' => 'Bitte die E-Mail-Adresse des Empfängers eintragen.', 'body.required' => 'Bitte einen Text eingeben.']);

        try {
            $mail->send($subject, $data['request_id'], $this->addresses($data['to']), trim($data['subject']), $data['body'], (bool) ($data['save_address'] ?? false));
        } catch (MailException $e) {
            // Wie bei den anderen fremden Diensten kein 5xx: Unser Server ist erreichbar
            return response()->json(['message' => $e->getMessage(), 'unclear' => $e->unclear], 424);
        } catch (RuntimeException $e) {
            // Nur die Meldungen des Belegarchivs (Datei fehlt, Prüfsumme falsch), keine Fehler der Datenbank
            if ($e::class !== RuntimeException::class) {
                throw $e;
            }
            report($e);

            return response()->json(['message' => $e->getMessage().' Es wurde nichts verschickt. Bitte die Verwaltung informieren, die Sicherung enthält die Datei.'], 424);
        }

        return response()->json(['message' => 'E-Mail verschickt.', 'mails' => SentMail::history($subject)]);
    }

    private function assertSendable(Document|TripOrder $subject, DocumentMail|TripOrderMail $mail): void
    {
        $problem = $mail->problem($subject);
        if ($problem !== null) {
            throw ValidationException::withMessages(['mail' => $problem]);
        }
    }

    /** Mehrere Adressen mit Komma oder Semikolon. @return list<string> */
    private function addresses(string $text): array
    {
        $list = collect(preg_split('/[,;\s]+/', $text))->filter()->unique(fn (string $a) => mb_strtolower($a))->values();
        foreach ($list as $address) {
            if (! filter_var($address, FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessages(['to' => "„{$address}“ ist keine gültige E-Mail-Adresse."]);
            }
        }
        if ($list->isEmpty() || $list->count() > 10) {
            throw ValidationException::withMessages(['to' => $list->isEmpty() ? 'Bitte die E-Mail-Adresse des Empfängers eintragen.' : 'Bitte höchstens 10 Empfänger eintragen.']);
        }

        return $list->all();
    }
}
