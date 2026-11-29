<?php

use App\Models\Journey;
use App\Services\SectionDates;
use Illuminate\Database\Migrations\Migration;

/**
 * Daten nachtragen: Reisen mit Reisedatum, deren Strecken noch keines haben (etwa weil die Abreise nur im Angebot stand),
 * bekommen es an der Strecke. Nur fehlende Daten werden ergänzt; abgesagte Reisen bleiben unberührt.
 */
return new class extends Migration
{
    public function up(): void
    {
        $dates = app(SectionDates::class);

        Journey::query()->whereNull('cancelled_on')->whereNotNull('date_from')
            ->whereHas('sections', fn ($q) => $q->whereNull('start_on'))
            ->orderBy('id')->get()
            ->each(fn (Journey $j) => $dates->fromDocument($j, $j->date_from, $j->date_to));
    }

    public function down(): void
    {
        // Nachgetragene Daten bleiben: Sie sind von selbst eingetragenen nicht zu unterscheiden.
    }
};
