<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Wann die Gäste nach der Rückfahrt wieder aussteigen. Meist nur geschätzt.
        Schema::table('trip_order_legs', fn (Blueprint $table) => $table->dateTime('return_arrival_at')->nullable()->after('return_at'));
    }

    public function down(): void
    {
        Schema::table('trip_order_legs', fn (Blueprint $table) => $table->dropColumn('return_arrival_at'));
    }
};
