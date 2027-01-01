<?php

namespace Tests\Concerns;

use App\Models\JourneySection;
use Illuminate\Testing\TestResponse;

/** Eine Reise aus einzelnen Fahrten anlegen und planen, mit denselben Anfragen wie die Oberfläche. */
trait PlansRides
{
    /** Leere Reise; liefert ihre ID */
    protected function collection(?string $customerId = null, string $title = 'Villach-Reise'): string
    {
        return $this->postJson('/api/journeys', ['title' => $title, 'customer_id' => $customerId])->assertCreated()->json('id');
    }

    /** Fahrt hinzufügen: hin und zurück am 10.05.2027 nach Strecke, mit einem neuen Doppeldecker */
    protected function addRide(string $journey, array $over = []): TestResponse
    {
        return $this->postJson("/api/journeys/$journey/rides", $over + [
            'way' => 'hin_rueck', 'pickup_place' => 'München', 'destination' => 'Wien', 'date_from' => '2027-05-10', 'date_to' => '2027-05-10', 'abroad' => false,
            'bus_numbers' => [], 'new_buses' => 1, 'vehicle_type' => 'doppeldecker', 'pricing' => 'strecke', 'price' => null,
        ]);
    }

    /** Ausflug vor Ort mit Bus 1, abgerechnet mit seiner Hin- und Rückfahrt */
    protected function addExcursion(string $journey, string $day, array $over = []): TestResponse
    {
        return $this->addRide($journey, $over + ['way' => 'vor_ort', 'pickup_place' => 'Hotel Post', 'destination' => 'Ossiacher See', 'date_from' => $day, 'date_to' => $day,
            'bus_numbers' => [1], 'new_buses' => 0, 'vehicle_type' => null, 'pricing' => null]);
    }

    /** Strecke speichern wie die Streckenplanung */
    protected function saveSection(string $section, array $body): TestResponse
    {
        return $this->putJson($this->sectionUrl($section), $body);
    }

    protected function sectionUrl(string $section): string
    {
        return '/api/journeys/'.JourneySection::findOrFail($section)->journey_id."/sections/$section";
    }

    /** Kilometer und Fahrzeit von Hand, ohne Route */
    protected function figures(float $km, int $drive = 18000, int $days = 1): array
    {
        return ['figures' => ['loaded_km' => $km, 'empty_km' => 0, 'drive_s' => $drive, 'days' => $days]];
    }

    /** Positionen, wie das Formular sie zurückschickt */
    protected function formLines(array $lines): array
    {
        return array_map(fn (array $l) => array_intersect_key($l, array_flip(['title', 'description', 'quantity', 'unit', 'trip_kind', 'unit_price', 'tax_rate', 'tax_note', 'journey_section_id', 'vehicle_type'])), $lines);
    }
}
