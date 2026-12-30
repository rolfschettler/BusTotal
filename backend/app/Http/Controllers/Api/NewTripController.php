<?php

namespace App\Http\Controllers\Api;

use App\Enums\TripKind;
use App\Enums\VehicleType;
use App\Http\Controllers\Controller;
use App\Models\TripOrder;
use App\Services\NewTripService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** „Neue Fahrt“: eine einzelne Fahrt in einem Schritt anlegen, als Angebot oder gleich als Auftrag. */
class NewTripController extends Controller
{
    public function __invoke(Request $request, NewTripService $trips): JsonResponse
    {
        $data = $request->validate([
            'customer_id' => ['required', 'uuid', Rule::exists('customers', 'id')->whereNull('deleted_at')],
            'pickup_place' => ['required', 'string', 'max:255'],
            'destination' => ['required', 'string', 'max:255'],
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            // Fährt der Bus die Gäste auch zurück? Geht es ins Ausland (Umsatzsteuer nur auf den deutschen Teil)?
            'one_way' => ['required', 'boolean'],
            'abroad' => ['required', 'boolean'],
            'vehicle_type' => ['required', Rule::enum(VehicleType::class)],
            'buses' => ['required', 'integer', 'min:1', 'max:20'],
            // Ein Angebot darf ohne Preis beginnen, ein Auftrag wird sofort festgeschrieben und braucht ihn
            'price' => ['nullable', 'required_if_accepted:confirmed', 'numeric', 'gt:0', 'max:9999999'],
            'trip_kind' => ['required', Rule::enum(TripKind::class)],
            'confirmed' => ['required', 'boolean'],
        ], [
            'customer_id.required' => 'Bitte einen Kunden wählen.',
            'customer_id.exists' => 'Dieser Kunde existiert nicht oder ist archiviert.',
            'pickup_place.required' => 'Bitte den Abholort angeben.',
            'vehicle_type.required' => 'Bitte den Fahrzeugtyp wählen.',
            'destination.required' => 'Bitte das Ziel angeben.',
            'date_from.required' => 'Bitte das Abreisedatum angeben.',
            'date_to.required' => 'Bitte das Rückkehrdatum angeben. Bei einer Tagesfahrt ist es der Tag der Abreise.',
            'date_to.after_or_equal' => 'Die Rückkehr liegt vor der Abreise.',
            'buses.*' => 'Bitte 1 bis 20 Busse angeben.',
            'price.required_if_accepted' => 'Bitte den vereinbarten Preis angeben.',
            'price.gt' => 'Der Preis muss größer als 0 sein.',
        ]);
        $document = $trips->create($data);
        $orders = TripOrder::where('document_id', $document->id)->orderBy('bus_no')->pluck('id');

        return response()->json([
            'document_id' => $document->id,
            'number' => $document->number,
            // Leer beim Angebot: Fahrtaufträge entstehen erst mit der Auftragsbestätigung
            'trip_order_ids' => $orders,
        ], 201);
    }
}
