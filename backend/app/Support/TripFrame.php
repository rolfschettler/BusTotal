<?php

namespace App\Support;

use App\Enums\SectionKind;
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
            $out['ends_at'] = $start->copy()->addSeconds((int) (ceil($seconds / 300) * 300));
        }

        return $out;
    }
}
