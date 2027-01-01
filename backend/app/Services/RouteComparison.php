<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Enums\TripOrderStatus;
use App\Models\Journey;
use App\Models\TripOrder;
use App\Models\TripOrderLeg;
use App\Support\TripFrame;
use Illuminate\Support\Carbon;

/**
 * Abgleich: Passen Beleg, Strecke und Fahrtauftrag zusammen? Jede Angabe hat eine Stelle, an der sie gilt (Preis und Tage im Beleg, Weg und
 * Fahrzeit in der Strecke, Uhrzeiten im Fahrtauftrag). Eine später geplante Strecke überschreibt nichts, sie wird hier verglichen.
 */
class RouteComparison
{
    /** Zeiten aus der Strecke sind auf fünf Minuten gerundet: Darunter ist nichts zu knapp */
    private const TOLERANCE_S = 300;

    /**
     * `kind`: nicht_geplant oder zu_knapp. Mehr Zeit als nötig ist kein Widerspruch und steht nur am Feld im Fahrtauftrag.
     *
     * @return list<array{kind: string, section_id: string, order_id: ?string, label: string, entered: string, planned: string}>
     */
    public function forJourney(Journey $journey): array
    {
        if ($journey->isCancelled()) {
            return [];
        }
        $document = app(JourneyPlanner::class)->current($journey);
        $sections = $journey->sections()->get();
        $orders = TripOrder::where('journey_id', $journey->id)->whereNull('cancelled_at')->with('legs')->orderBy('bus_no')->get();
        $open = $orders->reject(fn (TripOrder $o) => $this->closed($o));
        // Ohne Beleg wird noch geplant, nach der Rückerfassung gilt, was gefahren wurde
        if ($document === null || ($orders->isNotEmpty() && $open->isEmpty())) {
            return [];
        }

        $out = [];
        foreach ($sections as $section) {
            $item = fn (string $kind, string $label, string $entered = '', string $planned = '', ?string $order = null) => [
                'kind' => $kind, 'section_id' => $section->id, 'order_id' => $order, 'label' => $label, 'entered' => $entered, 'planned' => $planned,
            ];
            if ($section->isFixedPrice()) {
                continue;
            }
            if ($section->isByHand()) {
                // Nach der Zusage lässt sich keine Strecke mehr planen
                if ($document->isDraft() || $document->type === DocumentType::Angebot) {
                    $out[] = $item('nicht_geplant', $section->title);
                }

                continue;
            }
            foreach ($open as $order) {
                foreach ($order->legs->where('journey_section_id', $section->id) as $leg) {
                    foreach ($this->legTimes($leg) as $time) {
                        if ($time['state'] !== 'passt') {
                            $bus = $open->count() > 1 ? " (Bus {$order->bus_no})" : '';
                            $out[] = $item($time['state'], $time['label'].$bus, $this->clock($time['entered']), $this->clock($time['planned']), $order->id);
                        }
                    }
                }
            }
        }

        return $out;
    }

    /**
     * Die eingetragenen Zeiten neben denen, die sich aus der Strecke ergeben: jeweils ab der eingetragenen Zeit davor. Nur was sich
     * vergleichen lässt.
     *
     * @return array<string, array{label: string, entered: Carbon, planned: Carbon, state: string}> Schlüssel: Feld aus TripOrderLeg::MOMENTS
     */
    public function legTimes(TripOrderLeg $leg): array
    {
        $trip = $leg->route['trip'] ?? null;
        $stops = $trip === null ? [] : TripFrame::stops($trip);
        if ($stops === []) {
            return [];
        }
        $legs = array_values($trip['legs']);
        $count = count($trip['stops']);
        $goal = $stops[$count - 1];
        $home = $stops[$count] ?? null;
        $approach = ! empty($legs[0]['empty']);
        // Mit den Pausen, die auf der leeren Heimfahrt fällig werden
        $homeward = ! empty($legs[count($legs) - 1]['empty']) ? (int) ($trip['elapsed_s'] ?? 0) - ($home ?? $goal)['leave'] : null;

        $out = [];
        $compare = function (string $field, string $label, ?Carbon $from, ?Carbon $to, int $seconds) use (&$out) {
            if ($from === null || $to === null || $seconds <= 0) {
                return;
            }
            $planned = $from->copy()->addSeconds((int) (ceil($seconds / 300) * 300));
            $spare = $to->getTimestamp() - $planned->getTimestamp();
            $out[$field] = ['label' => $label, 'entered' => $to, 'planned' => $planned, 'state' => $spare < -self::TOLERANCE_S ? 'zu_knapp' : 'passt'];
        };

        $toPickup = $leg->from_depot && $approach ? $stops[0]['arrive'] : 0;
        $leaves = $leg->from_depot ? $leg->departure_at : $leg->starts_at;
        if ($toPickup > 0) {
            $leg->staging_at !== null
                ? $compare('staging_at', 'Bereitstellung beim Kunden', $leg->starts_at, $leg->staging_at, $toPickup)
                : $compare('departure_at', 'Abfahrt beim Kunden', $leg->starts_at, $leg->departure_at, $toPickup);
        }

        $drive = $goal['arrive'] - $stops[0]['leave'];
        $where = $leg->destinationText();
        // Ohne Abfahrt beim Kunden zählt der Weg ab dem Betriebshof
        [$start, $seconds] = $leaves !== null ? [$leaves, $drive] : [$leg->starts_at, $toPickup + $drive];
        if (! $leg->hasArrival()) {
            $compare('ends_at', 'Ankunft'.($where === '' ? ' am Ziel' : " in $where"), $start, $leg->ends_at, $seconds);

            return $out;
        }
        $compare('arrival_at', 'Ankunft'.($where === '' ? ' am Ziel' : " in $where"), $start, $leg->arrival_at, $seconds);

        if ($home === null) {
            if ($homeward !== null && $leg->arrival_at !== null) {
                $compare('ends_at', $leg->labels()['end'], $leg->arrival_at, $leg->ends_at, $homeward);
            }

            return $out;
        }

        $back = $home['arrive'] - $goal['leave'];
        if ($leg->to_depot) {
            $compare('return_arrival_at', 'Ankunft nach der Rückfahrt', $leg->return_at, $leg->return_arrival_at, $back);
            // Fehlt eine Zeit dazwischen, muss wenigstens die reine Fahrt in den eingetragenen Zeitraum passen
            [$from, $rest] = match (true) {
                $leg->return_arrival_at !== null => [$leg->return_arrival_at, 0],
                $leg->return_at !== null => [$leg->return_at, $back],
                $leg->arrival_at !== null => [$leg->arrival_at, $back],
                default => [$start, $seconds + $back],
            };
            $compare('ends_at', $leg->labels()['end'], $from, $leg->ends_at, $rest + (int) $homeward);
        } else {
            $compare('ends_at', $leg->labels()['end'], $leg->return_at, $leg->ends_at, $back);
        }

        return $out;
    }

    /** Rückerfasst oder abgerechnet: Es gilt, was gefahren wurde. */
    public function closed(TripOrder $order): bool
    {
        return $order->status === TripOrderStatus::Erledigt || $order->billing_status === 'abgerechnet';
    }

    private function clock(Carbon $moment): string
    {
        return $moment->copy()->timezone('Europe/Berlin')->format('d.m., H:i');
    }
}
