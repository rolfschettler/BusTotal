<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Enums\TripKind;
use App\Models\Document;
use App\Models\Journey;
use App\Models\PricingSetting;
use Illuminate\Support\Facades\DB;

/**
 * „Neue Fahrt“: der eine Einstieg für eine einzelne Fahrt. Aus den Eckdaten entsteht das Angebot als Entwurf oder, wenn der Kunde schon
 * zugesagt hat, die festgeschriebene Auftragsbestätigung mit einem Fahrtauftrag je Bus. Die Reise dazu entsteht im Hintergrund.
 */
class NewTripService
{
    public function __construct(private readonly DocumentService $documents, private readonly JourneyService $journeys) {}

    /** Nach Strecke: Zuerst wird je Bus der Weg geplant, daraus entstehen Preis und Belege. */
    public function createByRoute(array $data): Journey
    {
        return $this->journeys->startByRoute($data);
    }

    /**
     * @param  array{customer_id: string, pickup_place: string, destination: string, date_from: string, date_to: string, one_way: bool, abroad: bool, vehicle_type: string, buses: int, price?: ?string, trip_kind: string, confirmed: bool}  $data
     */
    public function create(array $data): Document
    {
        // Beides oder nichts: Lässt sich der Auftrag nicht festschreiben, bleibt kein halber Entwurf zurück.
        return DB::transaction(function () use ($data) {
            $destination = trim($data['destination']);
            $title = mb_substr("Fahrt nach {$destination}", 0, 150);
            $kind = TripKind::from($data['trip_kind']);
            $buses = (int) $data['buses'];

            $document = $this->documents->createDraft($data['confirmed'] ? DocumentType::Auftragsbestaetigung : DocumentType::Angebot, [
                'customer_id' => $data['customer_id'], 'subject' => $title,
                'service_date_from' => $data['date_from'], 'service_date_to' => $data['date_to'],
                'pickup_place' => trim($data['pickup_place']), 'destination' => $destination,
            ], [[
                'title' => $title, 'description' => DocumentService::busText($buses), 'quantity' => '1', 'unit' => 'pauschal',
                'trip_kind' => $kind->value, 'unit_price' => (string) ($data['price'] ?? 0), 'tax_rate' => PricingSetting::current()->taxRateFor($kind), 'tax_note' => null,
            ]], trip: ['pricing' => 'fest', 'one_way' => $data['one_way'], 'abroad' => $data['abroad'], 'vehicle_type' => $data['vehicle_type'], 'buses' => $buses]);

            return $data['confirmed'] ? $this->documents->finalize($document) : $document;
        });
    }
}
