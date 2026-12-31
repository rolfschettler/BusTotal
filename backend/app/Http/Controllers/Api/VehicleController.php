<?php

namespace App\Http\Controllers\Api;

use App\Enums\BlockType;
use App\Enums\VehicleEquipment;
use App\Enums\VehicleType;
use App\Http\Controllers\Controller;
use App\Http\Requests\VehicleRequest;
use App\Models\Vehicle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class VehicleController extends Controller
{
    /** Die früheste der vier Fristen. Leere Fristen zählen nicht (LEAST liefert sonst NULL, sobald eine Spalte leer ist). */
    private const NEXT_DEADLINE = "NULLIF(LEAST(COALESCE(hu_due_date, '9999-12-31'), COALESCE(sp_due_date, '9999-12-31'), COALESCE(tachograph_due_date, '9999-12-31'), COALESCE(tachograph_read_due_date, '9999-12-31'), COALESCE(service_due_date, '9999-12-31')), '9999-12-31')";

    /**
     * Erlaubte Sortierungen (siehe CustomerController::SORTS): Die Anfrage wählt nur einen Eintrag der festen Liste.
     */
    private const SORTS = [
        'fleet_number' => ['fleet_number'],
        'plate' => ['license_plate'],
        'type' => ['type'],
        'model' => ['manufacturer', 'model'],
        'seats' => ['seats'],
        'deadline' => [self::NEXT_DEADLINE],
    ];

    /** Liste mit Suche, Filter, Sortierung und Seiten (je 20 Fahrzeuge). */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::enum(VehicleType::class)],
            'deadline' => ['nullable', Rule::in(['overdue', 'soon'])],
            'archived' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(array_keys(self::SORTS))],
            'dir' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);

        $query = Vehicle::query()->withBlockedToday();

        if ($request->boolean('archived')) {
            $query->onlyTrashed();
        }

        if ($type = $request->query('type')) {
            $query->where('type', $type);
        }

        // Fristfilter: mindestens eine Frist ist abgelaufen bzw. läuft innerhalb ihrer Vorwarnzeit (meist 30 Tage,
        // „Fahrzeugeinheit auslesen“ 14 Tage) oder früher ab.
        if ($deadline = $request->query('deadline')) {
            $query->where(function ($w) use ($deadline) {
                foreach (array_keys(Vehicle::DEADLINES) as $col) {
                    $deadline === 'overdue'
                        ? $w->orWhere($col, '<', now()->toDateString())
                        : $w->orWhere($col, '<=', now()->addDays(Vehicle::warnDaysOf($col))->toDateString());
                }
            });
        }

        if ($q = trim((string) $request->query('q'))) {
            // % und _ sind in LIKE Platzhalter, hier wörtlich gemeint.
            $like = '%'.addcslashes($q, '%_\\').'%';
            $query->where(function ($w) use ($like) {
                foreach (['fleet_number', 'license_plate', 'manufacturer', 'model', 'vin'] as $col) {
                    $w->orWhere($col, 'like', $like);
                }
            });
        }

        // Standard: nach Fuhrparknummer. Leere Werte immer am Ende, bei Gleichstand entscheidet die Fuhrparknummer,
        // sonst könnte ein Fahrzeug beim Blättern auf zwei Seiten erscheinen oder fehlen.
        $sort = $request->query('sort') ?: 'fleet_number';
        $dir = $request->query('dir') === 'desc' ? 'desc' : 'asc';
        foreach (self::SORTS[$sort] as $expression) {
            $query->orderByRaw("({$expression}) IS NULL")->orderByRaw("{$expression} {$dir}");
        }

        return response()->json($query->orderBy('fleet_number')->paginate(20)->withQueryString());
    }

    public function store(VehicleRequest $request): JsonResponse
    {
        return response()->json($this->loaded(Vehicle::create($request->validated())->id), 201);
    }

    public function show(Vehicle $vehicle): JsonResponse
    {
        return response()->json($this->loaded($vehicle->id));
    }

    public function update(VehicleRequest $request, Vehicle $vehicle): JsonResponse
    {
        $vehicle->update($request->validated());

        return response()->json($this->loaded($vehicle->id));
    }

    /**
     * Die Fahrzeugeinheit wurde ausgelesen (Massenspeicher des Fahrtenschreibers): Die nächste Frist ist das Datum plus 90 Tage.
     * Ohne Angabe gilt heute. Die Software liest den Fahrtenschreiber nicht selbst aus, sie merkt sich nur das Datum.
     */
    public function markTachographRead(Request $request, Vehicle $vehicle): JsonResponse
    {
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today']]);
        $readOn = Carbon::parse($data['date'] ?? now()->toDateString());

        $vehicle->update(['tachograph_read_due_date' => $readOn->copy()->addDays(Vehicle::TACHOGRAPH_READ_EVERY_DAYS)->toDateString()]);

        return response()->json($this->loaded($vehicle->id));
    }

    /** "Löschen" bedeutet Archivieren: Das Fahrzeug bleibt für spätere Aufträge und Belege erhalten. */
    public function destroy(Vehicle $vehicle): JsonResponse
    {
        $vehicle->delete();

        return response()->json(['message' => 'Fahrzeug archiviert.']);
    }

    public function restore(string $id): JsonResponse
    {
        $vehicle = Vehicle::onlyTrashed()->findOrFail($id);
        $vehicle->restore();

        return response()->json($this->loaded($vehicle->id));
    }

    /** Fahrzeug mit seinen Sperren */
    private function loaded(string $id): Vehicle
    {
        return Vehicle::withTrashed()->withBlockedToday()->with('blocks')->findOrFail($id);
    }

    /**
     * Alle aktiven Fahrzeuge als schlanke Auswahlliste (ohne Seiten), zum Beispiel für die Streckenplanung.
     * "has_dimensions": Maße und Gewicht sind gepflegt; sonst rechnet der Routing-Dienst ohne diese Grenzen.
     */
    public function choices(): JsonResponse
    {
        return response()->json(Vehicle::orderBy('fleet_number')->get()->map(fn (Vehicle $v) => [
            'id' => $v->id,
            'display_name' => $v->display_name,
            'model' => trim($v->manufacturer.' '.$v->model),
            'seats' => $v->seats,
            'type' => $v->type?->value,
            'has_dimensions' => $v->height_m !== null && $v->width_m !== null && $v->length_m !== null && $v->gross_weight_kg !== null,
        ])->values());
    }

    /** Auswahllisten für das Formular. */
    public function options(): JsonResponse
    {
        return response()->json([
            'types' => collect(VehicleType::cases())->map(fn ($t) => ['value' => $t->value, 'label' => $t->label()]),
            'equipment' => collect(VehicleEquipment::cases())->map(fn ($e) => ['value' => $e->value, 'label' => $e->label()]),
            'block_types' => collect(BlockType::cases())->map(fn ($t) => ['value' => $t->value, 'label' => $t === BlockType::Sonstige ? 'Sonstiges' : $t->label()]),
            'deadlines' => collect(Vehicle::DEADLINES)->map(fn ($label, $col) => ['field' => $col, 'label' => $label])->values(),
            'warn_days' => Vehicle::WARN_DAYS,
        ]);
    }
}
