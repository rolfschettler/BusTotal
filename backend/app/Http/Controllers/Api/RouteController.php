<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\RespondsToRoutingFailure;
use App\Http\Controllers\Controller;
use App\Http\Requests\RouteCalculateRequest;
use App\Models\Vehicle;
use App\Routing\RoutingException;
use App\Services\PlaceFinder;
use App\Services\TourCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Streckenplanung: Adresssuche und Tourberechnung. Beides ruft einen externen Dienst auf, der Kontingente hat;
 * deshalb sind beide Wege begrenzt und nur für Admin und Disponent.
 *
 * Fehler des Dienstes kommen mit deutscher Meldung zurück, bewusst NICHT als 5xx: Das Frontend deutet 502/503/504 als
 * "Server nicht erreichbar" (siehe httpErrorText). Hier ist unser Server erreichbar, der Fremddienst nicht.
 *  - 422: am eingegebenen Ort liegt es (keine Straße in der Nähe, Route zu lang)
 *  - 424: der Dienst selbst (nicht eingerichtet, Kontingent erreicht, antwortet nicht)
 */
class RouteController extends Controller
{
    use RespondsToRoutingFailure;

    /**
     * Orte und Adressen suchen (für die Eingabe der Halte): `data` alle Treffer, `match` die Entscheidung der Ortsregel (eindeutig,
     * mehrdeutig mit Treffern zur Wahl, nicht gefunden).
     */
    public function geocode(Request $request, PlaceFinder $finder): JsonResponse
    {
        $data = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:200'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);

        try {
            $match = $finder->find($data['q']);
        } catch (RoutingException $e) {
            return $this->failure($e);
        }

        return response()->json([
            'data' => array_map(fn ($h) => $h->toArray(), array_slice($match->hits, 0, (int) ($data['limit'] ?? 5))),
            'match' => $match->toArray(),
        ]);
    }

    /** Tour berechnen: Strecke, Fahrzeit, Ablauf mit Pausen und Ruhezeiten. Speichert nichts. */
    public function calculate(RouteCalculateRequest $request, TourCalculator $calculator): JsonResponse
    {
        $data = $request->validated();
        $vehicle = isset($data['vehicle_id']) ? Vehicle::find($data['vehicle_id']) : null;

        try {
            $result = $calculator->calculate(
                $data['stops'],
                $data['depot'] ?? null,
                (bool) ($data['return_to_depot'] ?? true),
                $vehicle,
                isset($data['start_at']) ? CarbonImmutable::parse($data['start_at']) : null,
                (int) ($data['extended_days'] ?? 0),
                (bool) ($data['optimize'] ?? false),
                (bool) ($data['from_depot'] ?? true),
            );
        } catch (RoutingException $e) {
            return $this->failure($e);
        }

        return response()->json($result);
    }

}
