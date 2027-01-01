<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Enums\TripOrderStatus;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\SentMail;
use App\Models\TripOrder;
use App\Models\TripOrderLeg;
use App\Services\RouteComparison;
use App\Services\SameBusTrips;
use App\Services\TripAttention;
use App\Services\TripAvailability;
use App\Services\TripBoard;
use App\Services\TripOrderBuilder;
use App\Services\TripOrderPdf;
use App\Services\TripOrderService;
use App\Services\TripReportService;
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
    public function __construct(private readonly TripOrderService $orders, private readonly TripOrderBuilder $builder, private readonly TripAttention $attention) {}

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
            ->with(['customer:id,customer_number,company_name,first_name,last_name,postal_code,city', 'vehicle', 'driver', 'driver2', 'legs', 'document'])
            ->leftJoin('customers as c', 'c.id', '=', 'trip_orders.customer_id');

        $role = $request->user()->role;
        $attention->select($query);
        if (($filters['status'] ?? null) === 'abgesagt') {
            $query->whereNotNull('trip_orders.cancelled_at');
        } elseif (($filters['status'] ?? null) === 'zu_erfassen') {
            // Die Fahrt ist vorbei (deutscher Tag), aber noch nicht erledigt
            $today = Carbon::today('Europe/Berlin')->toDateString();
            $query->where('trip_orders.status', '!=', TripOrderStatus::Erledigt->value)
                ->whereNull('trip_orders.cancelled_at')
                // Ohne Bus und Fahrer gibt es nichts zu erfassen (TripReportService::editable)
                ->where(fn ($w) => $w->where('trip_orders.external_company', '!=', '')
                    ->orWhere(fn ($c) => $c->whereNotNull('trip_orders.vehicle_id')->whereNotNull('trip_orders.driver_id')))
                // Abgerechnete regelmäßige Fahrten brauchen keine Rückerfassung mehr, die einer Reise nicht, sobald ihre Rechnung bezahlt ist
                ->where('trip_orders.billing_status', '!=', 'abgerechnet')
                ->tap(fn ($w) => $attention->withoutPaid($w))
                ->where(fn ($w) => $w->where(fn ($a) => $a->whereNotNull('trip_orders.date_to')->where('trip_orders.date_to', '<', $today))
                    ->orWhere(fn ($b) => $b->whereNull('trip_orders.date_to')->whereNotNull('trip_orders.date_from')->where('trip_orders.date_from', '<', $today)));
        } elseif (! empty($filters['status'])) {
            $query->where('trip_orders.status', $filters['status'])->whereNull('trip_orders.cancelled_at');
        }
        if (! empty($filters['journey_id'])) {
            $query->where('trip_orders.journey_id', $filters['journey_id']);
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
            'report_open' => ! $o->isRegular() && app(TripReportService::class)->editable($o),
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
            // Beginn und Ende des Einsatzes: Sind sie bekannt, zählt die Uhrzeit statt des ganzen Tages
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
            'except' => ['nullable', 'uuid'],
        ]);
        $moment = fn (string $key) => isset($data[$key]) ? Carbon::parse($data[$key])->utc() : null;
        $saved = isset($data['except']) ? TripOrder::find($data['except']) : null;
        $planned = (new TripOrder)->forceFill([
            'id' => $data['except'] ?? null, 'date_from' => $data['from'], 'date_to' => $data['to'] ?? $data['from'],
            'starts_at' => $moment('starts_at'), 'ends_at' => $moment('ends_at'),
            'journey_id' => $saved?->journey_id, 'vehicle_type' => $saved?->vehicle_type, 'bus_no' => $saved?->bus_no,
        ]);
        // Bleibt der Bus am Ziel, zählen alle Fahrten des Einsatzes
        $found = $availability->aroundStay($planned, $saved);
        foreach ($this->orders->deadlineNotes($planned->date_to) as $kind => $notes) {
            foreach ($notes as $id => $text) {
                $found[$kind][$id] = ($found[$kind][$id] ?? ['state' => 'deadline', 'text' => '']) + ['deadline' => $text];
            }
        }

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
    public function pdf(Request $request, TripOrder $tripOrder, TripOrderPdf $pdf): Response
    {
        $binary = $pdf->render($tripOrder);
        // Den Fahrer informiert die Disposition; ein Ausdruck der Buchhaltung ändert daran nichts, der Blick auf den Anhang im Versandfenster auch nicht
        if ($request->user()->role !== Role::Buchhaltung && ! $request->boolean('ansehen')) {
            $this->orders->printed($tripOrder);
        }
        AuditLog::record('pdf_created', $tripOrder, null, ['number' => $tripOrder->number, 'status' => $tripOrder->status->value]);

        return response($binary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.($tripOrder->number ?? 'Fahrtauftrag-Entwurf').'.pdf"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Disponieren: nur die übergebenen Felder ändern sich. */
    public function update(Request $request, TripOrder $tripOrder): JsonResponse
    {
        $data = $request->validate([
            // Regelmäßige Fahrten: Die Bezeichnung hält die Fahrten einer Serie und der Monatsrechnung zusammen
            'title' => $tripOrder->unit_price === null ? ['sometimes', 'required', 'string', 'max:150'] : ['prohibited'],
            'vehicle_id' => ['sometimes', 'nullable', 'uuid'],
            'external_company' => ['sometimes', 'nullable', 'string', 'max:150'],
            'external_plate' => ['sometimes', 'nullable', 'string', 'max:30'],
            'driver_id' => ['sometimes', 'nullable', 'uuid'],
            'driver2_id' => ['sometimes', 'nullable', 'uuid'],
            // Zeiten und Zustiege je Strecke. Fehlt eine Uhrzeit, bleibt der Auftrag „Zu planen“.
            'legs' => ['sometimes', 'array', 'max:30'],
            'legs.*.id' => ['required', 'uuid'],
            'legs.*.pickup_place' => ['sometimes', 'nullable', 'string', 'max:255'],
            'legs.*.return_place' => ['sometimes', 'nullable', 'string', 'max:255'],
            'legs.*.destination' => ['sometimes', 'nullable', 'string', 'max:255'],
            'legs.*.date_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'legs.*.date_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            ...collect(TripOrderLeg::MOMENTS)->mapWithKeys(fn (string $m) => ["legs.*.$m" => ['sometimes', 'nullable', 'date']])->all(),
            'legs.*.boardings' => ['sometimes', 'array', 'max:30'],
            'legs.*.boardings.*.kind' => ['nullable', 'in:zustieg,ausstieg'],
            'legs.*.boardings.*.place' => ['nullable', 'string', 'max:150'],
            'legs.*.boardings.*.time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'legs.*.boardings.*.passengers' => ['nullable', 'string', 'max:40'],
            // Personenzahl als Text: „20“ ebenso wie „ca. 20 Pers.“
            'passengers' => ['sometimes', 'nullable', 'string', 'max:40'],
            'depot_place' => ['sometimes', 'nullable', 'string', 'max:255'],
            'contact_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'contact_phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'driver_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'collective_only' => ['sometimes', 'boolean'],
            // Einteilung, die der Benutzer vor sich hatte: erkennt gleichzeitiges Einteilen
            'base' => ['sometimes', 'array:'.implode(',', TripOrderService::BASE)],
            'base.*' => ['nullable', 'string', 'max:150'],
            'base.starts_at' => ['nullable', 'date'],
            'base.ends_at' => ['nullable', 'date'],
        ], [
            'title.required' => 'Bitte eine Bezeichnung angeben.',
            'title.max' => 'Die Bezeichnung darf höchstens 150 Zeichen lang sein.',
            'title.prohibited' => 'Die Bezeichnung einer regelmäßigen Fahrt lässt sich hier nicht ändern.',
            'passengers.max' => 'Die Personenzahl darf höchstens 40 Zeichen lang sein.',
            'legs.*.pickup_place.max' => 'Der Bereitstellungsort darf höchstens 255 Zeichen lang sein.',
            'legs.*.return_place.max' => 'Der Ausstiegsort darf höchstens 255 Zeichen lang sein.',
            'depot_place.max' => 'Der Betriebshof darf höchstens 255 Zeichen lang sein.',
            'contact_name.max' => 'Der Ansprechpartner darf höchstens 150 Zeichen lang sein.',
            'contact_phone.max' => 'Die Telefonnummer darf höchstens 50 Zeichen lang sein.',
            'legs.*.destination.max' => 'Das Ziel darf höchstens 255 Zeichen lang sein.',
            'legs.*.boardings.max' => 'Es sind höchstens 30 Zu- und Ausstiege möglich.',
            'legs.*.boardings.*.time.regex' => 'Bitte die Uhrzeit des Zu- oder Ausstiegs als HH:MM angeben, zum Beispiel 06:30.',
            'legs.*.boardings.*.passengers.max' => 'Die Personenzahl eines Zu- oder Ausstiegs darf höchstens 40 Zeichen lang sein.',
        ]);
        $base = $data['base'] ?? null;
        unset($data['base']);
        foreach ($data['legs'] ?? [] as $i => $leg) {
            foreach (TripOrderLeg::MOMENTS as $field) {
                if (! empty($leg[$field])) {
                    $data['legs'][$i][$field] = Carbon::parse($leg[$field])->utc();
                }
            }
        }

        // Leere Fremdunternehmer-Felder zählen als nicht angegeben
        foreach (['external_company', 'external_plate'] as $field) {
            if (array_key_exists($field, $data) && blank($data[$field])) {
                $data[$field] = null;
            }
        }

        return response()->json($this->present($this->orders->assign($tripOrder, $data, $base), true));
    }

    /** Ausgeben: vergibt die Nummer. Admin und Disponent. */
    public function issue(TripOrder $tripOrder): JsonResponse
    {
        return response()->json($this->present($this->orders->issue($tripOrder), true));
    }

    /** Ausgabe zurücknehmen. Admin und Disponent. */
    public function revoke(TripOrder $tripOrder): JsonResponse
    {
        return response()->json($this->present($this->orders->revoke($tripOrder), true));
    }

    /** @return array<string, mixed> */
    private function present(TripOrder $order, bool $detail): array
    {
        $order->loadMissing(['customer', 'vehicle', 'driver', 'driver2', 'document', ...($detail ? ['legs.boardings'] : ['legs'])]);
        $out = $order->toArray();
        unset($out['document']);
        $out['status_label'] = $order->statusLabel();
        $out['voided'] = $order->isVoided() ? ['number' => $order->document->number, 'reason' => $order->document->cancel_reason] : null;
        $out['destination'] = $order->destinationText();
        $out['vehicle_type_label'] = $order->vehicle_type?->label();
        $out['legs'] = $order->legs->map(fn (TripOrderLeg $l) => $detail
            ? ['pickup_place' => $l->pickupText(), 'destination' => $l->destinationText(), 'labels' => $l->labels(), 'has_return' => $l->hasReturn(), 'agreed' => $l->isAgreed(), 'has_arrival' => $l->hasArrival(), 'has_return_arrival' => $l->hasReturnArrival(),
                'route_times' => (object) array_map(fn (array $t) => ['at' => $t['planned']->toIso8601String(), 'state' => $t['state']], app(RouteComparison::class)->legTimes($l))] + $l->toArray()
            : ['id' => $l->id, 'title' => $l->title, 'date_from' => $l->date_from?->toDateString()])->all();
        // Fahrtaufträge aus einem Auftrag tragen keinen Preis, das Feld gibt es nur bei regelmäßigen Fahrten
        if ($order->unit_price === null) {
            unset($out['unit_price']);
        }

        if ($detail) {
            $contact = $order->contact();
            $out['homeward'] = $order->homewardText();
            $out = ['depot_place' => $order->depotText(), 'contact_name' => $contact['name'], 'contact_phone' => $contact['phone']] + $out;
            unset($out['customer']['contacts']);
            $out['warnings'] = $this->orders->warnings($order);
            $out['missing_text'] = $order->status === TripOrderStatus::Entwurf ? $this->orders->missingText($order) : '';
            $out['next_step'] = $this->attention->next($order, request()->user()->role);
            $out['report_open'] = app(TripReportService::class)->editable($order);
            // Ausflug mit dem Bus der Hin- und Rückfahrt: dort wird erfasst und abgerechnet
            $out['main_order'] = $order->mainOrder()?->only(['id', 'number', 'title']);
            $out['stay'] = app(SameBusTrips::class)->summary($order);
            $out['siblings'] = $this->builder->siblings($order)->map(fn (TripOrder $o) => $o->only(['id', 'number', 'title']) + [
                'date_from' => $o->date_from?->toDateString(), 'status_label' => $o->status->label(), 'issued' => $o->isIssued(),
            ])->values()->all();
            $out['mails'] = SentMail::history($order);
            $out['document_number'] = $order->document?->number;
            $out['billing_document'] = $order->billingDocument?->only(['id', 'number']);
            $out += $this->attention->invoiceLink($order);
            unset($out['billing_document_id']);
        }

        return $out;
    }
}
