<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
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
 *  - eine Belegkette ohne Reise (`kind` document, ID = erster Beleg; die Kette folgt `source_id`).
 * Nichts davon ist gespeichert, alles wird aus Reisen, Belegen, Zahlungen und Fahrtaufträgen abgeleitet.
 */
class ProcessList
{
    public const PER_PAGE = 20;

    /** Belegketten ohne Reise: jeder Beleg mit dem ersten Beleg seiner Kette. */
    private const CHAINS = <<<'SQL'
        (WITH RECURSIVE chain (id, root_id) AS (
            SELECT id, id FROM documents WHERE source_id IS NULL AND journey_id IS NULL
            UNION ALL
            SELECT d.id, c.root_id FROM documents d JOIN chain c ON d.source_id = c.id WHERE d.journey_id IS NULL
        ) SELECT id, root_id FROM chain)
        SQL;

    private const CUSTOMER_COLUMNS = ['last_name', 'first_name', 'city', 'postal_code', 'customer_number', 'company_name', 'email'];

    public function __construct(private readonly PaymentService $payments) {}

    /**
     * @param  array{q?: ?string, view?: ?string, from?: ?string, to?: ?string, sort?: ?string, dir?: ?string}  $filter
     * @return array<string, mixed> Seite wie bei paginate(), dazu `other_matches` (Treffer der Suche in anderen Ansichten)
     */
    public function page(array $filter, int $page): array
    {
        $view = $filter['view'] ?? 'laufende';
        $q = trim((string) ($filter['q'] ?? ''));

        $query = $this->filtered($view, $filter);
        $total = (clone $query)->count();
        $other = $q !== '' && $view !== 'alle' ? max(0, $this->filtered('alle', $filter)->count() - $total) : 0;

        $this->order($query, $filter['sort'] ?? null, ($filter['dir'] ?? null) === 'desc' ? 'desc' : 'asc');
        $heads = $query->select('u.*')->forPage($page, self::PER_PAGE)->get();

        $result = new LengthAwarePaginator($this->rows($heads), $total, self::PER_PAGE, $page);

        return $result->toArray() + ['other_matches' => $other];
    }

