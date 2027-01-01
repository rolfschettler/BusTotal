<?php

namespace App\Http\Controllers\Api;

use App\Enums\CostCategory;
use App\Enums\TripOrderStatus;
use App\Http\Controllers\Controller;
use App\Models\PricingSetting;
use App\Models\TripOrder;
use App\Services\TripAttention;
use App\Services\TripReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Rückerfassung eines Fahrtauftrags: anzeigen, speichern, erledigen und „erledigt“ zurücknehmen. */
class TripReportController extends Controller
{
    public function __construct(private readonly TripReportService $reports, private readonly TripAttention $attention) {}

    public function show(TripOrder $tripOrder): JsonResponse
    {
        return response()->json($this->payload($tripOrder));
    }

    public function update(Request $request, TripOrder $tripOrder): JsonResponse
    {
        $km = ['nullable', 'integer', 'min:0', 'max:9999999'];
        $money = ['nullable', 'numeric', 'min:0', 'max:999999'];
        $data = $request->validate([
            'actual_passengers' => ['nullable', 'string', 'max:40'],
            'driven_km' => ['nullable', 'integer', 'min:1', 'max:50000'],
            'report_notes' => ['nullable', 'string', 'max:4000'],
            'legs' => ['present', 'array', 'max:30'],
            'legs.*.id' => ['required', 'uuid'],
            'legs.*.times' => ['present', 'array', 'max:60'],
            'legs.*.times.*.event' => ['required', 'string', 'max:100'],
            'legs.*.times.*.date' => ['nullable', 'date_format:Y-m-d'],
            'legs.*.times.*.place' => ['nullable', 'string', 'max:150'],
            'legs.*.times.*.time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'legs.*.times.*.km' => $km,
            'legs.*.times.*.leg' => ['nullable', 'in:betriebshof,befoerderung,leerfahrt'],
            'borders' => ['present', 'array', 'max:20'],
            'borders.*.country' => ['required', 'string', 'max:60'],
            'borders.*.km_in' => $km,
            'borders.*.km_out' => $km,
            'borders.*.source' => ['required', 'in:fahrer,tachograph,navigation'],
            'extras' => ['present', 'array', 'max:40'],
            'extras.*.title' => ['required', 'string', 'max:150'],
            'extras.*.quantity' => ['nullable', 'string', 'max:40'],
            'extras.*.place' => ['nullable', 'string', 'max:100'],
            'extras.*.amount' => $money,
            'extras.*.payment' => ['required', 'in:bar,rechnung'],
            'extras.*.tax_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'costs' => ['present', 'array', 'max:60'],
            'costs.*.category' => ['required', Rule::enum(CostCategory::class)],
            'costs.*.amount' => $money,
            'costs.*.receipt_no' => ['nullable', 'string', 'max:60'],
            'costs.*.travel_service' => ['required', 'boolean'],
            'costs.*.charge_customer' => ['required', 'boolean'],
        ], [
            'driven_km.*' => 'Bitte die gefahrenen Kilometer als ganze Zahl eintragen.',
            'legs.*.times.*.event.required' => 'Bitte jede Zeile bei „Zeiten und Kilometer“ benennen.',
            'legs.*.times.*.time.regex' => 'Bitte die Uhrzeit als HH:MM angeben, zum Beispiel 06:30.',
            'legs.*.times.*.km.integer' => 'Kilometerstände bitte als ganze Zahl eingeben.',
            'borders.*.country.required' => 'Bitte bei jedem Grenzübertritt das Land angeben.',
            'borders.*.km_in.integer' => 'Kilometerstände bitte als ganze Zahl eingeben.',
            'borders.*.km_out.integer' => 'Kilometerstände bitte als ganze Zahl eingeben.',
            'extras.*.title.required' => 'Bitte bei jeder Zusatzleistung angeben, was es war.',
            'extras.*.amount.numeric' => 'Beträge bitte als Zahl eingeben.',
            'costs.*.amount.numeric' => 'Beträge bitte als Zahl eingeben.',
        ]);
        // Die geprüften Daten können die Zeilen in anderer Reihenfolge liefern: nach der Zeilennummer ordnen
        foreach (['legs', 'borders', 'extras', 'costs'] as $list) {
            ksort($data[$list]);
        }
        foreach ($data['legs'] as &$leg) {
            ksort($leg['times']);
        }
        unset($leg);

        return response()->json($this->payload($this->reports->save($tripOrder, $data)));
    }

    public function complete(TripOrder $tripOrder): JsonResponse
    {
        return response()->json($this->payload($this->reports->complete($tripOrder)));
    }

    public function reopen(TripOrder $tripOrder): JsonResponse
    {
        return response()->json($this->payload($this->reports->reopen($tripOrder)));
    }

    /** Der Fahrtauftrag in der Kurzform, seine Rückerfassung und die Auswahllisten. */
    private function payload(TripOrder $order): array
    {
        $order->load(['customer', 'vehicle', 'driver', 'driver2']);
        $pricing = PricingSetting::current();

        return [
            'order' => [
                'id' => $order->id, 'number' => $order->number, 'title' => $order->title, 'bus_no' => $order->bus_no,
                'status' => $order->status->value, 'status_label' => $order->isCancelled() ? 'Abgesagt' : $order->status->label(),
                'cancelled_at' => $order->cancelled_at?->toIso8601String(), 'billing_status' => $order->billing_status,
                'billing_document' => $order->billingDocument?->only(['id', 'number']),
                'date_from' => $order->date_from?->toDateString(), 'date_to' => $order->date_to?->toDateString(),
                'journey_id' => $order->journey_id, 'customer' => $order->customer?->display_name, 'customer_id' => $order->customer_id,
                'vehicle' => $order->vehicle?->display_name, 'external_company' => $order->external_company,
                'drivers' => array_values(array_filter([$order->driver?->display_name, $order->driver2?->display_name])),
                'passengers' => $order->passengers,
                // Nach dem Abschließen: derselbe Schritt wie im Fahrtauftrag und in den Listen (Rechnung, Zahlung)
                'next_step' => $order->status === TripOrderStatus::Erledigt && ! $order->isCancelled() ? $this->attention->next($order, request()->user()->role) : null,
            ],
            'report' => $this->reports->report($order),
            'choices' => [
                'categories' => CostCategory::options(),
                // Vorbelegung des Steuersatzes einer Zusatzleistung: der Satz der Fahrtart
                'default_tax_rate' => (float) $pricing->taxRateFor($order->trip_kind),
                'tax_rates' => collect([$pricing->tax_rate, $pricing->tax_rate_line, $pricing->tax_rate_school, 0])
                    ->map(fn ($r) => (float) $r)->unique()->sortDesc()->values()->all(),
            ],
        ];
    }
}
