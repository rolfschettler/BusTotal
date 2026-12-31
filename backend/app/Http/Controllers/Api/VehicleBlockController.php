<?php

namespace App\Http\Controllers\Api;

use App\Enums\BlockType;
use App\Http\Controllers\Controller;
use App\Models\Vehicle;
use App\Models\VehicleBlock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Sperren (Werkstatt, Prüfung) eines Busses. */
class VehicleBlockController extends Controller
{
    public function store(Request $request, Vehicle $vehicle): JsonResponse
    {
        $data = $this->data($request, $vehicle, null);

        return response()->json($vehicle->blocks()->create($data)->fresh(), 201);
    }

    public function update(Request $request, Vehicle $vehicle, VehicleBlock $block): JsonResponse
    {
        abort_unless($block->vehicle_id === $vehicle->id, 404);
        $block->update($this->data($request, $vehicle, $block));

        return response()->json($block->fresh());
    }

    public function destroy(Vehicle $vehicle, VehicleBlock $block): JsonResponse
    {
        abort_unless($block->vehicle_id === $vehicle->id, 404);
        $block->delete();

        return response()->json(['message' => 'Sperre gelöscht.']);
    }

    private function data(Request $request, Vehicle $vehicle, ?VehicleBlock $current): array
    {
        $data = $request->validate([
            'type' => ['required', Rule::enum(BlockType::class)],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        // Zwei Sperren desselben Busses dürfen sich nicht überschneiden (Enddatum zählt mit).
        $overlap = $vehicle->blocks()
            ->when($current, fn ($q) => $q->where('id', '!=', $current->id))
            ->where('start_date', '<=', $data['end_date'])
            ->where('end_date', '>=', $data['start_date'])
            ->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['start_date' => 'In diesem Zeitraum gibt es schon eine Sperre.']);
        }

        return $data;
    }
}
