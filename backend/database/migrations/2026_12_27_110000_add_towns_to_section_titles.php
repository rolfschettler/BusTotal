<?php

use App\Models\JourneySection;
use App\Services\QuoteService;
use App\Support\PlaceName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * „Messering 6 – Am Schloßpark 19“ wird zu „Dresden – Königsbrück“: Strecken und noch nicht ausgegebene Fahrtaufträge, deren
 * Bezeichnung nur die Straße nennt. Belege bleiben unverändert, die Strecke gilt gegenüber dem Angebot weiter als aktuell.
 */
return new class extends Migration
{
    public function up(): void
    {
        $quotes = app(QuoteService::class);
        foreach (JourneySection::with('vehicles')->get() as $s) {
            $title = PlaceName::improve($s->title, $s->tour_data['stops'] ?? []);
            if ($title === $s->title) {
                continue;
            }
            $current = $s->priced_signature !== null && $s->priced_signature === $quotes->signature($s);
            $s->title = $title;
            DB::table('journey_sections')->where('id', $s->id)->update(['title' => $title] + ($current ? ['priced_signature' => $quotes->signature($s)] : []));
        }

        foreach (DB::table('trip_orders')->whereNotNull('journey_section_id')->whereNull('number')->where('billing_status', '!=', 'abgerechnet')->get(['id', 'title', 'route']) as $o) {
            $trip = json_decode($o->route ?? '[]', true)['trip'] ?? [];
            $title = PlaceName::improve($o->title, $trip['stops'] ?? []);
            if ($title !== $o->title) {
                DB::table('trip_orders')->where('id', $o->id)->update(['title' => $title]);
            }
        }
    }

    public function down(): void
    {
        // Die besseren Bezeichnungen bleiben.
    }
};
