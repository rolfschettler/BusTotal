<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Häkchen „an den Kunden verschickt“ an Rechnung, Anzahlungs- und Stornorechnung: wann und von wem gesetzt */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->timestamp('sent_at')->nullable()->after('finalized_by');
            $table->uuid('sent_by')->nullable()->after('sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('documents', fn (Blueprint $table) => $table->dropColumn(['sent_at', 'sent_by']));
    }
};
