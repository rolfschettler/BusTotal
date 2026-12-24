<?php

namespace App\Services;

use Illuminate\Support\Carbon;

/**
 * Überblick je Vorgang: Was ist zu tun, was ist nachzufassen? Eine einzige Regel für Vorgangsliste, Filter und Startseite.
 *
 * Eingabe ist eine Zeile der Vorgangsliste (siehe ProcessList::rows). Gerechnet wird nur für laufende Vorgänge.
 *  - `todo`: Wir sind dran (Entwurf festschreiben, Fahrt einteilen, Rechnung erstellen …).
 *  - `follow_up`: Der Kunde ist dran und es dauert (Angebot ohne Antwort, Zahlung überfällig oder in 3 Tagen fällig).
 *  - `rejected`: Der Kunde hat das Angebot abgelehnt; der Vorgang ist erledigt.
 * Ein Vorgang kann beides haben; beide Filter finden ihn dann.
 */
class ProcessAttention
{
    /** Tage vor der Fälligkeit, ab denen eine offene Zahlung als „nachfassen“ erscheint */
    public const DUE_SOON_DAYS = 3;

    /** Tage nach dem Festschreiben des Angebots, wenn kein Kontakt eingetragen ist */
    public const OFFER_WAIT_DAYS = 7;

    /**
     * @param  array<string, mixed>  $row
     * @return array{todo: list<string>, follow_up: list<array{kind: string, text: string, days: int}>, rejected: bool}
     */
    public static function of(array $row, ?string $today = null): array
    {
        $none = ['todo' => [], 'follow_up' => [], 'rejected' => false];
        if (($row['state'] ?? 'laufend') !== 'laufend') {
            return $none;
        }

        $today = Carbon::parse($today ?? Carbon::today('Europe/Berlin')->toDateString())->startOfDay();
        $docs = collect($row['documents'] ?? []);
        $valid = fn (string $type) => $docs->filter(fn ($d) => $d['type'] === $type && ! $d['cancelled'])->values();
        $final = fn ($d) => $d['status'] === 'festgeschrieben';

        $offer = $valid('angebot')->filter($final)->last();
        $hasOrder = $valid('auftragsbestaetigung')->filter($final)->isNotEmpty();
        $invoices = $valid('rechnung');
        $todo = [];
        $follow = [];

        foreach ($docs->filter(fn ($d) => ! $d['cancelled'] && $d['status'] === 'entwurf' && $d['type'] !== 'gutschrift') as $d) {
            $todo[] = self::label($d['type']).' ist noch Entwurf: festschreiben';
        }

        // Angebot: Hat der Kunde reagiert?
        if ($offer && ! $hasOrder && $invoices->isEmpty()) {
            $contact = $offer['contact'] ?? null;
            if (($contact['result'] ?? null) === 'abgesagt') {
                return ['todo' => [], 'follow_up' => [], 'rejected' => true];
            }
            if (($contact['result'] ?? null) === 'zugesagt') {
                $todo[] = 'Kunde hat zugesagt: Auftragsbestätigung erstellen';
            } else {
                $since = Carbon::parse($contact['contacted_on'] ?? $offer['document_date'] ?? $today->toDateString())->startOfDay();
                $due = isset($contact['follow_up_on']) ? Carbon::parse($contact['follow_up_on'])->startOfDay() : $since->copy()->addDays(self::OFFER_WAIT_DAYS);
                if ($due->lte($today)) {
                    $days = max(0, (int) $since->diffInDays($today));
                    $follow[] = ['kind' => 'angebot', 'days' => $days, 'text' => $days === 0
                        ? 'Angebot: heute nachfassen'
                        : 'Angebot seit '.$days.' '.($days === 1 ? 'Tag' : 'Tagen').' ohne Antwort'];
                }
            }
        }

        // Nach der Auftragsbestätigung: Fahrten und Rechnung
        if ($hasOrder && $invoices->isEmpty()) {
            $orders = collect($row['trip_orders'] ?? [])->reject(fn ($o) => $o['cancelled']);
            if ($orders->contains(fn ($o) => $o['status'] === 'entwurf')) {
                $todo[] = 'Fahrt einteilen';
            }
            if ($orders->contains(fn ($o) => $o['status'] === 'disponiert')) {
                $todo[] = 'Fahrtauftrag ausgeben';
            }
            $end = $row['date_to'] ?? $row['date_from'] ?? null;
            $travelled = $end !== null && Carbon::parse($end)->startOfDay()->lt($today);
            if ($orders->contains(fn ($o) => $o['status'] === 'ausgegeben' && ($o['date_to'] ?? $o['date_from'] ?? '9999') < $today->toDateString())) {
                $todo[] = 'Fahrt erfassen';
            }
            if ($travelled) {
                $todo[] = 'Rechnung erstellen';
            }
        }

        // Zahlungen: überfällig oder bald fällig
        foreach ($docs->filter(fn ($d) => in_array($d['type'], ['anzahlung', 'rechnung'], true) && ! $d['cancelled'] && $final($d)) as $d) {
            $pay = $d['payment'] ?? null;
            if (! $pay) {
                continue;
            }
            if ($pay['state'] === 'guthaben') {
                $todo[] = 'Guthaben zurückzahlen';
                continue;
            }
            if (! in_array($pay['state'], ['offen', 'teilweise'], true) || empty($d['due_date'])) {
                continue;
            }
            $left = (int) $today->diffInDays(Carbon::parse($d['due_date'])->startOfDay(), false);
            $name = $d['type'] === 'anzahlung' ? 'Anzahlung' : 'Rechnung';
            if ($left < 0) {
                $follow[] = ['kind' => 'zahlung', 'days' => -$left, 'text' => $name.' seit '.(-$left).' '.($left === -1 ? 'Tag' : 'Tagen').' überfällig'];
            } elseif ($left <= self::DUE_SOON_DAYS) {
                $follow[] = ['kind' => 'zahlung_bald', 'days' => 0, 'text' => $name.($left === 0 ? ' heute fällig' : ' in '.$left.' '.($left === 1 ? 'Tag' : 'Tagen').' fällig')];
            }
        }

        return ['todo' => array_values(array_unique($todo)), 'follow_up' => $follow, 'rejected' => false];
    }

    private static function label(string $type): string
    {
        return ['angebot' => 'Angebot', 'auftragsbestaetigung' => 'Auftragsbestätigung', 'anzahlung' => 'Anzahlungsrechnung', 'rechnung' => 'Rechnung'][$type] ?? 'Beleg';
    }
}
