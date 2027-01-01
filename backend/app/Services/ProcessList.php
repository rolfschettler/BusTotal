<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\TripOrderStatus;
use App\Models\ContactNote;
use App\Models\Customer;
use App\Models\Document;
use App\Models\Journey;
use App\Models\TripOrder;
use App\Support\JourneySearchTerms;
use App\Support\NameSearch;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Vorgangsliste: eine Zeile je Fahrt mit allen Belegen und Fahrtaufträgen. Ein Vorgang ist
 *  - eine Reise (`kind` journey, mit allem, was zu ihr gehört), oder
 *  - eine Rechnung ohne Reise (`kind` document), etwa die Monatsrechnung über regelmäßige Fahrten, mit ihrem Storno.
 * Nichts davon ist gespeichert, alles wird aus Reisen, Belegen, Zahlungen und Fahrtaufträgen abgeleitet.
 */
class ProcessList
{
    public const PER_PAGE = 20;

    /** Rechnungen ohne Reise: jeder Beleg mit der Rechnung, zu der er gehört (der Storno mit seinem Original). */
    private const LOOSE = '(SELECT id, COALESCE(cancels_id, id) as root_id FROM documents WHERE journey_id IS NULL)';

    private const CUSTOMER_COLUMNS = ['last_name', 'first_name', 'city', 'postal_code', 'customer_number', 'company_name', 'email'];

    public function __construct(private readonly PaymentService $payments, private readonly TripAttention $trips) {}

    /**
     * @param  array{q?: ?string, view?: ?string, from?: ?string, to?: ?string, sort?: ?string, dir?: ?string}  $filter
     * @return array<string, mixed> Seite wie bei paginate(), dazu `other_matches` (Treffer der Suche in anderen Ansichten)
     */
    public function page(array $filter, int $page): array
    {
        $view = $filter['view'] ?? 'laufende';
        $q = trim((string) ($filter['q'] ?? ''));

        $query = $this->filtered($view, $filter);
        // „Zu tun“ und „Nachfassen“ sind Ausschnitte von attentionRows(); die Regel steht in ProcessAttention.
        if (in_array($view, ['zu_tun', 'nachfassen'], true)) {
            $ids = $this->attentionRows($filter)->filter(fn (array $r) => $view === 'zu_tun' ? $r['attention']['todo'] !== [] : $r['attention']['follow_up'] !== [])
                ->pluck('id')->all();
            $query = $this->filtered('alle', $filter);
            $ids === [] ? $query->whereRaw('1 = 0') : $query->whereIn('u.id', $ids);
            $view = 'laufende';
        }
        $total = (clone $query)->count();
        $other = $q !== '' && $view !== 'alle' ? max(0, $this->filtered('alle', $filter)->count() - $total) : 0;

        $this->order($query, $filter['sort'] ?? null, ($filter['dir'] ?? null) === 'desc' ? 'desc' : 'asc');
        $heads = $query->select('u.*')->forPage($page, self::PER_PAGE)->get();

        $result = new LengthAwarePaginator($this->rows($heads), $total, self::PER_PAGE, $page);

        return $result->toArray() + ['other_matches' => $other];
    }

    /**
     * Alle laufenden Vorgänge und die abgesagten Reisen mit Geld des Kunden, die zu Suche und Zeitraum passen, mit ihrer Zeile samt `attention` (zu tun, nachfassen).
     * In Stücken gelesen; für den Filter „Zu tun“ und „Nachfassen“ und die Arbeitsliste der Startseite.
     *
     * @param  array<string, mixed>  $filter
     * @return Collection<int, array<string, mixed>>
     */
    public function attentionRows(array $filter = []): Collection
    {
        $heads = $this->filtered('laufende', $filter)->select('u.*')->get()
            ->concat($this->filtered('rueckzahlung', $filter)->select('u.*')->get());

        return $heads->chunk(100)->flatMap(fn ($chunk) => $this->rows($chunk))->values();
    }

    /**
     * Die Zeilen zu bestimmten Reisen (Liste der Reisen), damit beide Listen denselben nächsten Schritt nennen.
     *
     * @param  Collection<int, Journey>  $journeys
     * @return Collection<string, array<string, mixed>> nach ID der Reise
     */
    public function forJourneys(Collection $journeys): Collection
    {
        $heads = $journeys->toBase()->map(fn (Journey $j) => (object) [
            'id' => $j->id, 'kind' => 'journey', 'customer_id' => $j->customer_id,
            'date_from' => $j->date_from?->toDateString(), 'date_to' => $j->date_to?->toDateString(),
        ]);

        return collect($this->rows($heads))->keyBy('id');
    }

