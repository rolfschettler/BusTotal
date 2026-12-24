<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Kontakte zu einem Angebot: Hat der Kunde reagiert, wann wurde nachgefasst, wann ist die nächste Wiedervorlage?
        // Das Angebot ist festgeschrieben und bleibt unverändert (GoBD); die Reaktion steht deshalb daneben, nicht darin.
        // Ein Eintrag wird nie geändert oder gelöscht; eine Korrektur ist ein neuer Eintrag.
        Schema::create('contact_notes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('document_id')->constrained('documents')->restrictOnDelete();
            $table->date('contacted_on');
            $table->string('channel', 12)->default('telefon');       // telefon, email, persoenlich
            $table->string('result', 12)->default('offen');          // offen, zugesagt, abgesagt
            $table->string('note', 500)->nullable();
            $table->date('follow_up_on')->nullable();                // Wiedervorlage („nachfassen am“)
            $table->uuid('created_by')->nullable();
            $table->timestamps();

            $table->index(['document_id', 'contacted_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_notes');
    }
};
