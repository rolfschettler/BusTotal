<?php

namespace App\Http\Controllers\Api;

use App\Enums\TripKind;
use App\Http\Controllers\Controller;
use App\Models\TripOrder;
use App\Services\RegularTripService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Regelmäßige Fahrten (Werksverkehr): als Serie anlegen, einzeln streichen, monatlich abrechnen. */
class RegularTripController extends Controller
{
    public function __construct(private readonly RegularTripService $trips) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'customer_id' => ['required', 'uuid', Rule::exists('customers', 'id')->whereNull('deleted_at')],
            'title' => ['required', 'string', 'max:150'],
            'pickup_place' => ['nullable', 'string', 'max:255'],
            'destination' => ['required', 'string', 'max:255'],
            'unit_price' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'trip_kind' => ['required', Rule::enum(TripKind::class)],
            'dates' => ['required', 'array', 'min:1', 'max:200'],
            'dates.*' => ['required', 'date_format:Y-m-d'],
            'depot_time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'staging_time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'arrival_time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'back_time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'back_arrival_time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'return_place' => ['nullable', 'string', 'max:255'],
            'return_time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/', 'different:depot_time'],
            'vehicle_id' => ['nullable', 'uuid', Rule::exists('vehicles', 'id')->whereNull('deleted_at')],
            'driver_id' => ['nullable', 'uuid', Rule::exists('drivers', 'id')->whereNull('deleted_at')],
        ], [
            'customer_id.required' => 'Bitte einen Kunden wählen.',
            'title.required' => 'Bitte eine Bezeichnung angeben.',
            'unit_price.required' => 'Bitte den Preis je Fahrt angeben.',
            'unit_price.gt' => 'Der Preis je Fahrt muss größer als 0 sein.',
            'dates.required' => 'Bitte mindestens einen Termin wählen.',
            'dates.max' => 'Es sind höchstens 200 Termine auf einmal möglich. Bitte den Zeitraum kürzer wählen.',
            'destination.required' => 'Bitte das Ziel angeben.',
            'depot_time.required' => 'Bitte die Abfahrt am Betriebshof angeben.',
            'return_time.required' => 'Bitte die geplante Rückkehr zum Betriebshof angeben.',
            'return_time.different' => 'Abfahrt und Rückkehr am Betriebshof sind gleich. Bitte prüfen.',
            '*.regex' => 'Bitte die Uhrzeit als HH:MM angeben, zum Beispiel 05:30.',
        ]);

        return response()->json($this->trips->createSeries($data + ['staging_time' => null, 'time' => null, 'vehicle_id' => null, 'driver_id' => null]), 201);
    }

    public function drop(Request $request, TripOrder $tripOrder): JsonResponse
    {
        $data = $request->validate(['dropped' => ['required', 'boolean']]);
        $this->trips->drop($tripOrder, (bool) $data['dropped']);

        return response()->json(['ok' => true]);
    }

    public function billing(): JsonResponse
    {
        return response()->json($this->trips->groups());
    }

    public function invoice(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['required', 'uuid'],
        ], ['ids.required' => 'Bitte mindestens eine Fahrt wählen.']);

        return response()->json(['id' => $this->trips->invoice($data['ids'])->id], 201);
    }
}
