<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * E-Mail-Versand (docs/PLAN-EMAIL.md): das Postfach der Firma, eigene Texte je Art und das Protokoll der verschickten Mails.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Eine Zeile je Firma
        Schema::create('mail_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('from_address');
            $table->string('from_name');
            $table->string('host');
            $table->unsignedSmallInteger('port')->default(465);
            $table->string('username');
            $table->text('password')->nullable();                    // verschlüsselt (APP_KEY), leer nach Rückspielung in eine andere Firma
            $table->string('copy_to')->nullable();                   // Archivpostfach: jede Mail geht als Blindkopie dorthin
            $table->text('signature')->nullable();
            $table->timestamps();
        });

        // Nur eigene Texte; ohne Eintrag gilt die Vorgabe aus MailTexts
        Schema::create('mail_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('kind', 30)->unique();
            $table->string('subject', 200);
            $table->text('body');
            $table->timestamps();
        });

        Schema::create('sent_mails', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('request_id')->unique();                    // Kennung aus dem Versandfenster: Ein Doppelklick sendet nicht zweimal
            $table->foreignUuid('document_id')->nullable()->constrained('documents')->cascadeOnDelete();
            $table->foreignUuid('trip_order_id')->nullable()->constrained('trip_orders')->cascadeOnDelete();
            $table->json('recipients');
            $table->string('copy_to')->nullable();
            $table->string('subject');
            $table->text('body');
            $table->json('attachments');                             // Name und SHA-256
            $table->string('status', 12);                            // sendet, gesendet, fehler, unklar
            $table->string('mode', 8);                               // live, test (an die Testadresse), log (nur vorgetäuscht)
            $table->string('error', 500)->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->string('invoice_email')->nullable()->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn('invoice_email'));
        Schema::dropIfExists('sent_mails');
        Schema::dropIfExists('mail_templates');
        Schema::dropIfExists('mail_settings');
    }
};