    /** Alle Vorgänge der Ansicht, die zu Suche und Zeitraum passen (Tabelle `u`, Kunde als `c`). */
    private function filtered(string $view, array $filter): Builder
    {
        $journeys = Journey::query()->selectRaw("journeys.id, 'journey' as kind, journeys.customer_id, journeys.date_from, journeys.date_to, journeys.created_at");
        match ($view) {
            'laufende' => $journeys->running(),
            'abgeschlossen' => $journeys->completed(),
            'abgesagt' => $journeys->cancelled(),
            default => null,
        };
        $union = $journeys->toBase();

        // Abgesagt wird nur eine Reise; eine Belegkette ohne Reise kommt in dieser Ansicht nicht vor.
        if ($view !== 'abgesagt') {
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
            ->orWhereIn('u.id', fn ($s) => $s->select('m.root_id')->from(DB::raw(self::CHAINS.' as m'))
                ->join('documents as d', 'd.id', '=', 'm.id')->where($document))
            ->orWhereIn('u.id', fn ($s) => $s->select('js.journey_id')->from('trip_orders as t')
                ->join('journey_sections as js', 'js.id', '=', 't.journey_section_id')->where('t.number', 'like', $number));
    }

    /**
     * Je Belegkette ohne Reise eine Zeile. Kunde vom ersten Beleg, Fahrtdatum vom neuesten gültigen Beleg mit Datum.
     * `done`: wie bei der Reise (Journey::completionRule) vorbei, Rechnung festgeschrieben und keine Rechnung offen.
     */
    private function chainHeads(): Builder
    {
        $invoice = "d.type = '".DocumentType::Rechnung->value."' AND d.cancelled_by_id IS NULL";
        $final = "d.status = '".DocumentStatus::Festgeschrieben->value."'";

        $members = DB::table(DB::raw(self::CHAINS.' as m'))
            ->join('documents as d', 'd.id', '=', 'm.id')
            ->join('documents as r', 'r.id', '=', 'm.root_id')
            ->selectRaw("m.root_id, r.customer_id as root_customer, d.service_date_from, d.service_date_to, d.created_at,
                ROW_NUMBER() OVER (PARTITION BY m.root_id ORDER BY (d.service_date_from IS NULL), (d.cancelled_by_id IS NOT NULL),
                    (d.type = '".DocumentType::Gutschrift->value."'), d.created_at DESC, d.id DESC) as rn,
                CASE WHEN {$invoice} AND {$final} THEN 1 ELSE 0 END as billed,
                CASE WHEN {$invoice} AND (NOT ({$final}) OR ROUND(d.payable_total - COALESCE((SELECT SUM(CASE WHEN p.kind = 'eingang' THEN p.amount ELSE -p.amount END)
                    FROM document_payments p WHERE p.document_id = d.id AND p.cancelled_at IS NULL), 0), 2) <> 0) THEN 1 ELSE 0 END as unpaid");

        return DB::query()->fromSub($members, 'x')->groupBy('root_id')->selectRaw(
            "root_id as id, 'document' as kind, MAX(root_customer) as customer_id,
             MAX(CASE WHEN rn = 1 THEN service_date_from END) as date_from,
             MAX(CASE WHEN rn = 1 THEN COALESCE(service_date_to, service_date_from) END) as date_to,
             MIN(created_at) as created_at,
             CASE WHEN MAX(CASE WHEN rn = 1 THEN COALESCE(service_date_to, service_date_from) END) < ?
                   AND SUM(billed) > 0 AND SUM(unpaid) = 0 THEN 1 ELSE 0 END as done",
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

        $members = $rootIds === [] ? collect() : DB::table(DB::raw(self::CHAINS.' as m'))->whereIn('m.root_id', $rootIds)->pluck('m.root_id', 'm.id');
        $documents = Document::query()->whereIn('journey_id', $journeyIds)->orWhereIn('id', $members->keys())
            ->orderBy('created_at')->orderBy('id')->get();
        $paid = $this->payments->paidTotals($documents->pluck('id')->all());
        $settled = $this->payments->deductingInvoices($documents->toBase());
        $byProcess = $documents->groupBy(fn (Document $d) => $d->journey_id ?? $members[$d->id]);

        $sectionJourney = $journeys->flatMap(fn (Journey $j) => $j->sections)->pluck('journey_id', 'id');
        $orders = TripOrder::with(['vehicle', 'driver', 'driver2'])->whereIn('journey_section_id', $sectionJourney->keys())
            ->orderBy('date_from')->orderBy('bus_no')->orderBy('number')->get()
            ->groupBy(fn (TripOrder $o) => $sectionJourney[$o->journey_section_id]);

        $customers = Customer::withTrashed()->whereIn('id', $heads->pluck('customer_id')->filter())
            ->get(['id', 'customer_number', 'company_name', 'first_name', 'last_name', 'postal_code', 'city'])->keyBy('id');

        $chainDone = $rootIds === [] ? collect()
            : DB::query()->fromSub($this->chainHeads(), 'k')->whereIn('id', $rootIds)->where('done', 1)->pluck('id')->flip();

        return $heads->map(function (object $head) use ($journeys, $completed, $chainDone, $byProcess, $paid, $settled, $orders, $customers) {
            $journey = $journeys->get($head->id);
            $docs = $byProcess->get($head->id, collect());
            $state = match (true) {
                $journey?->isCancelled() === true => 'abgesagt',
                $completed->has($head->id), $chainDone->has($head->id) => 'abgeschlossen',
                default => 'laufend',
            };

            return [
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
                'documents' => $docs->map(fn (Document $d) => [
                    'id' => $d->id, 'type' => $d->type->value, 'number' => $d->number, 'status' => $d->status->value,
                    'cancelled' => $d->cancelled_by_id !== null, 'subject' => $d->subject,
                    'document_date' => $d->document_date?->toDateString(), 'gross_total' => $d->gross_total,
                    'payment' => $this->payments->summary($d, $paid[$d->id] ?? 0, $settled),
                ])->values()->all(),
                'trip_orders' => $orders->get($head->id, collect())->map(fn (TripOrder $o) => [
                    'id' => $o->id, 'number' => $o->number, 'status' => $o->status->value, 'cancelled' => $o->isCancelled(),
                    'date_from' => $o->date_from?->toDateString(), 'date_to' => $o->date_to?->toDateString(),
                    'vehicle' => $o->vehicle?->display_name, 'external_company' => $o->external_company,
                    'drivers' => array_values(array_filter([$o->driver?->display_name, $o->driver2?->display_name])),
                ])->values()->all(),
            ];
        })->all();
    }

    private function today(): string
    {
        return Carbon::today('Europe/Berlin')->toDateString();
    }
}
