<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Enums\TripOrderStatus;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\TripOrder;
use App\Services\TripAttention;
use App\Services\TripAvailability;
use App\Services\TripBoard;
use App\Services\TripDeployments;
use App\Services\TripOrderPdf;
use App\Services\TripOrderService;
use App\Support\NameSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Fahrtaufträge: Liste, Anzeige, Disponieren (Fahrzeug, Fahrer, Eckdaten) und Ausgeben. Angelegt werden sie nicht hier, sondern mit der
 * festgeschriebenen Auftragsbestätigung (TripOrderService); regelmäßige Fahrten ohne Reise legt der RegularTripController an. Nur diese
 * tragen einen Preis je Fahrt.
 */
class TripOrderController extends Controller
{
    public function __construct(private readonly TripOrderService $orders, private readonly TripDeployments $deployments) {}

    /** Die nächste Fahrt zuerst, dann Fahrten ohne Datum, dann vergangene. Die Fahrten einer Reise nach Fahrtbeginn. Die Suche trifft Strecke, Nummer, Fremdunternehmer und den Kunden am Wortanfang. */
    public function index(Request $request, TripAttention $attention): JsonResponse
    {
        $filters = $request->validate([
            // „abgesagt“ ist kein eigener Stand (siehe TripOrder::isCancelled), lässt sich aber wie einer filtern
            'status' => ['nullable', Rule::in([...array_column(TripOrderStatus::cases(), 'value'), 'abgesagt', 'zu_erfassen'])],
            // „laufend“: alles, was noch nicht erledigt ist; „zu_tun“: nur, wo die Rolle jetzt etwas tun muss
            'step' => ['nullable', Rule::in(['laufend', 'zu_tun', ...TripAttention::STEPS])],
            'journey_id' => ['nullable', 'uuid'],
            'vehicle_id' => ['nullable', 'uuid'],
            'driver_id' => ['nullable', 'uuid'],
        ]);

        $query = TripOrder::query()
            ->select('trip_orders.*')
            ->with(['customer:id,customer_number,company_name,first_name,last_name,postal_code,city', 'vehicle', 'driver', 'driver2', 'section:id,journey_id', 'boardings'])
            ->leftJoin('customers as c', 'c.id', '=', 'trip_orders.customer_id');

        $role = $request->user()->role;
        $attention->select($query);
        if (($filters['status'] ?? null) === 'abgesagt') {
            $query->whereNotNull('trip_orders.cancelled_at');
        } elseif (($filters['status'] ?? null) === 'zu_erfassen') {
            // Die Fahrt ist vorbei (deutscher Tag), aber noch nicht erledigt
            $today = Carbon::today('Europe/Berlin')->toDateString();
            $query->whereIn('trip_orders.status', [TripOrderStatus::Disponiert->value, TripOrderStatus::Ausgegeben->value])
                ->whereNull('trip_orders.cancelled_at')
                // Abgerechnete regelmäßige Fahrten brauchen keine Rückerfassung mehr
                ->where('trip_orders.billing_status', '!=', 'abgerechnet')
                ->where(fn ($w) => $w->where(fn ($a) => $a->whereNotNull('trip_orders.date_to')->where('trip_orders.date_to', '<', $today))
                    ->orWhere(fn ($b) => $b->whereNull('trip_orders.date_to')->whereNotNull('trip_orders.date_from')->where('trip_orders.date_from', '<', $today)));
        } elseif (! empty($filters['status'])) {
            $query->where('trip_orders.status', $filters['status'])->whereNull('trip_orders.cancelled_at');
        }
        if (! empty($filters['journey_id'])) {
            $query->whereIn('trip_orders.journey_section_id', fn ($q) => $q->select('id')->from('journey_sections')->where('journey_id', $filters['journey_id']));
        }
        if (! empty($filters['vehicle_id'])) {
            $query->where('trip_orders.vehicle_id', $filters['vehicle_id']);
        }
        if (! empty($filters['driver_id'])) {
            $query->where(fn ($w) => $w->where('trip_orders.driver_id', $filters['driver_id'])->orWhere('trip_orders.driver2_id', $filters['driver_id']));
        }

        if ($q = trim((string) $request->query('q'))) {
            NameSearch::apply($query, $q, ['last_name', 'first_name', 'city', 'postal_code', 'customer_number', 'company_name', 'email'], 'c', function ($w, string $token) {
                $w->orWhere('trip_orders.title', 'like', NameSearch::start($token))
                    ->orWhere('trip_orders.title', 'like', '% '.NameSearch::start($token))
                    ->orWhere('trip_orders.number', 'like', NameSearch::start($token))
                    ->orWhere('trip_orders.external_company', 'like', NameSearch::start($token));
            });
        }

        $extra = [];
        if (! empty($filters['step'])) {
            $todo = TripAttention::todoFor($role);
            if ($filters['step'] === 'zu_tun') {
                // Damit niemand eine Fahrt für verschwunden hält: wie viele laufende Fahrten diese Ansicht weglässt
                $rest = $query->clone();
                $attention->filter($rest, array_values(array_diff(TripAttention::STEPS, $todo)));
                $extra['waiting'] = $rest->count();
            }
            $attention->filter($query, match ($filters['step']) {
                'laufend' => TripAttention::STEPS,
                'zu_tun' => $todo,
                default => [$filters['step']],
            });
            // Wer sucht oder einen Schritt wählt, will die einzelnen Fahrten sehen
            if ($q === '' && in_array($filters['step'], ['laufend', 'zu_tun'], true)) {
                $extra['trips'] = $query->clone()->count();
                $attention->group($query);
            }
        }

        $today = Carbon::today('Europe/Berlin')->toDateString();
        $past = 'coalesce(trip_orders.date_to, trip_orders.date_from) < ?';
        if (empty($filters['journey_id'])) {
            if (! empty($filters['step'])) {
                // Auf welcher Seite die vergangenen, noch offenen Fahrten beginnen, damit sie hinter vielen kommenden nicht untergehen
                $pastRows = $query->clone()->whereRaw($past, [$today])->count();
                $extra['past_page'] = $pastRows > 0 ? intdiv($query->clone()->count() - $pastRows, 20) + 1 : null;
            }
            $query->orderByRaw("case when trip_orders.date_from is null then 1 when $past then 2 else 0 end", [$today]);
            if (empty($filters['step'])) {
                // Im ganzen Bestand die jüngste vergangene Fahrt zuerst, sonst stünden uralte vorn
                $query->orderByRaw("case when $past then trip_orders.date_from end desc", [$today]);
            }
        }
        $result = $query->orderByRaw('trip_orders.date_from IS NULL')->orderBy('trip_orders.date_from')
            ->orderBy('trip_orders.created_at')->orderBy('trip_orders.id')->paginate(20)->withQueryString();
        $result->getCollection()->transform(fn (TripOrder $o) => [
            'next_step' => $attention->describe($o, $o->step, $role),
            'period' => match (true) {
                $o->date_from === null => 'none',
                ($o->date_to ?? $o->date_from)->toDateString() < $today => 'past',
                default => 'upcoming',
            },
            'group' => $o->group_count > 1 ? ['count' => (int) $o->group_count, 'to' => $o->group_to] : null,
        ] + collect($this->present($o, false))->except(['step', 'group_count', 'group_to'])->all());

        return response()->json($result->toArray() + $extra);
    }

