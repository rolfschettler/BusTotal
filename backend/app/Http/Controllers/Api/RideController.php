<?php

namespace App\Http\Controllers\Api;

use App\Enums\VehicleType;
use App\Http\Controllers\Controller;
use App\Models\Journey;
use App\Models\JourneySection;
use App\Services\JourneyPlanner;
use App\Services\JourneyService;
use App\Services\RideService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** Die Fahrten einer Reise anlegen und ändern. Entfernt werden sie wie jede Strecke (JourneyController::destroySection). */
class RideController extends Controller
{
    public function __construct(private readonly RideService $rides, private readonly JourneyService $journeys, private readonly JourneyPlanner $planner) {}

    public function store(Request $request, Journey $journey): JsonResponse
    {
        $section = $this->rides->add($journey->id, $this->validated($request));

        // `ride`: Nach Strecke geht es mit der Planung dieses Busses weiter
        return response()->json($this->payload($journey) + ['ride' => ['id' => $section->id, 'by_route' => $section->isByRoute()]], 201);
    }

    public function update(Request $request, Journey $journey, JourneySection $section): JsonResponse
    {
        abort_unless($section->journey_id === $journey->id, 404);
        $this->rides->update($section, $this->validated($request));

        return response()->json($this->payload($journey));
    }

    private function payload(Journey $journey): array
    {
        $journey = $journey->fresh();

        return $this->journeys->detail($journey) + ['quote' => $this->planner->status($journey)];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'way' => ['required', Rule::in(array_keys(RideService::WAYS))],
            'pickup_place' => ['required', 'string', 'max:255'],
            'destination' => ['required', 'string', 'max:255'],
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from', 'before_or_equal:'.rescue(fn () => Carbon::parse($request->input('date_from'))->addDays(59)->toDateString(), '9999-12-31', false)],
            'abroad' => ['required', 'boolean'],
            'bus_numbers' => ['present', 'array', 'max:20'],
            'bus_numbers.*' => ['integer', 'distinct'],
            'new_buses' => ['required', 'integer', 'min:0', 'max:20'],
            'vehicle_type' => ['nullable', Rule::enum(VehicleType::class)],
            'pricing' => ['nullable', Rule::in(['fest', 'strecke'])],
            'price' => ['nullable', 'numeric', 'gt:0', 'max:9999999'],
        ], [
            'way.*' => 'Bitte die Art der Fahrt wählen.',
            'pickup_place.required' => 'Bitte den Abholort angeben.',
            'destination.required' => 'Bitte das Ziel angeben.',
            'date_from.*' => 'Bitte den ersten Tag angeben.',
            'date_to.after_or_equal' => 'Der letzte Tag liegt vor dem ersten.',
            'date_to.before_or_equal' => 'Eine Fahrt dauert höchstens 60 Tage.',
            'date_to.*' => 'Bitte den letzten Tag angeben.',
            'new_buses.*' => 'Bitte 0 bis 20 Busse angeben.',
            'price.gt' => 'Der Preis muss größer als 0 sein.',
        ]);
    }
}
