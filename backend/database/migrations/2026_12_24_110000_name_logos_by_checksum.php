<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Logos heißen ab jetzt nach ihrer Prüfsumme und bleiben nach einem Wechsel liegen, damit ein wiederhergestellter Stand sein Logo
 * wiederfindet (Datensicherung). Das vorhandene Logo wird umbenannt abgelegt; die alte Datei bleibt für ältere Sicherungen liegen.
 */
return new class extends Migration
{
    public function up(): void
    {
        $disk = Storage::disk('local');
        foreach (DB::table('company_settings')->whereNotNull('logo_path')->pluck('logo_path', 'id') as $id => $old) {
            if (str_starts_with(basename($old), 'logo-') || ! $disk->exists($old)) {
                continue;
            }
            $new = 'logos/logo-'.hash('sha256', $disk->get($old)).'.'.strtolower(pathinfo($old, PATHINFO_EXTENSION));
            if (! $disk->exists($new) && ! $disk->copy($old, $new)) {
                throw new RuntimeException('Das Logo konnte nicht kopiert werden.');
            }
            DB::table('company_settings')->where('id', $id)->update(['logo_path' => $new]);
        }
    }

    public function down(): void
    {
        // Die neuen Namen funktionieren auch mit dem alten Programm.
    }
};