    /** Alle Vorgänge der Ansicht, die zu Suche und Zeitraum passen (Tabelle `u`, Kunde als `c`). */
    private function filtered(string $view, array $filter): Builder
    {
        $journeys = Journey::query()->selectRaw("journeys.id, 'journey' as kind, journeys.customer_id, journeys.date_from, journeys.date_to, journeys.created_at");
        match ($view) {
            'laufende' => $journeys->running(),
            'abgeschlossen' => $journeys->completed(),
            'abgesagt' => $journeys->cancelled(),
            'rueckzahlung' => $journeys->refundable(),
            default => null,
        };
        $union = $journeys->toBase();

        // Abgesagt wird nur eine Reise; eine Rechnung ohne Reise kommt in dieser Ansicht nicht vor.
        if (! in_array($view, ['abgesagt', 'rueckzahlung'], true)) {
            $chains = DB::query()->fromSub($this->chainHeads(), 'k')->select('id', 'kind', 'customer_id', 'date_from', 'date_to', 'created_at');
            if ($view === 'laufende' || $view === 'abgeschlossen') {
                $chains->where('done', $view === 'abgeschlossen' ? 1 : 0);
            }
            $union->unionAll($chains);
        }

        $query = DB::query()->fromSub($union, 'u')->leftJoin('customers as c', 'c.id', '=', 'u.customer_id');

        if ($from = $filter['from'] ?? null) {
            $query->where('u.date_from', '>=', $from);
        }
        if ($to = $filter['to'] ?? null) {
            $query->where('u.date_from', '<=', $to);
        }

        $q = trim((string) ($filter['q'] ?? ''));
        if ($q !== '') {
            NameSearch::apply($query, $q, self::CUSTOMER_COLUMNS, 'c', fn ($w, string $token) => $this->matchProcess($w, $token));
        }

        return $query;
    }

    /**
     * Ein Suchwort trifft einen Vorgang auch über Fahrtziel (Titel und Orte), Betreff oder Nummer eines Belegs oder Fahrtauftrags.
     * Die ODER-Bedingungen liefern IDs; Reise- und Beleg-IDs sind eindeutig und kommen sich nicht in die Quere.
     */
    private function matchProcess($w, string $token): void
    {
        $words = JourneySearchTerms::words($token);
        if ($words !== []) {
            // Ein Begriff aus mehreren Teilen („Garmisch-Partenkirchen“) muss mit allen Teilen treffen.
            $w->orWhere(function ($all) use ($words) {
                foreach ($words as $word) {
                    $all->whereIn('u.id', fn ($s) => $s->select('journey_id')->from('journey_search_terms')->where('term', 'like', NameSearch::start($word)));
                }
            });
        }

        $number = preg_match('/\d/', $token) ? NameSearch::anywhere($token) : NameSearch::start($token);
        $document = fn ($d) => $d->where('d.number', 'like', $number)
            ->orWhere('d.subject', 'like', NameSearch::start($token))
            ->orWhere('d.subject', 'like', '% '.NameSearch::start($token));

        $w->orWhereIn('u.id', fn ($s) => $s->select('d.journey_id')->from('documents as d')->whereNotNull('d.journey_id')->where($document))
            ->orWhereIn('u.id', fn ($s) => $s->select('m.root_id')->from(DB::raw(self::LOOSE.' as m'))
                ->join('documents as d', 'd.id', '=', 'm.id')->where($document))
            ->orWhereIn('u.id', fn ($s) => $s->select('t.journey_id')->from('trip_orders as t')->whereNotNull('t.journey_id')->where('t.number', 'like', $number));
    }

