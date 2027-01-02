<?php

namespace App\Services\Mail;

/** Was der Empfänger bekommt, in Worten: dieselbe Angabe im Beleg, im Versandfenster und im Verlauf. */
class MailFormat
{
    /**
     * @param  list<string|null>  $kinds  Arten der Anhänge: pdf, zugferd, xml
     * @return array{label: string, note: string|null}|null null bei Mails, zu denen die Art nicht gespeichert ist
     */
    public static function of(array $kinds, bool $invoice = false): ?array
    {
        return match (true) {
            in_array('xml', $kinds, true) => ['label' => 'PDF und XML', 'note' => 'Zwei Dateien: das PDF zum Lesen und die XML (XRechnung) als E-Rechnung für die Behörde.'],
            in_array('zugferd', $kinds, true) => ['label' => 'ZUGFeRD', 'note' => 'Eine Datei: ein PDF zum Lesen, in dem die E-Rechnung (XML) steckt.'],
            in_array('pdf', $kinds, true) => ['label' => 'PDF', 'note' => $invoice ? 'Nur zum Lesen, ohne E-Rechnung.' : null],
            default => null,
        };
    }
}
