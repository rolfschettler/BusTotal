<?php

namespace App\Services;

use Illuminate\Support\Carbon;

/**
 * Überblick je Vorgang: Was ist zu tun, was ist nachzufassen? Eine einzige Regel für Vorgangsliste, Filter und Startseite.
 *
 * Eingabe ist eine Zeile der Vorgangsliste (siehe ProcessList::rows). Gerechnet wird nur für laufende Vorgänge; bei einer
 * abgesagten Reise zählt allein das Geld, das der Kunde zurückbekommt.
 *  - `todo`: Wir sind dran (Entwurf festschreiben, Fahrt einteilen, Rechnung erstellen …).
 *  - `follow_up`: Der Kunde ist dran und es dauert (Angebot ohne Antwort, Zahlung überfällig oder in 3 Tagen fällig).
 *    Ein Angebot ohne Antwort zählt sofort, wenn die Abfahrt höchstens 7 Tage entfernt ist: Sonst käme die Erinnerung nach der Fahrt.
 * Ein Vorgang kann beides haben; beide Filter finden ihn dann.
 */
class ProcessAttention
{
    /** Tage vor der Fälligkeit, ab denen eine offene Zahlung als „nachfassen“ erscheint */
    public const DUE_SOON_DAYS = 3;

    /** Tage nach dem Festschreiben des Angebots, wenn kein Kontakt eingetragen ist */
    public const OFFER_WAIT_DAYS = 7;

    /** Tage vor der Abfahrt, ab denen ein Angebot ohne Antwort sofort als „nachfassen“ erscheint */
    public const DEPARTURE_SOON_DAYS = 7;

    /**
     * @param  array<string, mixed>  $row
     * @return array{todo: list<string>, follow_up: list<array{kind: string, document_id: ?string, text: string, days: int}>}
     */
    public static function of(array $row, ?string $today = null): array
    {
        $none = ['todo' => [], 'follow_up' => []];
        if (($row['state'] ?? null) === 'abgesagt') {
            return ['todo' => array_map(self::refundText(...), self::refunds($row['documents'] ?? [], true)), 'follow_up' => []];
        }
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
        $trips = collect($row['trip_orders'] ?? [])->reject(fn ($o) => $o['cancelled']);
        // Eine Rechnung lässt sich erst festschreiben, wenn alle Fahrten erfasst sind: Bis dahin ist die Fahrt dran, nicht der Entwurf
        $tripsOpen = $trips->contains(fn ($o) => $o['status'] !== 'erledigt');
        $todo = [];
        $follow = [];

        foreach ($docs->filter(fn ($d) => ! $d['cancelled'] && $d['status'] === 'entwurf' && $d['type'] !== 'gutschrift'
            && ! ($d['type'] === 'rechnung' && $tripsOpen)) as $d) {
            $todo[] = self::label($d['type']).' ist noch Entwurf: festschreiben';
        }

        // Angebot: Hat der Kunde reagiert?
        if ($offer && ! $hasOrder && $invoices->isEmpty()) {
            $contact = $offer['contact'] ?? null;
            if (($contact['result'] ?? null) === 'zugesagt') {
                $todo[] = 'Kunde hat zugesagt: Auftragsbestätigung erstellen';
            } else {
                $since = Carbon::parse($contact['contacted_on'] ?? $offer['document_date'] ?? $today->toDateString())->startOfDay();
                $due = isset($contact['follow_up_on']) ? Carbon::parse($contact['follow_up_on'])->startOfDay() : $since->copy()->addDays(self::OFFER_WAIT_DAYS);
                $departure = isset($row['date_from']) ? Carbon::parse($row['date_from'])->startOfDay() : null;
                // Letzter Stand vor der Abfahrt und diese ist nah (oder schon vorbei): nicht länger warten, als die Fahrt entfernt ist.
                $urgent = $departure !== null && $since->lte($departure) && $departure->lte($today->copy()->addDays(self::DEPARTURE_SOON_DAYS));
                // Ein selbst gewählter Termin vor der Abfahrt gilt weiter.
                $planned = isset($contact['follow_up_on']) && $departure !== null && $due->lt($departure);
                if ($due->lte($today) || ($urgent && ! $planned)) {
                    $days = max(0, (int) $since->diffInDays($today));
                    $follow[] = ['kind' => 'angebot', 'document_id' => $offer['id'] ?? null, 'days' => $days, 'text' => match (true) {
                        $urgent => self::departureText($departure, $today).', noch keine Antwort',
                        $days === 0 => 'Angebot: heute nachfassen',
                        default => 'Angebot seit '.$days.' '.($days === 1 ? 'Tag' : 'Tagen').' ohne Antwort',
                    }];
                }
            }
        }

        // Nach der Auftragsbestätigung: Fahrten und Rechnung
        if ($hasOrder && $invoices->filter($final)->isEmpty()) {
            // Vorbei und eingeteilt: Jetzt zählt nur noch die Rückerfassung, auch wenn der Auftrag nie ausgegeben wurde (wie TripAttention)
            $driven = fn ($o) => $o['status'] !== 'erledigt' && ($o['date_to'] ?? $o['date_from'] ?? '9999') < $today->toDateString()
                && ($o['status'] === 'ausgegeben' || ! empty($o['external_company']) || (! empty($o['vehicle']) && ! empty($o['drivers'])));
            // Dieselbe Regel wie bei den Fahrtaufträgen (TripAttention): Ein Auftrag kann auch nach dem Ausgeben wieder zu tun sein
            if ($trips->contains(fn ($o) => ($o['step'] ?? null) === 'umplanen')) {
                $todo[] = 'Fahrt umplanen';
            }
            if ($trips->contains(fn ($o) => ($o['step'] ?? null) === 'informieren')) {
                $todo[] = 'Fahrer informieren';
            }
            if ($trips->contains(fn ($o) => $o['status'] === 'entwurf' && ! $driven($o))) {
                $todo[] = 'Fahrtauftrag fertig planen';
            }
            if ($trips->contains(fn ($o) => $o['status'] === 'disponiert' && ! $driven($o))) {
                $todo[] = 'Fahrtauftrag ausgeben';
            }
            $end = $row['date_to'] ?? $row['date_from'] ?? null;
            $travelled = $end !== null && Carbon::parse($end)->startOfDay()->lt($today);
            if ($trips->contains($driven)) {
                $todo[] = 'Fahrt erfassen';
            }
            if ($travelled && $invoices->isEmpty()) {
                $todo[] = 'Rechnung erstellen';
            }
        }

        foreach (self::refunds($row['documents'] ?? []) as $d) {
            $todo[] = self::refundText($d);
        }

        // Zahlungen: überfällig oder bald fällig
        foreach ($docs->filter(fn ($d) => in_array($d['type'], ['anzahlung', 'rechnung'], true) && ! $d['cancelled'] && $final($d)) as $d) {
            $pay = $d['payment'] ?? null;
            if (! $pay) {
                continue;
            }
            if ($pay['state'] === 'guthaben') {
                $todo[] = self::creditText($pay['credit']);

                continue;
            }
            // Erst verschicken, dann auf das Geld warten: Vorher gibt es beim Kunden nichts nachzufassen
            if (self::unsent($d)) {
                $todo[] = self::label($d['type']).' verschicken';

                continue;
            }
            if (! in_array($pay['state'], ['offen', 'teilweise'], true) || empty($d['due_date'])) {
                continue;
            }
            $left = (int) $today->diffInDays(Carbon::parse($d['due_date'])->startOfDay(), false);
            $name = $d['type'] === 'anzahlung' ? 'Anzahlung' : 'Rechnung';
            if ($left < 0) {
                $follow[] = ['kind' => 'zahlung', 'document_id' => $d['id'] ?? null, 'days' => -$left, 'text' => $name.' seit '.(-$left).' '.($left === -1 ? 'Tag' : 'Tagen').' überfällig'];
            } elseif ($left <= self::DUE_SOON_DAYS) {
                $follow[] = ['kind' => 'zahlung_bald', 'document_id' => $d['id'] ?? null, 'days' => 0, 'text' => $name.($left === 0 ? ' heute fällig' : ' in '.$left.' '.($left === 1 ? 'Tag' : 'Tagen').' fällig')];
            }
        }

        return ['todo' => array_values(array_unique($todo)), 'follow_up' => $follow];
    }

