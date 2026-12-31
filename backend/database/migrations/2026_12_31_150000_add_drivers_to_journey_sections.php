<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Fahrt nach Strecke: Fahrerzeit und Übernachtung zählen je Fahrer (docs/fachlich/ablauf-fahrten.md). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journey_sections', fn (Blueprint $table) => $table->unsignedTinyInteger('drivers')->default(1));
    }

    public function down(): void
    {
        Schema::table('journey_sections', fn (Blueprint $table) => $table->dropColumn('drivers'));
    }
};
