<?php

namespace App\Services\Mail;

use App\Models\MailSetting;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Email;

/**
 * Die Verbindung zum Mailserver der Firma: immer verschlüsselt, nur Port 465 und 587. Übersetzt die Antworten des Servers in Sätze, die
 * sagen, was zu tun ist. Der Wortlaut des Servers steht im Protokoll des Programms, nie mit Passwort.
 */
class MailTransport
{
    public const PORTS = [465, 587];

    private const TIMEOUT = 20;

    /** Anmelden, ohne etwas zu verschicken. @throws MailException */
    public function check(MailSetting $box): void
    {
        $transport = $this->connect($box);
        $transport->stop();
    }

    /** @throws MailException */
    public function send(MailSetting $box, Email $mail): void
    {
        $transport = $this->connect($box);
        try {
            $transport->send($mail);
        } catch (UnexpectedResponseException $e) {
            throw $this->refused($e);
        } catch (TransportExceptionInterface $e) {
            // Mitten im Senden abgebrochen: Vielleicht hat der Server die Mail schon
            $this->log($e);
            throw new MailException('Die Verbindung zum Mailserver brach beim Senden ab. Es ist unklar, ob die Mail hinausging. Bitte sehen Sie im Postfach nach, bevor Sie sie noch einmal senden.', unclear: true);
        } finally {
            rescue(fn () => $transport->stop(), report: false);
        }
    }

    private function connect(MailSetting $box): EsmtpTransport
    {
        $this->assertPublicHost($box->host);
        @set_time_limit(150);

        $transport = new EsmtpTransport($box->host, $box->port, $box->port === 465);
        $transport->setRequireTls(true);
        $transport->setUsername($box->username);
        $transport->setPassword((string) $box->password);
        $stream = $transport->getStream();
        if ($stream instanceof SocketStream) {
            $stream->setTimeout(self::TIMEOUT);
        }

        try {
            $transport->start();
        } catch (TransportExceptionInterface $e) {
            $this->log($e);
            $auth = in_array($e->getCode(), [454, 530, 534, 535], true) || str_contains($e->getMessage(), 'authenticate');
            throw new MailException(match (true) {
                $auth => 'Das Postfach lehnt die Anmeldung ab. Bitte Benutzername und Passwort prüfen (Einstellungen, Reiter „E-Mail“). Bei Microsoft 365 und Google genügt das normale Passwort oft nicht.',
                str_contains($e->getMessage(), 'authenticator') => 'Der Mailserver bietet keine Anmeldung mit Benutzername und Passwort an. Bitte fragen Sie den Anbieter des Postfachs.',
                str_contains($e->getMessage(), 'TLS') => 'Der Mailserver bietet auf diesem Port keine verschlüsselte Verbindung an. Bitte den anderen Port versuchen (465 oder 587).',
                default => 'Der Mailserver ist nicht erreichbar. Bitte Server und Port prüfen (Einstellungen, Reiter „E-Mail“) und gleich noch einmal versuchen.',
            });
        }

        return $transport;
    }

    private function refused(UnexpectedResponseException $e): MailException
    {
        $this->log($e);

        return new MailException(match (true) {
            in_array($e->getCode(), [421, 450, 451, 452], true) => 'Der Mailserver nimmt die Mail gerade nicht an. Bitte in einigen Minuten noch einmal versuchen.',
            $e->getCode() === 552 => 'Die Mail ist dem Mailserver zu groß, oder das Postfach ist voll.',
            in_array($e->getCode(), [501, 550, 551, 553, 554], true) => 'Der Mailserver hat die Mail abgelehnt. Bitte prüfen Sie die Adresse des Empfängers. Stimmt sie, darf das Postfach vielleicht nicht mit dieser Absenderadresse senden (Einstellungen, Reiter „E-Mail“).',
            default => 'Der Mailserver hat die Mail abgelehnt. Bitte fragen Sie den Anbieter des Postfachs.',
        });
    }

    /** Der Wortlaut des Servers hilft bei der Suche nach der Ursache. Nur die Meldung: Mitschrift und Aufrufe enthalten die Anmeldung. */
    private function log(TransportExceptionInterface $e): void
    {
        Log::warning('E-Mail-Versand: '.mb_substr($e->getMessage(), 0, 500), ['code' => $e->getCode()]);
    }

    /** Der Server wird von Firmen eingetragen: Er darf nie ins interne Netz des Betreibers zeigen. */
    private function assertPublicHost(string $host): void
    {
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host]
            : array_merge(@gethostbynamel($host) ?: [], array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'));
        if ($ips === []) {
            throw new MailException('Den Mailserver „'.$host.'“ gibt es nicht. Bitte die Schreibweise prüfen (Einstellungen, Reiter „E-Mail“).');
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new MailException('Dieser Mailserver ist nicht erlaubt. Bitte den Server des Anbieters eintragen, zum Beispiel smtp.ihr-anbieter.de.');
            }
        }
    }
}
