<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ankunft am Ziel, wenn der Einsatz danach weitergeht. Meist nur geschätzt.
        Schema::table('trip_order_legs', fn (Blueprint $table) => $table->dateTime('arrival_at')->nullable()->after('departure_at'));
    }

    public function down(): void
    {
        Schema::table('trip_order_legs', fn (Blueprint $table) => $table->dropColumn('arrival_at'));
    }
};
