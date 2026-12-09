<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etappe 4d: regelmäßige Fahrten ohne Reise (Werksverkehr) mit Preis je Fahrt und die Fahrtenliste als Anlage der Monatsrechnung.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trip_orders', function (Blueprint $table) {
            // Netto je Fahrt. Gesetzt nur bei regelmäßigen Fahrten.
            $table->decimal('unit_price', 12, 2)->nullable()->after('bus_no');
            $table->index(['customer_id', 'billing_document_id', 'date_from'], 'trip_orders_open_regular_index');
        });
        // Fahrtenliste, wie sie beim Festschreiben galt (wie tour_snapshot später nicht mehr änderbar)
        Schema::table('documents', fn (Blueprint $table) => $table->json('trip_list')->nullable());
    }

    public function down(): void
    {
        Schema::table('documents', fn (Blueprint $table) => $table->dropColumn('trip_list'));
        Schema::table('trip_orders', function (Blueprint $table) {
            $table->dropIndex('trip_orders_open_regular_index');
            $table->dropColumn('unit_price');
        });
    }
};
