<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Reise als Sammlung einzelner Fahrten, jede mit Festpreis oder nach Strecke (docs/fachlich/ablauf-fahrten.md, Abschnitt 4). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journey_sections', function (Blueprint $table) {
            // Eine Fahrt der Reise; nach Strecke hat sie je Bus eine Zeile mit derselben Kennung. Leer: keine Fahrt einer Reise
            $table->uuid('ride_id')->nullable();
            // Busse einer Fahrt mit Festpreis: Nummer => Fahrzeugtyp
            $table->json('buses')->nullable();
            // Festpreis netto für alle Busse der Fahrt
            $table->decimal('price', 12, 2)->nullable();
        });
        // Ausflug mit demselben Bus: nur Anweisung an den Fahrer, erfasst und abgerechnet wird bei der Hin- und Rückfahrt
        Schema::table('trip_orders', fn (Blueprint $table) => $table->boolean('instruction_only')->default(false));
    }

    public function down(): void
    {
        Schema::table('journey_sections', fn (Blueprint $table) => $table->dropColumn(['ride_id', 'buses', 'price']));
        Schema::table('trip_orders', fn (Blueprint $table) => $table->dropColumn('instruction_only'));
    }
};
