<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etappe 4b: Abrechnung der gefahrenen Werte. Preisart am Beleg (Festpreis oder nach Kilometern), Herkunft einer Position aus der
 * Rückerfassung, bar an den Fahrer Gezahltes und die Rechnung, mit der ein Fahrtauftrag abgerechnet ist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->string('price_mode', 10)->default('fest');       // fest, km
            $table->decimal('cash_paid', 12, 2)->default(0);          // unterwegs bar bezahlt (nur Rechnungen)
            $table->json('trip_list')->nullable();                    // Anlage der Monatsrechnung, beim Festschreiben abgelegt
        });
        Schema::table('document_lines', function (Blueprint $table) {
            $table->string('source_ref', 80)->nullable();             // km:…, extra:…, cost:…
        });
        Schema::table('document_payments', function (Blueprint $table) {
            $table->boolean('from_trip')->default(false);             // beim Festschreiben aus der Rückerfassung gebucht
        });
    }

    public function down(): void
    {
        Schema::table('document_payments', fn (Blueprint $table) => $table->dropColumn('from_trip'));
        Schema::table('document_lines', fn (Blueprint $table) => $table->dropColumn('source_ref'));
        Schema::table('documents', fn (Blueprint $table) => $table->dropColumn(['price_mode', 'cash_paid', 'trip_list']));
    }
};
