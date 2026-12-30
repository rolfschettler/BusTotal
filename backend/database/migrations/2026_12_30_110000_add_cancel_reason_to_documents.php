<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** „Stornieren und neu“ (docs/fachlich/ablauf-fahrten.md, Abschnitt 5) */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            // Grund, wenn der Auftrag storniert und neu angelegt wurde; der neue steht in replaced_by_id
            $table->string('cancel_reason', 255)->nullable()->after('replaced_by_id');
        });
        // Der neue Auftrag legt für dieselbe Fahrt und denselben Bus neue Fahrtaufträge an, die stornierten bleiben stehen
        Schema::table('trip_order_legs', function (Blueprint $table) {
            $table->index(['journey_section_id', 'vehicle_type', 'bus_no'], 'trip_order_legs_section_bus_index');
            $table->dropUnique('trip_order_legs_section_bus_unique');
        });
    }

    public function down(): void
    {
        Schema::table('trip_order_legs', function (Blueprint $table) {
            $table->unique(['journey_section_id', 'vehicle_type', 'bus_no'], 'trip_order_legs_section_bus_unique');
            $table->dropIndex('trip_order_legs_section_bus_index');
        });
        Schema::table('documents', fn (Blueprint $table) => $table->dropColumn('cancel_reason'));
    }
};
