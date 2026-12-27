<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Die Reise ist der Ort, an dem man Strecken Schritt für Schritt plant; das Angebot entsteht daraus.
 *
 *  - journey_sections.start_on / surcharge_percent: Fahrtdatum und Zuschlag der Strecke (für die Preise an Wochenende und Feiertag).
 *  - journey_sections.deleted_at: Eine Strecke, die schon in einem festgeschriebenen Beleg steht, verschwindet nur aus der Planung.
 *  - documents.section_signatures: je Strecke der Hash der Eingaben, mit denen ihre Positionen in DIESEM Beleg berechnet wurden. Daran
 *    erkennt der Abgleich, welche Strecke „geändert“ ist (ohne Eintrag: Preise von Hand, nie ungefragt überschreiben).
 *  - documents.replaced_by_id: Ein neues Angebot oder eine geänderte Auftragsbestätigung ersetzt den alten Beleg.
 *  - journeys.manual: Die Reise wurde von Hand angelegt („Neue Reise planen“). Eine solche Reise verschwindet nicht mit ihrem
 *    einzigen Entwurf (anders als die Reise, die mit dem Kurzweg „Angebot erstellen“ entstand).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journey_sections', function (Blueprint $table) {
            $table->date('start_on')->nullable()->after('days');
            $table->decimal('surcharge_percent', 5, 2)->default(0)->after('start_on');
            $table->softDeletes();
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->json('section_signatures')->nullable();
            $table->foreignUuid('replaced_by_id')->nullable()->constrained('documents')->restrictOnDelete();
        });

        Schema::table('journeys', function (Blueprint $table) {
            $table->boolean('manual')->default(false)->after('customer_id');
        });
    }

    public function down(): void
    {
        Schema::table('journeys', function (Blueprint $table) {
            $table->dropColumn('manual');
        });
        Schema::table('documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('replaced_by_id');
            $table->dropColumn('section_signatures');
        });
        Schema::table('journey_sections', function (Blueprint $table) {
            $table->dropColumn(['start_on', 'surcharge_percent', 'deleted_at']);
        });
    }
};
