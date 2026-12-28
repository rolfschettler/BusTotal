<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // „Nur Hinfahrt“: Die Strecke ist ohne Rückfahrt richtig geplant, der Abgleich auf der Reise fragt nicht mehr danach
        Schema::table('journey_sections', fn (Blueprint $table) => $table->boolean('one_way')->default(false)->after('destination'));
    }

    public function down(): void
    {
        Schema::table('journey_sections', fn (Blueprint $table) => $table->dropColumn('one_way'));
    }
};
