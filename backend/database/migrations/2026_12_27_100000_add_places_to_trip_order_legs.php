<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Was der Fahrer wissen muss: wo abholen, wohin, wann und wohin zurück
        Schema::table('trip_order_legs', function (Blueprint $table) {
            $table->string('pickup_place', 255)->nullable()->after('to_depot');
            $table->string('destination', 255)->nullable()->after('pickup_place');
            $table->boolean('with_return')->default(false)->after('destination');  // bringt derselbe Einsatz die Gäste auch zurück?
            $table->string('return_place', 255)->nullable()->after('with_return'); // leer: zurück zum Abholort
            $table->dateTime('return_at')->nullable()->after('departure_at');      // Abfahrt am Ziel zur Rückfahrt
        });
    }

    public function down(): void
    {
        Schema::table('trip_order_legs', fn (Blueprint $table) => $table->dropColumn(['pickup_place', 'destination', 'with_return', 'return_place', 'return_at']));
    }
};
