<?php

use App\Support\TripFrame;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Beginnt und endet der Einsatz am Betriebshof? Bei Strecken einer Reise steht der Bus dazwischen am Ziel.
 *
 * Bestehende Aufträge: Nur wo noch nichts ausgegeben und keine Uhrzeit eingetragen ist, werden Beginn, Ende und die Tage der Strecke
 * nachgetragen. Sonst bekämen schon eingetragene Zeiten nachträglich eine andere Bedeutung.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trip_orders', function (Blueprint $table) {
            $table->boolean('starts_at_depot')->default(true)->after('date_to');
            $table->boolean('ends_at_depot')->default(true)->after('starts_at_depot');
        });

        $orders = DB::table('trip_orders as o')
            ->join('journey_sections as s', 's.id', '=', 'o.journey_section_id')
            ->leftJoin('documents as d', 'd.id', '=', 'o.document_id')
            ->whereIn('o.status', ['entwurf', 'disponiert'])->where('o.billing_status', '!=', 'abgerechnet')
            ->whereNull('o.depot_departure_at')->whereNull('o.depot_return_at')->whereNull('o.departure_at')->whereNull('o.staging_at')
            ->get(['o.id', 'o.route', 'o.date_from', 'o.date_to', 's.journey_id', 's.kind', 's.start_on', 'd.service_date_from', 'd.service_date_to']);

        foreach ($orders as $o) {
            $kinds = DB::table('journey_sections')->where('journey_id', $o->journey_id)->pluck('kind')->all();
            $route = json_decode($o->route ?? '[]', true) ?: [];
            $values = TripFrame::depots($o->kind, $kinds, $route['trip'] ?? null);
            // Von Hand geänderte Tage bleiben
            $day = fn (?string $d) => $d === null ? null : substr($d, 0, 10);
            if ($day($o->date_from) === $day($o->service_date_from) && $day($o->date_to) === $day($o->service_date_to)) {
                $values += TripFrame::days($o->kind, $kinds, $route, $o->start_on, $o->service_date_from, $o->service_date_to);
            }
            DB::table('trip_orders')->where('id', $o->id)->update($values);
        }
    }

    public function down(): void
    {
        Schema::table('trip_orders', fn (Blueprint $table) => $table->dropColumn(['starts_at_depot', 'ends_at_depot']));
    }
};
