<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Verbindlicher Ablauf (docs/fachlich/ablauf-fahrten.md): Die Art einer Fahrt steht von Anfang an fest. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journey_sections', function (Blueprint $table) {
            // „fest“: Festpreis ohne Wegplanung. Leer: noch nach dem alten Ablauf angelegt (docs/PLAN-ABLAUF.md, Schritt 3 und 4)
            $table->string('pricing', 10)->nullable();
            // Fahrt ins Ausland: Die Rückerfassung ist Pflicht, sonst fehlt der Auslandsanteil für die Steuer
            $table->boolean('abroad')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('journey_sections', fn (Blueprint $table) => $table->dropColumn(['pricing', 'abroad']));
    }
};
