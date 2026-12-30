<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Einzelne Fahrt nach Strecke: Jeder Bus hat seine eigene Strecke, abgerechnet wird nach gefahrenen Kilometern (docs/fachlich/ablauf-fahrten.md). */
return new class extends Migration
{
    public function up(): void
    {
        // Welcher Bus diese Strecke fährt; nur bei pricing = „strecke“
        Schema::table('journey_sections', fn (Blueprint $table) => $table->unsignedTinyInteger('bus_no')->nullable());
        // Gefahrene Kilometer eines Fremdunternehmers, der keinen km-Stand nennt
        Schema::table('trip_orders', fn (Blueprint $table) => $table->unsignedInteger('driven_km')->nullable());
    }

    public function down(): void
    {
        Schema::table('journey_sections', fn (Blueprint $table) => $table->dropColumn('bus_no'));
        Schema::table('trip_orders', fn (Blueprint $table) => $table->dropColumn('driven_km'));
    }
};