    /** Festgeschrieben und noch zu bezahlen, aber das Häkchen „an den Kunden verschickt“ fehlt. @param array<string, mixed> $doc */
    public static function unsent(array $doc): bool
    {
        return empty($doc['sent_at']) && in_array($doc['payment']['state'] ?? null, ['offen', 'teilweise'], true);
    }

    /**
     * Stornierte Rechnungen und Anzahlungen, auf denen noch Geld des Kunden liegt. Ist die Reise abgesagt, gehört dazu auch jede
     * bezahlte Anzahlung, die keine Rechnung (etwa über Stornokosten) abgezogen hat. Dieselbe Auswahl trifft Journey::scopeRefundable.
     *
     * @param  iterable<array<string, mixed>>  $documents
     * @return list<array<string, mixed>>
     */
    public static function refunds(iterable $documents, bool $journeyCancelled = false): array
    {
        return collect($documents)->filter(fn (array $d) => (float) ($d['payment']['paid'] ?? 0) > 0
            && ($d['payment']['state'] === 'storniert' || ($journeyCancelled && $d['type'] === 'anzahlung' && empty($d['payment']['settled_by']))))->values()->all();
    }

    /** @param array<string, mixed> $doc */
    public static function refundText(array $doc): string
    {
        $what = $doc['payment']['state'] === 'storniert' ? self::label($doc['type']).' storniert' : 'Reise abgesagt';

        return $what.': '.self::money($doc['payment']['paid']).' zurückzahlen';
    }

    public static function creditText(string $credit): string
    {
        return 'Guthaben: '.self::money($credit).' zurückzahlen';
    }

    private static function money(string $amount): string
    {
        return number_format((float) $amount, 2, ',', '.').' €';
    }

    private static function departureText(Carbon $departure, Carbon $today): string
    {
        $left = (int) $today->diffInDays($departure, false);

        return match (true) {
            $left < 0 => 'Abfahrt war am '.$departure->format('d.m.Y'),
            $left === 0 => 'Abfahrt heute',
            $left === 1 => 'Abfahrt morgen',
            default => 'Abfahrt in '.$left.' Tagen',
        };
    }

    public static function label(string $type): string
    {
        return ['angebot' => 'Angebot', 'auftragsbestaetigung' => 'Auftragsbestätigung', 'anzahlung' => 'Anzahlungsrechnung', 'rechnung' => 'Rechnung'][$type] ?? 'Beleg';
    }
}
