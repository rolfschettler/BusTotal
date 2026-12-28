<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Angebot von Hand: Ohne geplante Strecke stehen Bereitstellungsort und Ziel hier und kommen von hier in den Fahrtauftrag
        Schema::table('journey_sections', function (Blueprint $table) {
            $table->string('pickup_place', 255)->nullable()->after('title');
            $table->string('destination', 255)->nullable()->after('pickup_place');
        });
    }

    public function down(): void
    {
        Schema::table('journey_sections', fn (Blueprint $table) => $table->dropColumn(['pickup_place', 'destination']));
    }
};
