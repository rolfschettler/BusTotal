<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Werkstatt, Prüfung: In dieser Zeit steht der Bus nicht zur Verfügung (wie driver_absences beim Fahrer).
        Schema::create('vehicle_blocks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('vehicle_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);                              // werkstatt, pruefung, sonstige
            $table->date('start_date')->index();
            $table->date('end_date')->index();                       // einschließlich
            $table->string('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_blocks');
    }
};
