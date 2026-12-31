<?php

namespace App\Services;

use App\Models\CompanySetting;
use App\Models\TripOrder;
use App\Models\TripOrderLeg;
use App\Models\TripOrderTime;
use App\Support\PlaceName;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Carbon;

/**
 * Fahrer-Fassung des Fahrtauftrags (A4): ein Blatt für alle Strecken des Busses, mit Fahrzeug, Fahrer, Hinweise und danach ein Erfassungsblatt zum Ausfüllen unterwegs.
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
     * Vorbelegung der Tabelle „Zeiten und Kilometerstände“ im Erfassungsblatt, für eine Strecke: nur **Datum und Ort**, keine Uhrzeiten und keine
     * Kilometerstände (die trägt der Fahrer ein). Der Ort ist der Name vor dem ersten Komma („Mietingen, Landkreis Biberach …“ → „Mietingen“).
     * - Abfahrt erster Halt: Beginn der Fahrt (bei gesetzter Abfahrt deren Tag in deutscher Zeit), Ort = erster Halt.
     * - Ankunft Ziel: Ende der Fahrt, sonst Beginn plus die Tage der Tour; Ort = Ziel.
     * - Betriebshof: Tag aus den geplanten Zeiten, Ort von Hand, aus der Leerfahrt der Tour oder der Standard der Firma.
     * - Abfahrt Rückreise: Ort = Ziel, Tag nur wenn die Rückfahrt geplant ist (Festpreis: sonst der letzte Reisetag, die Ankunft am Ziel dann am ersten).
     * - Ankunft Rückreise: nur wenn die Gäste mit zurückfahren. Bis dahin sind sie an Bord, erst danach ist der Bus leer.
     * - Bereitstellung beim Kunden: nur wenn sie geplant ist.
     * `planned` ist die geplante Zeit für die Rückerfassung; auf dem Blatt steht sie nicht.
     *
     * @return list<array{event: string, date: ?string, place: string, planned: ?string}>
     */
    public function eventRows(TripOrderLeg $leg): array
    {
        $route = $leg->route ?? [];
        $trip = $route['trip'] ?? null;
        $stops = $trip['stops'] ?? [];
        $legs = $trip['legs'] ?? [];
        $place = fn (?string $label) => $label === null ? '' : PlaceName::short($label);

        $local = fn (?Carbon $m) => $m?->copy()->timezone('Europe/Berlin');
        $begin = $leg->from_depot ? $leg->departure_at ?? $leg->staging_at : $leg->starts_at;
        $from = $local($begin)?->startOfDay() ?? $leg->date_from?->copy();
        $days = max(1, (int) ($trip['days'] ?? $route['own']['days'] ?? 1));
        $to = $leg->date_to?->copy() ?? $from?->copy()->addDays($days - 1);

        $first = $legs[0] ?? null;
        $last = $legs !== [] ? $legs[count($legs) - 1] : null;
        $depotOut = $first !== null && ! empty($first['empty']) ? $place($first['from'] ?? null) : '';
        $depotBack = $last !== null && ! empty($last['empty']) ? $place($last['to'] ?? null) : '';

        $manual = $leg->order?->depot_place;
        $depotOut = $manual ?: $depotOut ?: (string) $leg->order?->depotText();
        $depotBack = $manual ?: $depotBack ?: (string) $leg->order?->depotText();

        $firstStop = $leg->pickupText() ?: $place($stops[0]['label'] ?? null);
        $lastStop = $leg->destinationText();
        $fmt = fn ($d) => $d?->format('d.m.Y');

        $row = fn (string $event, ?string $date, string $place, ?Carbon $planned = null) => [
            'event' => $event, 'date' => $date, 'place' => $place, 'planned' => $local($planned)?->format('d.m.Y H:i'),
        ];

        [$out, $back] = [$leg->from_depot, $leg->to_depot];
        // Ausflug vor Ort mit Rückweg: Ziel und Rückreise gehören dazu, das Ende ist wieder am ersten Halt
        $excursion = ! $out && ! $back && ($leg->isRoundTrip() || $leg->isExcursion());

        // Festpreis hin und zurück: Hinfahrt am ersten, Rückreise am letzten Tag, solange keine Uhrzeit geplant ist
        $both = $leg->isFixedPrice() && $leg->guestsReturn();
        [$there, $home] = $both ? [$from, $to] : [$to, null];

        // Steht der Bus vorher oder nachher am Ziel der Reise, gibt es dort keine Zeile zum Betriebshof. Beginn und Ende des Einsatzes
        // sind dann die Abfahrt am ersten und das Ende am letzten Halt.
        return array_values(array_filter([
            ! $out ? null : $row('Abfahrt Betriebshof', $fmt($local($leg->starts_at)), $depotOut, $leg->starts_at),
            $out && $leg->staging_at ? $row(TripOrderTime::STAGING, $fmt($local($leg->staging_at)), $firstStop, $leg->staging_at) : null,
            $row($leg->isExcursion() ? 'Abfahrt vor Ort' : 'Abfahrt erster Halt', $fmt($from), $firstStop, $out ? $leg->departure_at : $leg->starts_at),
            ! $out && ! $back && ! $excursion ? null : $row('Ankunft Ziel', $fmt($local($leg->hasArrival() ? $leg->arrival_at : null) ?? $there), $lastStop, $leg->hasArrival() ? $leg->arrival_at : $leg->ends_at),
            ($out && $back && $leg->hasReturn()) || $excursion ? $row('Abfahrt Rückreise', $fmt($local($leg->return_at) ?? $home), $lastStop, $leg->return_at) : null,
            $out && $back && $leg->guestsReturn() ? $row('Ankunft Rückreise', $fmt($local($leg->return_arrival_at) ?? $home), $leg->returnText() ?: $firstStop, $leg->return_arrival_at) : null,
            ! $out && ! $back ? $row($leg->isExcursion() ? 'Rückkehr vor Ort' : 'Ende der Fahrt', $fmt($to), $excursion ? $firstStop : $lastStop, $leg->ends_at) : null,
            ! $back ? null : $row('Ende am Betriebshof', $fmt($local($leg->ends_at)), $depotBack, $leg->ends_at),
        ]));
    }

    public function html(TripOrder $order): string
    {
        $order->load(['customer', 'vehicle', 'driver', 'driver2', 'journey', 'legs.boardings']);
        $company = CompanySetting::current();
        $contact = $order->contact();
        $brand = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $company->brand_color) ? $company->brand_color : '#1d4e89';

        return view('pdf.trip-order', [
            'order' => $order,
            'depot' => $order->depotText(),
            'contact' => implode(' · ', array_filter([$contact['name'], $contact['phone'] === '' ? '' : 'Tel. '.$contact['phone']])),
            'events' => $order->legs->mapWithKeys(fn (TripOrderLeg $l) => [$l->id => $this->eventRows($l)])->all(),
            'company' => $company,
            'brand' => $brand,
            'brandOn' => DocumentPdf::textOn($brand),
            'logo' => DocumentPdf::logoDataUri($company),
        ])->render();
    }
}
