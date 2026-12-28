<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Nur Handeingaben; leer gelten Streckenplanung, Standard-Betriebshof und Kundenstamm (TripOrder::depotText(), contact())
        Schema::table('trip_orders', function (Blueprint $table) {
            $table->string('depot_place', 255)->nullable()->after('passengers');
            $table->string('contact_name', 150)->nullable()->after('depot_place');
            $table->string('contact_phone', 50)->nullable()->after('contact_name');
        });
        // Nie benutzt: Ob es eine Rückfahrt gibt, ergibt sich aus der Strecke (TripOrderLeg::hasReturn())
        Schema::table('trip_order_legs', fn (Blueprint $table) => $table->dropColumn('with_return'));
    }

    public function down(): void
    {
        Schema::table('trip_order_legs', fn (Blueprint $table) => $table->boolean('with_return')->default(false)->after('destination'));
        Schema::table('trip_orders', fn (Blueprint $table) => $table->dropColumn(['depot_place', 'contact_name', 'contact_phone']));
    }
};
