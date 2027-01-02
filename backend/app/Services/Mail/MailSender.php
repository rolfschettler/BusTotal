<?php

namespace App\Services\Mail;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\MailSetting;
use App\Models\SentMail;
use App\Models\TripOrder;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Die EINE Stelle, an der eine Mail das Programm verlässt (docs/PLAN-EMAIL.md). Gesendet wird sofort, über das Postfach der Firma.
 *
 * Schutz vor versehentlichem Versand: Echt verschickt wird nur mit MAIL_LIVE=true. Sonst geht alles an MAIL_TEST_TO, und ohne diese
 * Adresse wird der Versand nur vorgetäuscht. Auf einem Produktivserver ist Vortäuschen gesperrt: Eine Rechnung gälte sonst als
 * verschickt, ohne dass der Kunde sie hat.
 */
class MailSender
{
    public function __construct(private readonly MailTransport $transport) {}

    /** live: an den Empfänger; test: an die Testadresse; log: nur vorgetäuscht; off: gesperrt */
    public function mode(): string
    {
        return match (true) {
            (bool) config('mail.live') => 'live',
            filled(config('mail.test_to')) => 'test',
            app()->environment('production') => 'off',
            default => 'log',
        };
    }

    /** Kann jetzt gesendet werden? ready, setup (Postfach fehlt) oder off */
    public function status(): string
    {
        return $this->mode() === 'off' ? 'off' : (MailSetting::first()?->isComplete() ? 'ready' : 'setup');
    }

    /**
     * Sendet und hält das Ergebnis fest. `$done` trägt die Folgen ein und läuft nur, wenn der Mailserver die Mail angenommen hat.
     *
     * @param  list<string>  $to
     * @param  list<array{name: string, mime: string, content: string}>  $attachments
     *
     * @throws MailException
     */
    public function send(Document|TripOrder $subject, string $requestId, array $to, string $title, string $body, array $attachments, Closure $done): SentMail
    {
        $mode = $this->mode();
        if ($mode === 'off') {
            throw new MailException('Der E-Mail-Versand ist auf diesem Server noch nicht eingeschaltet. Bitte wenden Sie sich an den Betreiber.');
        }
        $box = $this->box();
        $copy = in_array(mb_strtolower((string) $box->copy_to), array_map('mb_strtolower', $to), true) ? null : $box->copy_to;

        try {
            $row = SentMail::create([
                'request_id' => $requestId,
                $subject instanceof Document ? 'document_id' : 'trip_order_id' => $subject->id,
                'recipients' => $to, 'copy_to' => $mode === 'live' ? $copy : null, 'subject' => $title, 'body' => $body,
                'attachments' => array_map(fn (array $a) => ['name' => $a['name'], 'sha256' => hash('sha256', $a['content'])], $attachments),
                'status' => SentMail::SENDING, 'mode' => $mode, 'created_by' => auth()->id(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return $this->repeated(SentMail::where('request_id', $requestId)->firstOrFail());
        }

        try {
            $this->deliver($box, $mode, $to, $copy, $title, $body, $attachments);
        } catch (Throwable $e) {
            $known = $e instanceof MailException;
            $known || Log::error('E-Mail-Versand: '.$e::class.' '.mb_substr($e->getMessage(), 0, 300));
            $text = $known ? $e->getMessage() : 'Die Mail konnte nicht erstellt werden. Bitte prüfen Sie Empfänger und Betreff.';
            $row->update(['status' => $known && $e->unclear ? SentMail::UNKNOWN : SentMail::FAILED, 'error' => $text]);
            throw $known ? $e : new MailException($text);
        }

        // Ab hier ist die Mail draußen. Was auch passiert: Sie gilt als gesendet, sonst schickt sie jemand doppelt.
        $row->update(['status' => SentMail::SENT]);
        try {
            DB::transaction(function () use ($done, $subject, $mode) {
                $done();
                AuditLog::record('mail_sent', $subject, null, ['number' => $subject->number, 'mode' => $mode]);
            });
        } catch (Throwable $e) {
            report($e);
        }

        return $row;
    }

    /** Testmail an `$to`, sonst an die eigene Absenderadresse. Ohne echten Versand nur die Anmeldung am Mailserver. @throws MailException */
    public function test(?string $to = null): string
    {
        $box = $this->box();
        $mode = $this->mode();
        if ($mode === 'log' || $mode === 'off') {
            $this->transport->check($box);

            return 'Die Anmeldung am Mailserver klappt. Eine Testmail ging nicht hinaus, weil der Versand auf diesem Server noch ausgeschaltet ist.';
        }
        $to ??= $box->from_address;
        $copy = filled($box->copy_to) && mb_strtolower($box->copy_to) !== mb_strtolower($to) ? $box->copy_to : null;
        $this->deliver($box, $mode, [$to], $copy, 'Testmail von '.config('app.name'),
            "Diese Testmail bestätigt: Der Versand über Ihr Postfach funktioniert.".($box->copy_to ? "\n\nDie Kopie jeder Mail geht an $box->copy_to." : ''), []);

        return $mode === 'test'
            ? 'Testmail verschickt an die Testadresse '.config('mail.test_to').'. Alle Mails gehen zurzeit dorthin.'
            : 'Testmail verschickt an '.$to.($copy ? ' und als Kopie an '.$copy : '').'. Bitte sehen Sie dort nach, auch im Spam-Ordner.';
    }

    private function box(): MailSetting
    {
        $box = MailSetting::first();
        if (! $box?->isComplete()) {
            throw new MailException('Das Postfach ist noch nicht eingerichtet. Das macht der Administrator unter Einstellungen, Reiter „E-Mail“.');
        }

        return $box;
    }

    /** Derselbe Klick noch einmal: nichts senden, nur das Ergebnis nennen */
    private function repeated(SentMail $row): SentMail
    {
        return match ($row->state()) {
            SentMail::SENT => $row,
            SentMail::SENDING => throw new MailException('Diese Mail wird gerade gesendet. Bitte kurz warten.'),
            default => throw new MailException((string) ($row->error ?? 'Es ist unklar, ob diese Mail hinausging. Bitte sehen Sie im Postfach nach.'), $row->state() === SentMail::UNKNOWN),
        };
    }

    /** @param  list<string>  $to */
    private function deliver(MailSetting $box, string $mode, array $to, ?string $copy, string $subject, string $body, array $attachments): void
    {
        if ($mode === 'log') {
            Log::info('E-Mail nur vorgetäuscht (MAIL_LIVE ist aus)', ['subject' => $subject, 'attachments' => array_column($attachments, 'name')]);

            return;
        }

        $mail = (new Email)->from(new Address($box->from_address, $box->from_name))->subject($subject)->text($body);
        if ($mode === 'test') {
            $mail->to((string) config('mail.test_to'))->subject('[Test für '.implode(', ', $to).'] '.$subject);
        } else {
            foreach ($to as $address) {
                if (preg_match('/[@.](example|test|invalid|localhost)$/i', $address)) {
                    throw new MailException("„{$address}“ ist eine Demo-Adresse, dorthin wird nichts verschickt.");
                }
            }
            $mail->to(...$to);
            $copy && $mail->bcc($copy);
        }
        foreach ($attachments as $a) {
            $mail->attach($a['content'], $a['name'], $a['mime']);
        }
        $this->transport->send($box, $mail);
    }
}
