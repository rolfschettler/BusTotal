<?php

namespace App\Services\Mail;

use App\Models\CompanySetting;
use App\Models\MailSetting;
use App\Models\MailTemplate;

/**
 * Betreff und Text je Art von Mail: eigener Text der Firma, sonst die Vorgabe. Platzhalter stehen in geschweiften Klammern.
 * Hat ein Platzhalter keinen Wert (bezahlte Rechnung: keine Fälligkeit), entfällt seine ganze Zeile.
 */
class MailTexts
{
    public const KINDS = [
        'angebot' => 'Angebot', 'auftragsbestaetigung' => 'Auftragsbestätigung', 'rechnung' => 'Rechnung',
        'anzahlung' => 'Anzahlungsrechnung', 'gutschrift' => 'Stornorechnung', 'fahrtauftrag' => 'Fahrtauftrag',
    ];

    private const DOCUMENT = ['anrede' => 'Anrede', 'nummer' => 'Nummer', 'betreff' => 'Betreff des Belegs', 'reisetag' => 'Reisetag', 'betrag' => 'Betrag', 'firma' => 'Ihre Firma'];

    private const DEFAULTS = [
        'angebot' => ['Angebot {nummer}', "{anrede}\n\nvielen Dank für Ihre Anfrage. Im Anhang finden Sie unser Angebot {nummer}.\nReisetag: {reisetag}\n\nHaben Sie Fragen oder möchten Sie buchen? Antworten Sie einfach auf diese E-Mail."],
        'auftragsbestaetigung' => ['Auftragsbestätigung {nummer}', "{anrede}\n\nvielen Dank für Ihren Auftrag. Im Anhang finden Sie die Auftragsbestätigung {nummer}.\nReisetag: {reisetag}\n\nBitte prüfen Sie die Angaben und melden Sie sich, wenn etwas nicht stimmt."],
        'rechnung' => ['Rechnung {nummer}', "{anrede}\n\nim Anhang finden Sie unsere Rechnung {nummer}.\nBitte überweisen Sie den offenen Betrag bis zum {faellig}.\n\nVielen Dank, dass Sie mit uns gefahren sind."],
        'anzahlung' => ['Anzahlungsrechnung {nummer}', "{anrede}\n\nim Anhang finden Sie unsere Anzahlungsrechnung {nummer}.\nBitte überweisen Sie den offenen Betrag bis zum {faellig}."],
        'gutschrift' => ['Stornorechnung {nummer}', "{anrede}\n\nim Anhang finden Sie unsere Stornorechnung {nummer}."],
        'fahrtauftrag' => ['Fahrtauftrag {nummer}: {fahrt}', "{anrede}\n\nim Anhang finden Sie den Fahrtauftrag {nummer}.\nFahrt: {fahrt}\nTermin: {termin}\nAbfahrt: {abfahrt}\n\nHaben Sie schon eine frühere Fassung bekommen, gilt nur noch diese."],
    ];

    /** @return array<string, string> Platzhalter => Bezeichnung */
    public static function placeholders(string $kind): array
    {
        return match ($kind) {
            'fahrtauftrag' => ['anrede' => 'Anrede', 'nummer' => 'Nummer', 'fahrt' => 'Fahrt', 'termin' => 'Termin', 'abfahrt' => 'Abfahrt', 'firma' => 'Ihre Firma'],
            'rechnung', 'anzahlung' => self::DOCUMENT + ['faellig' => 'Fällig am'],
            default => self::DOCUMENT,
        };
    }

    /** @return array{subject: string, body: string} */
    public static function default(string $kind): array
    {
        return ['subject' => self::DEFAULTS[$kind][0], 'body' => self::DEFAULTS[$kind][1]];
    }

    /** @return array<string, array{subject: string, body: string}> */
    public function all(): array
    {
        $own = MailTemplate::all()->keyBy('kind');

        return collect(self::KINDS)->map(fn ($label, $kind) => $own->has($kind) ? $own[$kind]->only(['subject', 'body']) : self::default($kind))->all();
    }

    /** Nur speichern, was von der Vorgabe abweicht. So kommen bessere Vorgaben auch bei den Firmen an. */
    public function save(string $kind, string $subject, string $body): void
    {
        $body = str_replace("\r\n", "\n", trim($body));
        if (['subject' => $subject, 'body' => $body] === self::default($kind)) {
            MailTemplate::where('kind', $kind)->get()->each->delete();

            return;
        }
        MailTemplate::updateOrCreate(['kind' => $kind], ['subject' => $subject, 'body' => $body]);
    }

    /** Falsch geschriebene Platzhalter, sonst stünden sie so beim Kunden. @return list<string> */
    public static function unknown(string $kind, string $text): array
    {
        preg_match_all('/\{([^{}\n]*)\}/u', $text, $m);

        return array_values(array_unique(array_diff($m[1], array_keys(self::placeholders($kind)))));
    }

    /**
     * @param  array<string, ?string>  $values
     * @return array{subject: string, body: string} Der Text mit Signatur
     */
    public function fill(string $kind, array $values): array
    {
        $text = $this->all()[$kind];
        $lines = [];
        foreach (explode("\n", $text['body']) as $line) {
            preg_match_all('/\{(\w+)\}/u', $line, $m);
            foreach ($m[1] as $key) {
                if (blank($values[$key] ?? null)) {
                    continue 2;
                }
            }
            $lines[] = $this->replace($line, $values);
        }
        $subject = trim(preg_replace('/\s+/u', ' ', $this->replace($text['subject'], $values)), ' :');

        return ['subject' => mb_substr($subject, 0, 200), 'body' => rtrim(implode("\n", $lines))."\n\n".$this->signature()];
    }

    public function signature(): string
    {
        return MailSetting::first()?->signature ?: self::defaultSignature();
    }

    public static function defaultSignature(): string
    {
        $c = CompanySetting::current();

        return implode("\n", array_filter([
            'Mit freundlichen Grüßen', '', $c->name, $c->street, trim("{$c->postal_code} {$c->city}"),
            $c->phone ? "Telefon {$c->phone}" : null, $c->website,
        ], fn ($l) => $l === '' || filled($l)));
    }

    private function replace(string $text, array $values): string
    {
        // In einem Durchgang: Steht in einem Wert selbst eine Klammer, bleibt sie Text
        return strtr($text, collect($values)->mapWithKeys(fn ($v, $k) => ['{'.$k.'}' => (string) $v])->all());
    }

    /** „Guten Tag Frau Huber,“ – ohne Anrede mit dem vollen Namen, ohne Namen nur „Guten Tag,“ */
    public static function greeting(?string $salutation, ?string $first, ?string $last): string
    {
        $name = in_array($salutation, ['Herr', 'Frau'], true) && filled($last) ? "$salutation $last" : trim("$first $last");

        return trim("Guten Tag $name").',';
    }
}
