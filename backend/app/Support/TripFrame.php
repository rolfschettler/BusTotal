<?php

namespace App\Support;

use App\Enums\SectionKind;
use Illuminate\Support\Carbon;

/**
 * Wo und an welchen Tagen der Einsatz eines Busses auf einer Strecke beginnt und endet. In einer Reise bleibt der Bus zwischen
 * Hinfahrt und Rückfahrt am Ziel: Dann gibt es dazwischen weder Rückkehr noch Abfahrt am Betriebshof.
 */
final class TripFrame
{
    /**
     * @param  list<string>  $kinds  Arten aller Strecken der Reise (SectionKind)
     * @param  array<string, mixed>|null  $trip  Tour der Strecke (`legs`, `round_trip`)
     * @return array{starts_at_depot: bool, ends_at_depot: bool}
     */
    public static function depots(?string $kind, array $kinds, ?array $trip): array
    {
        $legs = array_values($trip['legs'] ?? []);
        // Ohne eine Strecke anderer Art beginnt und endet jede Fahrt zu Hause
        $alone = $kind === null || array_diff($kinds, [$kind]) === [];
        $out = $kind === SectionKind::Hinfahrt->value;

        return [
            'starts_at_depot' => $alone || $out || ! empty($legs[0]['empty'] ?? false),
            'ends_at_depot' => $alone || $kind === SectionKind::Rueckfahrt->value
                // Geplante Leerfahrt nach Hause, oder die Hinfahrt führt schon wieder zurück
                || ($legs !== [] && ! empty($legs[count($legs) - 1]['empty'])) || ($out && ! empty($trip['round_trip'])),
        ];
    }

    /**
     * Die Tage der Strecke. Nur wenn sie die ganze Reise ist, gilt der Zeitraum des Belegs. Fehlt das Datum einer Fahrt vor Ort,
     * bleibt es offen, statt den Bus für die ganze Reise zu belegen.
     *
     * @param  list<string>  $kinds
     * @param  array<string, mixed>  $route  Strecke aus dem Beleg (`trip` oder `own`)
     * @return array{date_from: ?string, date_to: ?string}
     */
    public static function days(?string $kind, array $kinds, array $route, ?string $startOn, ?string $from, ?string $to): array
    {
        $day = fn (?string $d) => $d === null ? null : substr($d, 0, 10);
        [$startOn, $from, $to] = [$day($startOn), $day($from), $day($to)];

        $whole = $kind === null || count($kinds) <= 1 || ($kind === SectionKind::Hinfahrt->value && ! empty($route['trip']['round_trip']));
        if ($whole) {
            return ['date_from' => $from ?? $startOn, 'date_to' => $to];
        }

        $more = max(1, (int) ($route['trip']['days'] ?? $route['own']['days'] ?? 1)) - 1;
        $start = $startOn ?? match ($kind) {
            SectionKind::Hinfahrt->value => $from,
            SectionKind::Rueckfahrt->value => $to === null ? null : Carbon::parse($to)->subDays($more)->toDateString(),
            default => null,
        };

        return ['date_from' => $start, 'date_to' => $start === null ? null : Carbon::parse($start)->addDays($more)->toDateString()];
    }
}