    /** Plantafel. Die Buchhaltung sieht nur die Busse: Fahrer und Abwesenheiten sind Personendaten (wie bei /drivers). */
    public function board(Request $request, TripBoard $board): JsonResponse
    {
        $data = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'days' => ['nullable', 'integer', 'min:1', 'max:31']]);

        return response()->json($board->build(
            Carbon::parse($data['from'])->startOfDay(), (int) ($data['days'] ?? 14), $request->user()->role !== Role::Buchhaltung,
        ));
    }

    /** Wer ist im Zeitraum einer Fahrt belegt oder abwesend? Für die Auswahl vor dem Speichern; nicht genannte sind frei. */
    public function availability(Request $request, TripAvailability $availability): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'departure_at' => ['nullable', 'date'],
            // Beginn und Ende des Einsatzes: Sind sie bekannt, zählt die Uhrzeit statt des ganzen Tages
            'depot_departure_at' => ['nullable', 'date'],
            'depot_return_at' => ['nullable', 'date'],
            'except' => ['nullable', 'uuid'],
            // Für wen eingeteilt wird (TripOrderService::assign): bei mehreren Strecken zählt der ganze Zeitraum mit den Standtagen
            'scope' => ['nullable', Rule::in(['leg', 'unit', 'chain'])],
        ]);
        $moment = fn (string $key) => isset($data[$key]) ? Carbon::parse($data[$key])->utc() : null;
        $planned = (new TripOrder)->forceFill([
            'id' => $data['except'] ?? null, 'date_from' => $data['from'], 'date_to' => $data['to'] ?? $data['from'],
            'departure_at' => $moment('departure_at'), 'depot_departure_at' => $moment('depot_departure_at'), 'depot_return_at' => $moment('depot_return_at'),
        ]);
        // Die Reise der Fahrt: Ihr eigener Bus ist zwischen Hinfahrt und Rückfahrt für sie frei
        $planned->journey_section_id = isset($data['except']) ? TripOrder::whereKey($data['except'])->value('journey_section_id') : null;
        $scope = $data['scope'] ?? 'leg';
        $own = [];
        if ($scope !== 'leg' && $planned->journey_section_id !== null && ($saved = TripOrder::find($data['except']))) {
            // Mit den Zeiten, die gerade im Formular stehen
            $legs = $this->deployments->{$scope}($saved)->reject(fn (TripOrder $t) => $t->id !== $saved->id && $this->deployments->isLocked($t))
                ->map(fn (TripOrder $t) => $t->id === $saved->id ? $planned : $t);
            $own = $legs->pluck('id')->all();
            $planned = $this->deployments->span($legs) ?? $planned;
        }
        $found = $availability->around($planned, $own);

        // Leere Listen sollen im JSON Objekte bleiben
        return response()->json(['vehicles' => (object) $found['vehicles'], 'drivers' => (object) $found['drivers']]);
    }

    public function show(TripOrder $tripOrder): JsonResponse
    {
        return response()->json($this->present($tripOrder, true));
    }

    /**
     * Fahrer-Fassung als PDF (ohne Preise, mit Erfassungsblatt), bei jedem Abruf frisch aus dem aktuellen Stand. Auch vor dem Ausgeben
     * abrufbar, dann mit dem Hinweis „noch nicht ausgegeben“. Jeder Abruf steht im Änderungsprotokoll.
     */
    public function pdf(TripOrder $tripOrder, TripOrderPdf $pdf): Response
    {
        $binary = $pdf->render($tripOrder);
        AuditLog::record('pdf_created', $tripOrder, null, ['number' => $tripOrder->number, 'status' => $tripOrder->status->value]);

        return response($binary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.($tripOrder->number ?? 'Fahrtauftrag-Entwurf').'.pdf"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Disponieren: nur die übergebenen Felder ändern sich. Nach dem Ausgeben ist für Fahrzeug, Fahrer und Termine eine Begründung nötig. */
    public function update(Request $request, TripOrder $tripOrder): JsonResponse
    {
        $labels = $tripOrder->labels();
        $data = $request->validate([
            // Regelmäßige Fahrten: Die Bezeichnung hält die Fahrten einer Serie und der Monatsrechnung zusammen
            'title' => $tripOrder->unit_price === null ? ['sometimes', 'required', 'string', 'max:150'] : ['prohibited'],
            'vehicle_id' => ['sometimes', 'nullable', 'uuid'],
            'external_company' => ['sometimes', 'nullable', 'string', 'max:150'],
            'external_plate' => ['sometimes', 'nullable', 'string', 'max:30'],
            'driver_id' => ['sometimes', 'nullable', 'uuid'],
            'driver2_id' => ['sometimes', 'nullable', 'uuid'],
            'date_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            // Pflicht, sobald das Formular sie schickt. Das Einteilen auf der Plantafel geht auch ohne: Dort fehlen sie im Auftrag nur noch.
            'depot_departure_at' => ['sometimes', 'required', 'date'],
            'depot_return_at' => ['sometimes', 'required', 'date'],
            'staging_at' => ['sometimes', 'nullable', 'date'],
            'departure_at' => ['sometimes', 'nullable', 'date'],
            // Personenzahl als Text: „20“ ebenso wie „ca. 20 Pers.“
            'passengers' => ['sometimes', 'nullable', 'string', 'max:40'],
            // Zustiegsstellen: weitere Orte unterwegs mit Uhrzeit und, wenn bekannt, der Personenzahl dort
            'boardings' => ['sometimes', 'array', 'max:30'],
            'boardings.*.kind' => ['nullable', 'in:zustieg,ausstieg'],
            'boardings.*.place' => ['nullable', 'string', 'max:150'],
            'boardings.*.time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'boardings.*.passengers' => ['nullable', 'string', 'max:40'],
            'driver_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'collective_only' => ['sometimes', 'boolean'],
            'reason' => ['nullable', 'string', 'max:255'],
            'scope' => ['sometimes', Rule::in(['leg', 'unit', 'chain'])],
            // Einteilung, die der Benutzer vor sich hatte: erkennt gleichzeitiges Einteilen
            'base' => ['sometimes', 'array:'.implode(',', TripOrderService::BASE)],
            'base.*' => ['nullable', 'string', 'max:150'],
            'base.depot_departure_at' => ['nullable', 'date'],
            'base.depot_return_at' => ['nullable', 'date'],
        ], [
            'title.required' => 'Bitte eine Bezeichnung angeben.',
            'title.max' => 'Die Bezeichnung darf höchstens 150 Zeichen lang sein.',
            'title.prohibited' => 'Die Bezeichnung einer regelmäßigen Fahrt lässt sich hier nicht ändern.',
            'passengers.max' => 'Die Personenzahl darf höchstens 40 Zeichen lang sein.',
            'depot_departure_at.required' => "Bitte Datum und Uhrzeit angeben: {$labels['start']}.",
            'depot_return_at.required' => "Bitte Datum und Uhrzeit angeben: {$labels['end']}.",
            'boardings.max' => 'Es sind höchstens 30 Zu- und Ausstiege möglich.',
            'boardings.*.time.regex' => 'Bitte die Uhrzeit des Zu- oder Ausstiegs als HH:MM angeben, zum Beispiel 06:30.',
            'boardings.*.passengers.max' => 'Die Personenzahl eines Zu- oder Ausstiegs darf höchstens 40 Zeichen lang sein.',
            'date_from.date_format' => 'Bitte das Datum als JJJJ-MM-TT angeben.',
            'date_to.date_format' => 'Bitte das Datum als JJJJ-MM-TT angeben.',
        ]);
        $reason = $data['reason'] ?? null;
        $base = $data['base'] ?? null;
        $scope = $data['scope'] ?? 'leg';
        unset($data['reason'], $data['base'], $data['scope']);
        foreach (['depot_departure_at', 'staging_at', 'departure_at', 'depot_return_at'] as $field) {
            if (! empty($data[$field])) {
                $data[$field] = Carbon::parse($data[$field])->utc();
            }
        }

        // Leere Fremdunternehmer-Felder zählen als nicht angegeben
        foreach (['external_company', 'external_plate'] as $field) {
            if (array_key_exists($field, $data) && blank($data[$field])) {
                $data[$field] = null;
            }
        }

        return response()->json($this->present($this->orders->assign($tripOrder, $data, $reason, $base, $scope), true));
    }

    /** Bleibt der Bus nach dieser Strecke am Ziel, oder fährt er bis zur nächsten nach Hause? Admin und Disponent. */
    public function stay(Request $request, TripOrder $tripOrder): JsonResponse
    {
        $data = $request->validate(['stays' => ['required', 'boolean']]);

        return response()->json($this->present($this->orders->setStay($tripOrder, (bool) $data['stays']), true));
    }

    /** Ausgeben: vergibt die Nummer. Admin und Disponent. */
    public function issue(TripOrder $tripOrder): JsonResponse
    {
        return response()->json($this->present($this->orders->issue($tripOrder), true));
    }

    /** Ausgabe zurücknehmen, nur mit Begründung. Admin und Disponent. */
    public function revoke(Request $request, TripOrder $tripOrder): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']], [
            'reason.required' => 'Bitte eine Begründung angeben.',
            'reason.max' => 'Die Begründung darf höchstens 255 Zeichen lang sein.',
        ]);

        return response()->json($this->present($this->orders->revoke($tripOrder, $data['reason']), true));
    }

    /** @return array<string, mixed> */
    private function present(TripOrder $order, bool $detail): array
    {
        $order->loadMissing(['customer', 'vehicle', 'driver', 'driver2', 'section', 'boardings']);
        $out = $order->toArray();
        $out['status_label'] = $order->isCancelled() ? 'Abgesagt' : $order->status->label();
        $out['vehicle_type_label'] = $order->vehicle_type?->label();
        $out['journey_id'] = $order->section?->journey_id;
        $out['labels'] = $order->labels();
        unset($out['section']);
        // Fahrtaufträge aus einem Auftrag tragen keinen Preis, das Feld gibt es nur bei regelmäßigen Fahrten
        if ($order->unit_price === null) {
            unset($out['unit_price']);
        }

        if ($detail) {
            $out['warnings'] = $this->orders->warnings($order);
            $out['line'] = $this->deployments->describe($this->deployments->line($order), $order);
            $out['document_number'] = $order->document?->number;
            $out['billing_document'] = $order->billingDocument?->only(['id', 'number']);
            unset($out['billing_document_id']);
        }

        return $out;
    }
}
