<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Enums\SectionKind;
use App\Enums\TripOrderStatus;
use App\Models\Document;
use App\Models\Journey;
use App\Models\JourneySection;
use App\Models\TripOrder;
use App\Models\TripOrderLeg;
use App\Support\TripFrame;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Abgleich: Passen Beleg, Strecke und Fahrtauftrag zusammen? Jede Angabe hat eine Stelle, an der sie gilt (Preis und Tage im Beleg, Weg und
 * Fahrzeit in der Strecke, Uhrzeiten im Fahrtauftrag). Eine später geplante Strecke überschreibt nichts, sie wird hier verglichen.
 */
class RouteComparison
{
    /** Zeiten aus der Strecke sind auf fünf Minuten gerundet: Darunter ist nichts zu knapp */
    private const TOLERANCE_S = 300;

    /**
     * `kind`: nicht_geplant, rueckfahrt_fehlt oder zu_knapp. Mehr Zeit als nötig ist kein Widerspruch und steht nur am Feld im Fahrtauftrag.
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
            if (! $section->isByRoute() && $this->returnMissing($section, $sections->count(), $document, $open)) {
                $back = $document->service_date_to?->format('d.m.Y');
                $out[] = $item('rueckfahrt_fehlt', 'Rückfahrt', $back ? "zurück am $back" : 'eingetragen', 'nicht geplant');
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

    /**
     * Was die Streckenplanung aus Beleg und Fahrtauftrag schon weiß, damit niemand es ein zweites Mal einträgt. Null ohne gültigen Beleg.
     *
     * @return array<string, mixed>|null
     */
    public function planningHints(JourneySection $section): ?array
    {
        $journey = Journey::findOrFail($section->journey_id);
        $document = app(JourneyPlanner::class)->current($journey);
        if ($section->isByRoute()) {
            // Was in „Neue Fahrt“ steht, trägt niemand ein zweites Mal ein
            return [
                'number' => $document?->number, 'type' => $document?->type->value,
                'date_from' => $section->start_on?->toDateString(), 'date_to' => ($section->isCollected() ? $section->endsOn() : $journey->date_to)?->toDateString(),
                'by_hand' => false, 'date_fixed' => false, 'locked' => false, 'return_expected' => ! $section->one_way,
                'depot_time' => null, 'customer_time' => null, 'departure_at' => null, 'return_at' => null,
            ];
        }
        if ($document === null) {
            return null;
        }
        $count = JourneySection::where('journey_id', $section->journey_id)->count();
        $legs = TripOrderLeg::where('journey_section_id', $section->id)->whereHas('order', fn ($q) => $q->whereNull('cancelled_at'))->orderBy('bus_no')->with('order')->get();
        $leg = $legs->first();
        $clock = fn (?Carbon $c) => $c?->copy()->timezone('Europe/Berlin')->format('H:i');
        $byHand = app(JourneyPlanner::class)->pricedByHand($section);

        return [
            'number' => $document->number,
            'type' => $document->type->value,
            'date_from' => $document->service_date_from?->toDateString(),
            'date_to' => $document->service_date_to?->toDateString(),
            'by_hand' => $byHand,
            // Der Tag einer festgeschriebenen Fahrt gilt aus dem Beleg
            'date_fixed' => $byHand && ! $document->isDraft() && $count === 1 && $document->service_date_from !== null,
            'locked' => $legs->contains(fn (TripOrderLeg $l) => $this->closed($l->order)),
            'return_expected' => $this->returnExpected($section, $count, $document, $legs, $byHand),
            'depot_time' => $leg?->from_depot ? $clock($leg->starts_at) : null,
            'customer_time' => $clock($leg?->from_depot ? $leg->departure_at : $leg?->starts_at),
            // Darauf stimmt die Planung Einsteigen und Aufenthalt ab: Sie soll dieselben Abfahrten zeigen wie der Fahrtauftrag
            'departure_at' => $leg?->from_depot ? $leg->departure_at?->toIso8601String() : null,
            'return_at' => $leg?->return_at?->toIso8601String(),
        ];
    }

    /** Rückerfasst oder abgerechnet: Es gilt, was gefahren wurde. */
    public function closed(TripOrder $order): bool
    {
        return $order->status === TripOrderStatus::Erledigt || $order->billing_status === 'abgerechnet';
    }

    /** @param Collection<int, TripOrder> $orders */
    private function returnMissing(JourneySection $section, int $count, Document $document, Collection $orders): bool
    {
        if ($section->tour_data === null || $section->one_way || ! empty($section->tour_data['round_trip'])) {
            return false;
        }

        return $this->returnExpected($section, $count, $document, $orders->flatMap->legs->where('journey_section_id', $section->id), app(JourneyPlanner::class)->pricedByHand($section));
    }

    /**
     * Gehört zu dieser einen Strecke auch eine Rückfahrt der Gäste? Ein Angebot von Hand gilt hin und zurück, wenn niemand etwas anderes sagt.
     * Bei berechneten Preisen nur, wenn die Rückkehr nach dem Ende der Strecke liegt oder im Fahrtauftrag eine Rückfahrt steht.
     */
    private function returnExpected(JourneySection $section, int $count, Document $document, Collection $legs, bool $byHand): bool
    {
        if ($count !== 1 || $section->kind !== SectionKind::Hinfahrt) {
            return false;
        }
        if ($legs->contains(fn (TripOrderLeg $l) => $l->return_at !== null || $l->return_arrival_at !== null || filled($l->return_place))) {
            return true;
        }
        $legsPlanned = array_values($section->tour_data['legs'] ?? []);
        // Der Bus ist ausdrücklich leer nach Hause geplant
        if ($legsPlanned !== [] && empty($section->tour_data['round_trip']) && ! empty($legsPlanned[count($legsPlanned) - 1]['empty'])) {
            return false;
        }
        if ($byHand) {
            return true;
        }
        $days = max(1, (int) ($section->tour_data['days'] ?? 1));

        return $document->service_date_from !== null && $document->service_date_to !== null
            && $document->service_date_to->gt($document->service_date_from->copy()->addDays($days - 1));
    }

    private function clock(Carbon $moment): string
    {
        return $moment->copy()->timezone('Europe/Berlin')->format('d.m., H:i');
    }
}
