<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Geplante Zeiten eines Fahrtauftrags: Abfahrt am Betriebshof, Bereitstellung beim Kunden, Rückkehr zum Betriebshof. Alles in UTC.
 * Die Bereitstellung war bisher nur eine Uhrzeit („HH:MM“ am ersten Fahrtag) und bekommt ein eigenes Datum.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trip_orders', function (Blueprint $table) {
            $table->dateTime('depot_departure_at')->nullable()->after('date_to');
            $table->dateTime('staging_at')->nullable()->after('depot_departure_at');
            $table->dateTime('depot_return_at')->nullable()->after('departure_at');
        });

        foreach (DB::table('trip_orders')->whereNotNull('staging_time')->get(['id', 'date_from', 'staging_time', 'driver_note']) as $o) {
            DB::table('trip_orders')->where('id', $o->id)->update($o->date_from !== null
                ? ['staging_at' => Carbon::parse(substr($o->date_from, 0, 10).' '.$o->staging_time, 'Europe/Berlin')->utc()->toDateTimeString()]
                // Ohne Datum der Fahrt bleibt die Uhrzeit als Hinweis für den Fahrer erhalten
                : ['driver_note' => trim("Bereitstellung {$o->staging_time} Uhr\n{$o->driver_note}")]);
        }

        Schema::table('trip_orders', fn (Blueprint $table) => $table->dropColumn('staging_time'));
    }

    public function down(): void
    {
        Schema::table('trip_orders', fn (Blueprint $table) => $table->string('staging_time', 5)->nullable()->after('departure_at'));
        foreach (DB::table('trip_orders')->whereNotNull('staging_at')->get(['id', 'staging_at']) as $o) {
            DB::table('trip_orders')->where('id', $o->id)->update(['staging_time' => Carbon::parse($o->staging_at, 'UTC')->setTimezone('Europe/Berlin')->format('H:i')]);
        }
        Schema::table('trip_orders', fn (Blueprint $table) => $table->dropColumn(['depot_departure_at', 'staging_at', 'depot_return_at']));
    }
};
