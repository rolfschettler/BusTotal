<?php

namespace App\Support;

use App\Enums\SectionKind;
use App\Routing\DrivingTimePlanner;
use Illuminate\Support\Carbon;

/**
 * Wo der Bus zwischen zwei Strecken einer Reise ist, und an welchen Tagen eine Strecke gefahren wird. Alles ergibt sich aus der Planung.
 */
final class TripFrame
{
    /**
     * Bleibt der Bus nach jeder Strecke bis zur nächsten am Ziel der Reise? Am Ziel ist er erst nach einer Hinfahrt; nach einer Rückfahrt
     * oder einer geplanten Leerfahrt zum Betriebshof ist er zu Hause.
     *
     * @param  list<array<string, mixed>>  $sections  Strecken DIESES Busses in ihrer Reihenfolge (`kind`, `trip`)
     * @return list<bool> ein Eintrag je Lücke, also einer weniger als Strecken
     */
    public static function stays(array $sections): array
    {
        $out = [];
        $away = false;
        foreach (array_values($sections) as $i => $s) {
            $legs = array_values($s['trip']['legs'] ?? []);
            $endsHome = $legs !== [] && ! empty($legs[count($legs) - 1]['empty']);
            $away = match ($s['kind'] ?? null) {
                SectionKind::Hinfahrt->value => ! $endsHome && empty($s['trip']['round_trip']),
                SectionKind::VorOrt->value => $away && ! $endsHome,
                default => false,
            };
            if ($next = $sections[$i + 1] ?? null) {
                $first = array_values($next['trip']['legs'] ?? [])[0] ?? [];
                $away = $away && empty($first['empty']);
                $out[] = $away;
            }
        }

        return $out;
    }

    /**
     * Die Tage der Strecke. Nur wenn sie die ganze Reise ist, gilt der Zeitraum des Belegs. Fehlt das Datum einer Fahrt vor Ort,
     * bleibt es offen.
     *
     * @param  int  $count  Zahl der Strecken der Reise
     * @param  array<string, mixed>  $route  Strecke aus dem Beleg (`trip` oder `own`)
     * @return array{date_from: ?string, date_to: ?string}
     */
    public static function days(?string $kind, int $count, array $route, ?string $startOn, ?string $from, ?string $to): array
    {
        $day = fn (?string $d) => $d === null ? null : substr($d, 0, 10);
        [$startOn, $from, $to] = [$day($startOn), $day($from), $day($to)];

        if ($count <= 1 || ($kind === SectionKind::Hinfahrt->value && ! empty($route['trip']['round_trip']))) {
            return ['date_from' => $from ?? $startOn, 'date_to' => $to ?? $from ?? $startOn];
        }

        $more = max(1, (int) ($route['trip']['days'] ?? $route['own']['days'] ?? 1)) - 1;
        $start = $startOn ?? match ($kind) {
            SectionKind::Hinfahrt->value => $from,
            SectionKind::Rueckfahrt->value => $to === null ? null : Carbon::parse($to)->subDays($more)->toDateString(),
            default => null,
        };

        return ['date_from' => $start, 'date_to' => $start === null ? null : Carbon::parse($start)->addDays($more)->toDateString()];
    }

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
     * Die Strecke wurde neu geplant: Zeiten, die noch dem alten Vorschlag entsprechen, ziehen mit. Von Hand Geändertes bleibt.
     *
     * @param  array<string, ?Carbon>  $current
     * @param  array<string, Carbon>  $old
     * @param  array<string, Carbon>  $new
     * @return array<string, ?Carbon> nur die Zeiten, die sich ändern
     */
    public static function follow(array $current, array $old, array $new): array
    {
        $out = [];
        foreach ($current as $field => $now) {
            [$was, $next] = [$old[$field] ?? null, $new[$field] ?? null];
            $untouched = $was === null ? $now === null : ($now !== null && $now->equalTo($was));
            if (! $untouched || ($was === null && $next === null) || ($was !== null && $next !== null && $was->equalTo($next))) {
                continue;
            }
            // Beginn und Ende sind Eckdaten: Ohne neuen Vorschlag gelten die bisherigen weiter
            if ($next !== null || ! in_array($field, ['starts_at', 'ends_at'], true)) {
                $out[$field] = $next;
            }
        }
        // Ein Vorschlag, der nicht in die Reihenfolge der übrigen Zeiten passt (eine davon ist von Hand geändert), entfällt
        $order = ['starts_at', 'staging_at', 'departure_at', 'arrival_at', 'return_at', 'return_arrival_at', 'ends_at'];
        foreach (array_slice($order, 1, 5) as $i => $field) {
            if (! isset($out[$field])) {
                continue;
            }
            $all = $out + $current;
            $before = array_filter(array_map(fn (string $f) => $all[$f] ?? null, array_slice($order, 0, $i + 1)));
            $after = array_filter(array_map(fn (string $f) => $all[$f] ?? null, array_slice($order, $i + 2)));
            if (array_filter($before, fn (Carbon $c) => $c->gt($out[$field])) || array_filter($after, fn (Carbon $c) => $c->lt($out[$field]))) {
                $out[$field] = null;
            }
        }

        return $out;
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
