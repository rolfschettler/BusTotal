<?php

namespace App\Support;

use App\Routing\DrivingTimePlanner;
use Illuminate\Support\Carbon;

/**
 * Die Uhrzeiten einer Strecke, gerechnet aus ihrer gespeicherten Planung.
 */
final class TripFrame
{
    private static function after(Carbon $start, int $seconds): Carbon
    {
        // Angefangene Minuten zählen nicht: Ist die Rückfahrt für 15:00 geplant, rechnet die Strecke 15:00:23, und das bleibt 15:00
        return $start->copy()->addMinutes((int) (ceil(intdiv((int) $seconds, 60) / 5) * 5));
    }

    /**
     * Ankunft und Abfahrt je Halt in Sekunden ab Beginn, mit Pausen und Ruhezeiten. Gerechnet aus den gespeicherten Teilstrecken und
     * Aufenthalten, mit denselben Regeln wie in der Streckenplanung und ohne neue Anfrage beim Routendienst. Leer, wenn die Rechnung nicht
     * dieselbe Gesamtdauer ergibt wie die Planung: Dann lieber kein Vorschlag als ein falscher.
     *
     * Führt die Tour zum ersten Halt zurück, steht die Ankunft dort als letzter Eintrag zusätzlich dahinter.
     *
     * @return list<array{arrive: int, leave: int}>
     */
    public static function stops(array $trip): array
    {
        $stops = array_values($trip['stops'] ?? []);
        $legs = array_values($trip['legs'] ?? []);
        if (count($stops) < 2 || $legs === []) {
            return [];
        }
        $dwell = fn (int $i): int => (int) ($stops[$i]['dwell_minutes'] ?? 0) * 60;
        // Beginnt die Tour am Betriebshof, endet die erste Teilstrecke am ersten Halt, sonst am zweiten
        $offset = empty($legs[0]['empty']) ? 1 : 0;
        $plan = [];
        foreach ($legs as $i => $leg) {
            $plan[] = ['drive_s' => (int) $leg['duration_s'], 'dwell_s' => $dwell($i + $offset), 'driver_free' => ! empty($stops[$i + $offset]['driver_free'])];
        }

        // Ob an ein oder zwei Tagen 10 Stunden gelenkt wird, steht nicht in der Tour. Die Gesamtdauer verrät es.
        foreach ([0, 1, 2] as $extended) {
            $result = (new DrivingTimePlanner)->plan($plan, $offset === 1 ? $dwell(0) : 0, $extended);
            if ($result['summary']['elapsed_s'] !== (int) ($trip['elapsed_s'] ?? 0)) {
                continue;
            }
            $arrive = [];
            foreach ($result['events'] as $e) {
                if ($e['type'] === 'drive') {
                    $arrive[$e['leg'] + $offset] = $e['start_s'] + $e['duration_s'];
                }
            }
            $out = [];
            foreach (array_keys($stops) as $i) {
                // Eine Teilstrecke ohne Fahrzeit (zweimal derselbe Ort) hat keine eigene Fahrt
                $at = $arrive[$i] ?? ($out === [] ? 0 : $out[$i - 1]['leave']);
                $out[] = ['arrive' => $at, 'leave' => $at + $dwell($i)];
            }
            if (! empty($trip['round_trip']) && isset($arrive[count($stops)])) {
                $out[] = ['arrive' => $arrive[count($stops)], 'leave' => $arrive[count($stops)]];
            }

            return $out;
        }

        return [];
    }

    /**
     * Vorschlag für die Zeiten, wenn bei der Strecke eine Abfahrtszeit geplant ist: gerechnet aus den gespeicherten Fahr- und Pausenzeiten.
     * Was die Planung nicht weiß (etwa die Anfahrt vom Betriebshof), bleibt leer.
     *
     * @param  array<string, mixed>|null  $trip  Tour der Strecke
     * @return array<string, Carbon>
     */
    public static function times(?array $trip, ?string $startAt, ?string $day, bool $fromDepot, bool $toDepot): array
    {
        if ($startAt === null || $trip === null || $day === null) {
            return [];
        }
        $legs = array_values($trip['legs'] ?? []);
        $start = Carbon::parse($startAt)->timezone('Europe/Berlin');
        // Das Datum kann nach der Planung geändert worden sein, die Uhrzeit gilt weiter
        $start = Carbon::parse("$day {$start->format('H:i')}", 'Europe/Berlin')->utc();
        $out = [$fromDepot && empty($legs[0]['empty']) ? 'departure_at' : 'starts_at' => $start];
        $seconds = (int) ($trip['elapsed_s'] ?? 0);
        if ($seconds > 0 && (! $toDepot || ! empty($legs[count($legs) - 1]['empty'] ?? false))) {
            // Auf fünf Minuten gerundet: Es ist ein Vorschlag
            $out['ends_at'] = self::after($start, $seconds);
        }

        // Unterwegs: wann der Bus beim Kunden ist, dort abfährt und wann die Gäste am Ziel wieder losfahren
        $stops = self::stops($trip);
        if ($fromDepot && ! empty($legs[0]['empty']) && isset($stops[0])) {
            $out['departure_at'] = self::after($start, $stops[0]['leave']);
            if ($stops[0]['leave'] > $stops[0]['arrive']) {
                $out['staging_at'] = self::after($start, $stops[0]['arrive']);
            }
        }
        $goal = $stops[count($trip['stops'] ?? []) - 1] ?? null;
        // Endet der Einsatz am Ziel, ist die Ankunft schon `ends_at`
        if ($goal !== null && ($toDepot || ! empty($trip['round_trip']))) {
            $out['arrival_at'] = self::after($start, $goal['arrive']);
        }
        // Ohne geplanten Aufenthalt am Ziel ist nicht bekannt, wann es zurückgeht
        if (! empty($trip['round_trip']) && $goal !== null && $goal['leave'] > $goal['arrive']) {
            $out['return_at'] = self::after($start, $goal['leave']);
            $home = $stops[count($trip['stops'])] ?? null;
            if ($toDepot && $home !== null) {
                $out['return_arrival_at'] = self::after($start, $home['arrive']);
            }
        }

        return $out;
    }
}
