<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Welche Busse eine Strecke fahren, steht an einer Stelle: `journey_sections.buses` (Nummer => Fahrzeugtyp). Die frühere Tabelle mit Typ
 * und Anzahl entfällt, und jede Strecke hat eine Abrechnung (fest oder strecke).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('journey_sections')->whereNull('pricing')->update(['pricing' => 'fest']);
        foreach (DB::table('journey_sections')->whereNull('buses')->get(['id', 'bus_no']) as $section) {
            $rows = DB::table('journey_section_vehicles')->where('journey_section_id', $section->id)->orderBy('vehicle_type')->get();
            $buses = [];
            foreach ($rows as $row) {
                for ($i = 0; $i < max(1, (int) $row->vehicle_count); $i++) {
                    $buses[($section->bus_no ?? 1) + count($buses)] = $row->vehicle_type;
                }
            }
            DB::table('journey_sections')->where('id', $section->id)->update(['buses' => json_encode((object) ($buses ?: [$section->bus_no ?? 1 => null]))]);
        }
        Schema::table('journey_sections', fn (Blueprint $table) => $table->string('pricing', 10)->default('fest')->nullable(false)->change());
        Schema::drop('journey_section_vehicles');
    }

    public function down(): void
    {
        // Nur die leere Tabelle: Die Angaben stehen in `buses`
        Schema::create('journey_section_vehicles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('journey_section_id')->constrained()->cascadeOnDelete();
            $table->string('vehicle_type', 30)->nullable();
            $table->unsignedSmallInteger('vehicle_count')->default(1);
            $table->timestamps();
        });
        Schema::table('journey_sections', fn (Blueprint $table) => $table->string('pricing', 10)->nullable()->default(null)->change());
    }
};
