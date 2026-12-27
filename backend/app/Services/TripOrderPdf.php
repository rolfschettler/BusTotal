<?php

namespace App\Services;

use App\Models\CompanySetting;
use App\Models\TripOrder;
use App\Models\TripOrderTime;
use App\Support\PlaceName;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Carbon;

/**
 * Fahrer-Fassung des Fahrtauftrags (A4): Strecke, Fahrzeug, Fahrer, Hinweise und danach ein Erfassungsblatt zum Ausfüllen unterwegs.
 * **Ohne Preise.** Das PDF entsteht bei jedem Abruf neu aus dem aktuellen Stand (Fahrzeug und Fahrer können sich bis zur Fahrt ändern);
 * die Strecke kommt aus dem Stand der Auftragsbestätigung, nicht aus dem Tour-Archiv.
 */
class TripOrderPdf
{
    public function render(TripOrder $order): string
    {
        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $pdf = new Dompdf($options);
        $pdf->setPaper('A4');
        $pdf->loadHtml($this->html($order), 'UTF-8');
        $pdf->render();
        DocumentPdf::addPageNumbers($pdf);

        return (string) $pdf->output();
    }

    /**
     * Vorbelegung der Tabelle „Zeiten und Kilometerstände“ im Erfassungsblatt: nur **Datum und Ort**, keine Uhrzeiten und keine
     * Kilometerstände (die trägt der Fahrer ein). Der Ort ist der Name vor dem ersten Komma („Mietingen, Landkreis Biberach …“ → „Mietingen“).
     * - Abfahrt erster Halt: Beginn der Fahrt (bei gesetzter Abfahrt deren Tag in deutscher Zeit), Ort = erster Halt.
     * - Ankunft Ziel: Ende der Fahrt, sonst Beginn plus die Tage der Tour; Ort = letzter Halt.
     * - Betriebshof: Tag aus den geplanten Zeiten, Ort nur wenn die Tour eine Leerfahrt dorthin enthält. Ohne Angaben bleibt die Zeile leer.
     * - Bereitstellung beim Kunden: nur wenn sie geplant ist.
     * `planned` ist die geplante Zeit für die Rückerfassung; auf dem Blatt steht sie nicht.
     *
     * @return list<array{event: string, date: ?string, place: string, planned: ?string}>
     */
    public function eventRows(TripOrder $order): array
    {
        $route = $order->route ?? [];
        $trip = $route['trip'] ?? null;
        $stops = $trip['stops'] ?? [];
        $legs = $trip['legs'] ?? [];
        $place = fn (?string $label) => $label === null ? '' : PlaceName::short($label);

        $local = fn (?Carbon $m) => $m?->copy()->timezone('Europe/Berlin');
        $begin = $order->starts_at_depot ? $order->departure_at ?? $order->staging_at : $order->depot_departure_at;
        $from = $local($begin)?->startOfDay() ?? $order->date_from?->copy();
        $days = max(1, (int) ($trip['days'] ?? $route['own']['days'] ?? 1));
        $to = $order->date_to?->copy() ?? $from?->copy()->addDays($days - 1);

        $first = $legs[0] ?? null;
        $last = $legs !== [] ? $legs[count($legs) - 1] : null;
        $depotOut = $first !== null && ! empty($first['empty']) ? $place($first['from'] ?? null) : '';
        $depotBack = $last !== null && ! empty($last['empty']) ? $place($last['to'] ?? null) : '';

        $firstStop = $place($stops[0]['label'] ?? null);
        $lastStop = $place($stops !== [] ? $stops[count($stops) - 1]['label'] ?? null : null);
        $fmt = fn ($d) => $d?->format('d.m.Y');

        $row = fn (string $event, ?string $date, string $place, ?Carbon $planned = null) => [
            'event' => $event, 'date' => $date, 'place' => $place, 'planned' => $local($planned)?->format('d.m.Y H:i'),
        ];

        [$out, $back] = [$order->starts_at_depot, $order->ends_at_depot];
        // Ausflug vor Ort mit Rückweg: Ziel und Rückreise gehören dazu, das Ende ist wieder am ersten Halt
        $excursion = ! $out && ! $back && $order->isRoundTrip();

        // Steht der Bus vorher oder nachher am Ziel der Reise, gibt es dort keine Zeile zum Betriebshof. Beginn und Ende des Einsatzes
        // sind dann die Abfahrt am ersten und das Ende am letzten Halt.
        return array_values(array_filter([
            ! $out ? null : $row('Abfahrt Betriebshof', $fmt($local($order->depot_departure_at)), $depotOut, $order->depot_departure_at),
            $out && $order->staging_at ? $row(TripOrderTime::STAGING, $fmt($local($order->staging_at)), $firstStop, $order->staging_at) : null,
            $row('Abfahrt erster Halt', $fmt($from), $firstStop, $out ? $order->departure_at : $order->depot_departure_at),
            ! $out && ! $back && ! $excursion ? null : $row('Ankunft Ziel', $fmt($to), $lastStop, $back || $excursion ? null : $order->depot_return_at),
            ($out && $back) || $excursion ? $row('Abfahrt Rückreise', null, '') : null,
            ! $out && ! $back ? $row('Ende der Fahrt', $fmt($to), $excursion ? $firstStop : $lastStop, $order->depot_return_at) : null,
            ! $back ? null : $row('Ende am Betriebshof', $fmt($local($order->depot_return_at)), $depotBack, $order->depot_return_at),
        ]));
    }

    public function html(TripOrder $order): string
    {
        $order->load(['customer', 'vehicle', 'driver', 'driver2', 'section.journey', 'boardings']);
        $company = CompanySetting::current();
        $brand = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $company->brand_color) ? $company->brand_color : '#1d4e89';

        return view('pdf.trip-order', [
            'order' => $order,
            'events' => $this->eventRows($order),
            'company' => $company,
            'brand' => $brand,
            'brandOn' => DocumentPdf::textOn($brand),
            'logo' => DocumentPdf::logoDataUri($company),
        ])->render();
    }
}
