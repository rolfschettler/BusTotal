<?php

namespace Tests\Concerns;

use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\Journey;
use App\Models\JourneySection;
use App\Services\JourneyPlanner;

/**
 * Das Angebot aus der Streckenplanung ist eine einzelne Fahrt nach Strecke. Tests für Reisen mit mehreren Strecken machen daraus eine
 * Reise, deren erste Strecke die Hinfahrt mit allen Bussen ist.
 */
trait StartsJourneys
{
    /**
     * @param  array<string, mixed>  $quote  Antwort von POST /api/quotes/from-tour
     * @return array<string, mixed>
     */
    protected function asJourney(array $quote): array
    {
        $buses = JourneySection::where('journey_id', $quote['journey_id'])->orderBy('bus_no')->get();
        $first = $buses->shift();
        DocumentLine::whereIn('journey_section_id', $buses->pluck('id'))->delete();
        $buses->each(fn (JourneySection $s) => $s->forceDelete());
        $first->update(['pricing' => null, 'bus_no' => null, 'one_way' => false]);
        $first->vehicles()->update(['vehicle_count' => $buses->count() + 1]);
        Document::findOrFail($quote['id'])->forceFill(['price_mode' => 'fest', 'section_signatures' => [$first->id => 'alt']])->save();
        app(JourneyPlanner::class)->quote(Journey::findOrFail($quote['journey_id']));

        return Document::with('lines')->findOrFail($quote['id'])->toArray();
    }
}