    /**
     * Je Rechnung ohne Reise eine Zeile. `done`: wie bei der Reise (Journey::completionRule) vorbei, festgeschrieben und bezahlt.
     * Eine stornierte Rechnung ist erledigt, sobald kein Geld des Kunden mehr darauf liegt, auch vor dem Ende ihres Zeitraums.
     */
    private function chainHeads(): Builder
    {
        $invoice = "d.type = '".DocumentType::Rechnung->value."' AND d.cancelled_by_id IS NULL";
        $final = "d.status = '".DocumentStatus::Festgeschrieben->value."'";

        $voided = "d.type = '".DocumentType::Rechnung->value."' AND d.cancelled_by_id IS NOT NULL";
        $paid = "COALESCE((SELECT SUM(CASE WHEN p.kind = 'eingang' THEN p.amount ELSE -p.amount END)
                    FROM document_payments p WHERE p.document_id = d.id AND p.cancelled_at IS NULL), 0)";

        $members = DB::table(DB::raw(self::LOOSE.' as m'))
            ->join('documents as d', 'd.id', '=', 'm.id')
            ->join('documents as r', 'r.id', '=', 'm.root_id')
            ->selectRaw("m.root_id, r.customer_id as root_customer, d.service_date_from, d.service_date_to, d.created_at,
                ROW_NUMBER() OVER (PARTITION BY m.root_id ORDER BY (d.service_date_from IS NULL), (d.cancelled_by_id IS NOT NULL),
                    (d.type = '".DocumentType::Gutschrift->value."'), d.created_at DESC, d.id DESC) as rn,
                CASE WHEN {$invoice} AND {$final} THEN 1 ELSE 0 END as billed,
                CASE WHEN {$invoice} AND (NOT ({$final}) OR ROUND(d.payable_total - {$paid}, 2) <> 0) THEN 1
                    WHEN {$voided} AND ROUND({$paid}, 2) <> 0 THEN 1 ELSE 0 END as unpaid,
                CASE WHEN {$voided} THEN 1 ELSE 0 END as voided");

        return DB::query()->fromSub($members, 'x')->groupBy('root_id')->selectRaw(
            "root_id as id, 'document' as kind, MAX(root_customer) as customer_id,
             MAX(CASE WHEN rn = 1 THEN service_date_from END) as date_from,
             MAX(CASE WHEN rn = 1 THEN COALESCE(service_date_to, service_date_from) END) as date_to,
             MIN(created_at) as created_at,
             CASE WHEN SUM(unpaid) = 0 AND (SUM(voided) > 0
                   OR (SUM(billed) > 0 AND MAX(CASE WHEN rn = 1 THEN COALESCE(service_date_to, service_date_from) END) < ?)) THEN 1 ELSE 0 END as done",
            [$this->today()],
        );
    }

    /**
     * Vorgabe: nächste Abfahrt zuerst (laufende und kommende Fahrten von heute an), dann Vorgänge ohne Datum, dann vergangene
     * Fahrten, die jüngste zuerst. Sonst nach Abfahrt oder Kunde. Der Gleichstand ist immer eindeutig (stabiles Blättern).
     */
    private function order(Builder $query, ?string $sort, string $dir): void
    {
        if ($sort === 'departure') {
            $query->orderByRaw('u.date_from IS NULL')->orderBy('u.date_from', $dir);
        } elseif ($sort === 'customer') {
            $name = "COALESCE(NULLIF(c.last_name, ''), NULLIF(c.company_name, ''), c.customer_number)";
            $query->orderByRaw('c.id IS NULL')->orderByRaw("{$name} {$dir}")->orderBy('c.id')->orderBy('u.date_from');
        } else {
            $today = $this->today();
            $query->orderByRaw('CASE WHEN u.date_from IS NULL THEN 1 WHEN COALESCE(u.date_to, u.date_from) >= ? THEN 0 ELSE 2 END', [$today])
                ->orderByRaw('CASE WHEN COALESCE(u.date_to, u.date_from) >= ? THEN u.date_from END', [$today])
                ->orderByDesc('u.date_from');
        }

        $query->orderByDesc('u.created_at')->orderByDesc('u.id');
    }

    /**
     * Die Zeilen einer Seite mit allem, was die Oberfläche zeigt. Je Tabelle eine Abfrage für die ganze Seite.
     *
     * @param  Collection<int, object>  $heads
     * @return list<array<string, mixed>>
     */
    private function rows(Collection $heads): array
    {
        $journeyIds = $heads->where('kind', 'journey')->pluck('id')->all();
        $rootIds = $heads->where('kind', 'document')->pluck('id')->all();

        $journeys = Journey::with('sections')->whereIn('id', $journeyIds)->get()->keyBy('id');
        $completed = Journey::query()->completed()->whereIn('journeys.id', $journeyIds)->pluck('journeys.id')->flip();

        $members = $rootIds === [] ? collect() : DB::table(DB::raw(self::LOOSE.' as m'))->whereIn('m.root_id', $rootIds)->pluck('m.root_id', 'm.id');
        $documents = Document::query()->whereIn('journey_id', $journeyIds)->orWhereIn('id', $members->keys())
            ->orderBy('created_at')->orderBy('id')->get();
        $paid = $this->payments->paidTotals($documents->pluck('id')->all());
        $settled = $this->payments->deductingInvoices($documents->toBase());
        // Letzter Kontakt je Angebot (Reaktion des Kunden, Wiedervorlage)
        $contacts = ContactNote::whereIn('document_id', $documents->where('type', DocumentType::Angebot)->pluck('id'))
            ->orderBy('contacted_on')->orderBy('created_at')->orderBy('id')->get()->keyBy('document_id');
        $byProcess = $documents->groupBy(fn (Document $d) => $d->journey_id ?? $members[$d->id]);

        $orders = TripOrder::query()->select('trip_orders.*')->tap(fn ($q) => $this->trips->select($q))
            ->with(['vehicle', 'driver', 'driver2', 'legs'])->notVoided()->whereIn('journey_id', $journeyIds)
            ->orderBy('date_from')->orderBy('bus_no')->orderBy('number')->get()->groupBy('journey_id');

        $customers = Customer::withTrashed()->whereIn('id', $heads->pluck('customer_id')->filter())
            ->get(['id', 'customer_number', 'company_name', 'first_name', 'last_name', 'postal_code', 'city'])->keyBy('id');

        $chainDone = $rootIds === [] ? collect()
            : DB::query()->fromSub($this->chainHeads(), 'k')->whereIn('id', $rootIds)->where('done', 1)->pluck('id')->flip();

        return $heads->map(function (object $head) use ($journeys, $completed, $chainDone, $byProcess, $paid, $settled, $orders, $customers, $contacts) {
            $journey = $journeys->get($head->id);
            $docs = $byProcess->get($head->id, collect());
            $state = match (true) {
                $journey?->isCancelled() === true => 'abgesagt',
                $completed->has($head->id), $chainDone->has($head->id) => 'abgeschlossen',
                default => 'laufend',
            };

            $row = [
                'id' => $head->id,
                'kind' => $head->kind,
                // Ohne Reise nennt der neueste Beleg die Fahrt; der Storno trägt nur „Storno zu …“ und zählt nicht.
                'title' => $journey?->title ?? $docs->reverse()
                    ->first(fn (Document $d) => $d->type !== DocumentType::Gutschrift && filled($d->subject))?->subject,
                'state' => $state,
                'date_from' => $head->date_from ? substr($head->date_from, 0, 10) : null,
                'date_to' => $head->date_to ? substr($head->date_to, 0, 10) : null,
                'customer' => $customers->get($head->customer_id),
                // Alle Orte der Strecken, damit die Oberfläche einen Suchtreffer zeigen kann, der nicht im Titel steht
                'places' => $journey ? $journey->sections
                    ->flatMap(fn ($s) => [(string) $s->title, ...array_column($s->tour_data['stops'] ?? [], 'label')])
                    ->filter()->unique()->values()->all() : [],
                'sections_count' => $journey?->sections->count() ?? 0,
                // Eine einzelne Fahrt bekommt nie eine weitere Strecke
                'single_trip' => (bool) $journey?->sections->contains(fn ($s) => $s->pricing !== null && $s->ride_id === null),
                'documents' => $docs->map(fn (Document $d) => [
                    'id' => $d->id, 'type' => $d->type->value, 'number' => $d->number, 'status' => $d->status->value,
                    'cancelled' => $d->isVoid(), 'replaced' => $d->isReplaced(), 'subject' => $d->subject,
                    'document_date' => $d->document_date?->toDateString(), 'gross_total' => $d->gross_total,
                    'due_date' => $d->due_date?->toDateString(), 'sent_at' => $d->sent_at?->toIso8601String(),
                    'payment' => $this->payments->summary($d, $paid[$d->id] ?? 0, $settled),
                    'contact' => ($n = $contacts->get($d->id)) ? [
                        'result' => $n->result, 'contacted_on' => $n->contacted_on->toDateString(), 'follow_up_on' => $n->follow_up_on?->toDateString(),
                    ] : null,
                ])->values()->all(),
                'trip_orders' => $orders->get($head->id, collect())->map(fn (TripOrder $o) => [
                    'id' => $o->id, 'number' => $o->number, 'status' => $o->status->value, 'cancelled' => $o->isCancelled(),
                    // Derselbe Schritt wie in der Liste der Fahrtaufträge, ohne Grund (kann eine Abwesenheit nennen)
                    'step' => $o->step,
                    'date_from' => $o->date_from?->toDateString(), 'date_to' => $o->date_to?->toDateString(),
                    'vehicle' => $o->vehicle?->display_name, 'external_company' => $o->external_company,
                    'drivers' => array_values(array_filter([$o->driver?->display_name, $o->driver2?->display_name])),
                    // Was im Fahrtauftrag noch einzutragen ist, damit der nächste Schritt es beim Namen nennt
                    'missing' => $o->status === TripOrderStatus::Entwurf ? $o->missingNames() : [],
                ])->values()->all(),
            ];

            return $row + ['attention' => ProcessAttention::of($row, $this->today())];
        })->all();
    }

    private function today(): string
    {
        return Carbon::today('Europe/Berlin')->toDateString();
    }
}
