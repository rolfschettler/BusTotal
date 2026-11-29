<?php

use App\Support\JourneySearchTerms;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Suchwörter je Reise (Titel, Strecken, alle Orte): So findet die Vorgangsliste ein Fahrtziel am Wortanfang über den Index.
        Schema::create('journey_search_terms', function (Blueprint $table) {
            $table->foreignUuid('journey_id')->constrained()->cascadeOnDelete();
            $table->string('term', 100);

            $table->primary(['journey_id', 'term']);
            $table->index(['term', 'journey_id']);
        });

        // Vorhandene Reisen nachtragen
        DB::table('journeys')->orderBy('id')->pluck('id')->each(fn (string $id) => JourneySearchTerms::refresh($id));
    }

    public function down(): void
    {
        Schema::dropIfExists('journey_search_terms');
    }
};
