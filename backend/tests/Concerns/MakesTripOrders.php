<?php

namespace Tests\Concerns;

use App\Models\TripOrder;

/** Fahrtauftrag mit seinen Strecken anlegen, ohne den Weg über Angebot und Auftragsbestätigung. */
trait MakesTripOrders
{
    /**
     * @param  array<string, mixed>  $over  Felder des Auftrags; Zeiten, Route und Betriebshof gelten für seine (einzige) Strecke
     * @param  list<array<string, mixed>>  $legs  mehrere Strecken, jede mit eigenen Feldern
     */
    protected function makeTripOrder(array $over = [], array $legs = []): TripOrder
    {
        static $bus = 0;
        $forLeg = ['starts_at', 'staging_at', 'departure_at', 'arrival_at', 'return_at', 'return_arrival_at', 'return_place', 'pickup_place', 'ends_at', 'route', 'destination', 'from_depot', 'to_depot', 'journey_section_id'];
        $order = new TripOrder;
        // Ein abgerechneter Auftrag ist gesperrt: erst anlegen, dann sperren
        $billing = array_intersect_key($over, array_flip(['billing_status', 'billing_document_id']));
        $order->forceFill(array_diff_key($over, $billing, array_flip($forLeg)) + [
            'status' => 'entwurf', 'billing_status' => 'offen', 'title' => 'München – Wien', 'trip_kind' => 'gelegenheit', 'vehicle_type' => 'reisebus', 'bus_no' => ++$bus,
        ])->save();

        $common = array_intersect_key($over, array_flip([...$forLeg, 'date_from', 'date_to'])) + ['title' => $order->title, 'destination' => empty($over['route']) && ! collect($legs)->contains(fn (array $l) => ! empty($l['route'])) ? 'Wien' : null];
        foreach ($legs === [] ? [[]] : $legs as $i => $leg) {
            $order->legs()->make()->forceFill($leg + $common + ['position' => $i + 1, 'vehicle_type' => $order->vehicle_type, 'bus_no' => $order->bus_no])->save();
        }
        $order->syncSpan()->forceFill($billing)->save();

        return $order->fresh();
    }

    /** Eingabe für eine Strecke, wie das Formular sie schickt. @return array{legs: list<array<string, mixed>>} */
    protected function leg(TripOrder $order, array $data, int $index = 0): array
    {
        return ['legs' => [['id' => $order->legs()->get()[$index]->id] + $data]];
    }
}
