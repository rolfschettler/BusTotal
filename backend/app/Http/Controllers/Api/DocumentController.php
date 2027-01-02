<?php

namespace App\Http\Controllers\Api;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\DocumentRequest;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Journey;
use App\Models\SentMail;
use App\Services\AdvanceService;
use App\Services\DocumentArchive;
use App\Services\DocumentPdf;
use App\Services\DocumentService;
use App\Services\EInvoiceService;
use App\Services\JourneyService;
use App\Services\Mail\DocumentMail;
use App\Services\PaymentService;
use App\Services\RegularTripService;
use App\Services\TaxHints;
use App\Services\TripBillingService;
use App\Support\NameSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DocumentController extends Controller
{
    /**
     * Sortierbare Spalten der Liste: Die Anfrage wählt nur einen Eintrag aus dieser festen Liste, nie einen Spaltennamen
     * (siehe docs/ClaudeCodePatterns/TableViewPattern.md). `date` ist Sonderfall, siehe orderByColumn().
     */
    private const SORTS = [
        'number' => 'documents.number',
        // Reihenfolge des Geschäftsgangs statt Alphabet: Angebot → Auftragsbestätigung → Anzahlung → Rechnung → Gutschrift
        'type' => "FIELD(documents.type, 'angebot', 'auftragsbestaetigung', 'anzahlung', 'rechnung', 'gutschrift')",
        'customer' => "COALESCE(NULLIF(c.last_name, ''), NULLIF(c.company_name, ''), c.customer_number)",
        'date' => 'documents.document_date',
        'gross' => 'documents.gross_total',
        'status' => 'documents.status',
    ];

    public function __construct(
        private readonly DocumentService $documents,
        private readonly TaxHints $hints,
        private readonly PaymentService $payments,
    ) {}

    /**
     * Angaben, die nicht in der Tabelle stehen, an die Antwort hängen: Hinweise zum Steuersatz (`warnings`, nur Warnungen,
     * siehe TaxHints) und den Zahlstand (`payment`, null bei Belegen ohne Zahlungen). Beides wird nie gespeichert.
     * JEDE Antwort mit einem einzelnen Beleg geht hier durch: Die Oberfläche übernimmt die Antwort als neuen Stand des Belegs
     * und blendet danach z. B. den Abschnitt „Zahlungen“ ein. Fehlte `payment` nach dem Festschreiben, erschiene er erst nach F5.
     */
    private function withHints(Document $document): Document
    {
        $document->loadMissing('lines');
        // Rechnungsentwurf: was vor dem Festschreiben zu den Anzahlungen noch zu klären ist
        if ($document->type === DocumentType::Rechnung && $document->isDraft()) {
            $advances = app(AdvanceService::class);
            $document->setAttribute('advance_check', ['open' => $advances->open($document), 'refunds' => $advances->refundsOpen($document)]);
            // … und was aus der Rückerfassung noch dazugehört (null ohne Fahrtaufträge)
            $document->setAttribute('trip_check', app(TripBillingService::class)->check($document));
            // Monatsrechnung: Zahl der Fahrten in der Anlage
            $document->setAttribute('regular_trips', app(RegularTripService::class)->count($document));
        }
        // Beleg von Hand: Bereitstellungsort und Ziel werden hier eingetragen, sonst null
        $section = $this->documents->byHandSection($document);
        $bus = $section?->isFixedPrice() ? $section->vehicles()[0] : null;
        $document->setAttribute('by_hand', $section === null ? null : $section->only(['pickup_place', 'destination']) + ($bus ? [
            // Fahrt mit Festpreis: Auch der Rest der Vereinbarung lässt sich im Entwurf ändern
            'one_way' => (bool) $section->one_way, 'abroad' => $section->abroad, 'vehicle_type' => $bus['type'], 'vehicle_type_label' => $bus['label'], 'buses' => $bus['count'],
        ] : []));
        $document->setAttribute('fixed_price', ($mode = $this->documents->agreedPriceMode($document)) === 'fest');
        // Nach Strecke: Abgerechnet wird nach gefahrenen Kilometern, das lässt sich nicht umstellen
        $document->setAttribute('by_route', $mode === 'km');
        // Reise aus einzelnen Fahrten: Preise und Tage gehören zu ihren Fahrten
        $document->setAttribute('collection', $document->journey_id !== null && Journey::find($document->journey_id)?->isCollection());
        $document->setAttribute('mixed_prices', $document->mixesPrices());
        $document->setAttribute('payment', $this->payments->summary($document));
        $document->setAttribute('journey', app(JourneyService::class)->summary($document));
        $document->setAttribute('existing_followups', $this->documents->existingFollowUps($document));
        $document->setAttribute('replaced_by', $document->replaced_by_id ? $document->replacedBy()->first(['id', 'number']) : null);

        $document->setAttribute('sent_by_name', $document->sent_at ? $document->sentBy()->value('name') : null);
        $document->setAttribute('mails', SentMail::history($document));
        $document->setAttribute('mail_format', app(DocumentMail::class)->problem($document) === null ? app(DocumentMail::class)->format($document) : null);
        $document->setAttribute('restarts', $document->restarts()->first(['id', 'number']));

        // Nach dem Festschreiben lässt sich nichts mehr ändern: Dann gibt es auch nichts mehr zu prüfen
        return $document->setAttribute('warnings', $document->isDraft() ? $this->hints->forDocument($document) : []);
    }

    /** Liste mit Filter nach Art, Status und Kunde, Suche nach Nummer und Kunde, Seiten à 20. */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::enum(DocumentType::class)],
            'status' => ['nullable', Rule::enum(DocumentStatus::class)],
            'customer_id' => ['nullable', 'uuid'],
            'locate' => ['nullable', 'uuid'],
            'sort' => ['nullable', Rule::in(array_keys(self::SORTS))],
            'dir' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);

        $query = Document::query()
            ->with(['customer:id,customer_number,company_name,first_name,last_name,street,postal_code,city', 'source:id,type,number'])
            ->select('documents.*')
            ->leftJoin('customers as c', 'c.id', '=', 'documents.customer_id');

        foreach (['type', 'status', 'customer_id'] as $filter) {
            if ($value = $request->query($filter)) {
                $query->where('documents.'.$filter, $value);
            }
        }

        if ($q = trim((string) $request->query('q'))) {
            // Kundensuche am Wortanfang über den schon verbundenen Kunden `c` (kein Unterabfrage-Umweg), siehe NameSearch:
            // „Muster“, „Max Hamburg“, „Mustermann,Max“. Dazu je Wort: Belegnummer und Betreff. Ein Wort mit Ziffer trifft die
            // Nummer auch mittendrin („00010“), sonst nur am Anfang („RE“); der Betreff trifft am Wortanfang.
            // Belege des Kunden, der inzwischen archiviert ist, bleiben auffindbar.
            NameSearch::apply($query, $q, ['last_name', 'first_name', 'city', 'postal_code', 'customer_number', 'company_name', 'email'], 'c', function ($w, string $token) {
                $w->orWhere('documents.number', 'like', preg_match('/\d/', $token) ? NameSearch::anywhere($token) : NameSearch::start($token))
                    ->orWhere('documents.subject', 'like', NameSearch::start($token))
                    ->orWhere('documents.subject', 'like', '% '.NameSearch::start($token));
            });
        }

        $this->orderByColumn($query, $request->query('sort') ?: 'date', $request->query('dir') === 'asc' ? 'asc' : 'desc');

        // locate: die Seite, auf der dieser Beleg bei der gewählten Suche, Filterung und Sortierung steht (Rücksprung aus einem
        // Beleg). Steht er nicht in der Liste, gilt die angefragte Seite.
        $page = max(1, (int) $request->query('page', 1));
        if ($locate = $request->query('locate')) {
            $position = (clone $query)->select('documents.id')->pluck('id')->search($locate);
            if ($position !== false) {
                $page = intdiv($position, 20) + 1;
            }
        }

        $result = $query->paginate(20, ['*'], 'page', $page)->withQueryString();

        // Zahlstand je Zeile (Rechnungen und Anzahlungen): die Summen für die ganze Seite mit EINER Abfrage holen.
        $totals = $this->payments->paidTotals($result->getCollection()->pluck('id')->all());
        $settled = $this->payments->deductingInvoices($result->getCollection()->toBase());
        $result->getCollection()->each(fn (Document $d) => $d->setAttribute('payment', $this->payments->summary($d, $totals[$d->id] ?? 0, $settled)));

        return response()->json($result);
    }

    /**
     * Aufträge eines Kunden ohne festgeschriebene Rechnung, für den Hinweis unter „Neuer Beleg“: Die Rechnung dazu entsteht aus dem
     * Auftrag, nur so wird eine Anzahlung abgezogen. Abgesagte Reisen bleiben außen vor.
     */
    public function openOrders(Request $request): JsonResponse
    {
        $data = $request->validate(['customer_id' => ['required', 'uuid']]);
        $invoices = fn () => Document::query()->where('type', DocumentType::Rechnung)->valid()->whereNotNull('journey_id');

        $orders = Document::query()
            ->where('customer_id', $data['customer_id'])
            ->where('type', DocumentType::Auftragsbestaetigung)
            ->where('status', DocumentStatus::Festgeschrieben)
            ->valid()
            ->whereNotIn('journey_id', $invoices()->where('status', DocumentStatus::Festgeschrieben)->select('journey_id'))
            ->whereNotIn('journey_id', Journey::query()->whereNotNull('cancelled_on')->select('id'))
            ->orderByDesc('service_date_from')->orderByDesc('id')
            ->limit(5)
            ->get();
        $drafts = $invoices()->whereIn('journey_id', $orders->pluck('journey_id'))->pluck('id', 'journey_id');

        return response()->json($orders->map(fn (Document $d) => [
            'id' => $d->id, 'number' => $d->number, 'subject' => $d->subject,
            'service_date_from' => $d->service_date_from?->toDateString(), 'gross_total' => $d->gross_total,
            'invoice_draft_id' => $drafts[$d->journey_id] ?? null,
        ])->values());
    }

    /**
     * Standard: Datum, neueste zuerst. Leere Werte stehen am Ende, nur beim Datum nicht: Ein Entwurf hat noch kein Datum
     * und gilt als der neueste Beleg (steht bei „absteigend“ oben, bei „aufsteigend“ unten). Bei Gleichstand entscheiden
     * Anlegezeit und ID, sonst könnte ein Beleg beim Blättern doppelt erscheinen oder fehlen.
     */
    private function orderByColumn($query, string $sort, string $dir): void
    {
        $expression = self::SORTS[$sort];

        if ($sort === 'date') {
            $query->orderByRaw('documents.document_date IS NULL '.($dir === 'desc' ? 'DESC' : 'ASC'));
        } else {
            $query->orderByRaw("({$expression}) IS NULL");
        }

        $query->orderByRaw("{$expression} {$dir}")
            ->orderByDesc('documents.created_at')
            ->orderByDesc('documents.id');
    }

    public function show(Document $document): JsonResponse
    {
        // Seit dem letzten Speichern können Anzahlungen eingegangen sein: Ein Entwurf zeigt immer den heutigen Stand.
        $this->documents->refreshDeductions($document);

        return response()->json($this->withHints($document->load(['lines', 'customer', 'source:id,type,number', 'cancelledBy:id,number'])));
    }

    public function store(DocumentRequest $request): JsonResponse
    {
        $data = $request->validated();
        $document = $this->documents->createDraft(DocumentType::from($data['type']), $data, $data['lines']);

        return response()->json($this->withHints($document), 201);
    }

    public function update(DocumentRequest $request, Document $document): JsonResponse
    {
        $data = $request->validated();

        return response()->json($this->withHints($this->documents->updateDraft($document, $data, $data['lines'])));
    }

    public function destroy(Document $document): JsonResponse
    {
        $this->documents->deleteDraft($document);

        return response()->json(['message' => 'Entwurf gelöscht.']);
    }

    /** Festschreiben: vergibt die Nummer und sperrt den Beleg. Der Disponent darf Angebot und Auftragsbestätigung, Rechnungen nicht. */
    public function finalize(Request $request, Document $document): JsonResponse
    {
        abort_if($document->type->isInvoice() && $request->user()->role === Role::Disponent, 403, 'Rechnungen schreibt nur die Buchhaltung oder der Administrator fest.');
        // Antworten „Nur den bezahlten Betrag abziehen“ (Anzahlung) und „Ohne diese Angaben festschreiben“ (Rückerfassung)
        $data = $request->validate(['accept_partial_advance' => ['nullable', 'boolean'], 'without_trip_values' => ['nullable', 'boolean']]);
        $document = $this->documents->finalize($document, (bool) ($data['accept_partial_advance'] ?? false), (bool) ($data['without_trip_values'] ?? false));

        return response()->json($this->withHints($document->load(['lines', 'customer'])));
    }

    /** Häkchen „an den Kunden verschickt“ setzen oder wegnehmen (Post, persönlich; der Versand per E-Mail setzt es selbst). Datum und Benutzer trägt der Server ein. */
    public function sent(Request $request, Document $document): JsonResponse
    {
        $sent = (bool) $request->validate(['sent' => ['required', 'boolean']])['sent'];
        if ($document->isDraft()) {
            throw ValidationException::withMessages(['sent' => 'Verschickt werden kann nur ein festgeschriebener Beleg.']);
        }
        // Schon so eingetragen (zweiter Klick, zweiter Arbeitsplatz): Das erste Datum bleibt
        if ($sent !== ($document->sent_at !== null)) {
            $document->forceFill(['sent_at' => $sent ? now() : null, 'sent_by' => $sent ? $request->user()->id : null])->save();
            AuditLog::record($sent ? 'document_sent' : 'document_sent_undone', $document, null, ['number' => $document->number]);
        }

        return $this->show($document->fresh());
    }

    /** Einen Vorschlag aus der Rückerfassung in den Rechnungsentwurf übernehmen. */
    public function takeTripLine(Request $request, Document $document): JsonResponse
    {
        $data = $request->validate([
            'ref' => ['required', 'string', 'max:80'],
            // Bruttobetrag, wenn in der Rückerfassung keiner steht
            'price' => ['nullable', 'numeric', 'gt:0', 'max:9999999'],
            // Kilometer im Ausland beim Aufteilen
            'km' => ['nullable', 'numeric', 'gt:0', 'max:999999'],
        ]);
        $this->documents->takeTripLine($document, $data['ref'], isset($data['price']) ? (string) $data['price'] : null, isset($data['km']) ? (string) $data['km'] : null);

        return $this->show($document->fresh());
    }

    /** Stornieren: erzeugt die Stornorechnung und gibt sie zurück. */
    public function cancel(Document $document): JsonResponse
    {
        return response()->json($this->withHints($this->documents->cancel($document)), 201);
    }

    /** „Stornieren und neu“: Auftrag und Fahrtaufträge stornieren, zurück kommt der neue Entwurf */
    public function restart(Request $request, Document $document): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']], [
            'reason.required' => 'Bitte einen Grund angeben.', 'reason.max' => 'Der Grund darf höchstens 255 Zeichen lang sein.',
        ]);

        return response()->json($this->withHints($this->documents->restart($document, $data['reason'])), 201);
    }

    /** Folgebeleg als Entwurf (Angebot → Auftragsbestätigung → Rechnung). */
    public function convert(Request $request, Document $document): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::enum(DocumentType::class)],
            // Nur für die Anzahlungsrechnung: Anteil am Auftrag in Prozent (Vorbelegung 30).
            'percent' => ['nullable', 'numeric', 'gt:0', 'max:100'],
        ]);

        return response()->json($this->withHints($this->documents->convert(
            $document,
            DocumentType::from($data['type']),
            isset($data['percent']) ? (float) $data['percent'] : null,
        )), 201);
    }

    /**
     * PDF des Belegs. Ein Entwurf wird frisch erzeugt und trägt den Hinweis „ENTWURF“. Ein festgeschriebener Beleg
     * liefert das beim Festschreiben abgelegte Archiv-PDF unverändert (nach Prüfsumme), nie ein neu erzeugtes.
     * Der Abruf steht im Änderungsprotokoll.
     */
    public function pdf(Document $document, DocumentPdf $pdf, DocumentArchive $archive): Response|JsonResponse
    {
        if ($document->isDraft()) {
            $binary = $pdf->render($document);
        } else {
            try {
                $binary = $archive->read($document);
            } catch (\RuntimeException $e) {
                return response()->json(['message' => $e->getMessage().' Bitte die Verwaltung informieren, die Sicherung enthält die Datei.'], 500);
            }
        }
        AuditLog::record('pdf_created', $document, null, ['number' => $document->number, 'status' => $document->status->value]);

        $name = ($document->number ?? 'Entwurf-'.$document->type->value).'.pdf';

        return response($binary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$name.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * E-Rechnung (XRechnung-XML) eines festgeschriebenen Belegs, als Download. Die Datei kommt aus dem Archiv (nach Prüfsumme),
     * nie neu erzeugt. Hat der Beleg noch keine (ältere Rechnung, Kunde erst später auf E-Rechnung umgestellt), entsteht sie beim
     * ersten Abruf einmal; fehlen dafür Angaben, nennt die Antwort sie (422). Der Abruf steht im Änderungsprotokoll.
     */
    public function einvoice(Document $document, EInvoiceService $einvoice): Response|JsonResponse
    {
        if ($document->isDraft() || ! $document->type->isInvoice()) {
            return response()->json(['message' => 'Eine E-Rechnung gibt es nur zu festgeschriebenen Rechnungen, Anzahlungsrechnungen und Stornorechnungen.'], 422);
        }

        try {
            $xml = $einvoice->read($document);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage().' Bitte die Verwaltung informieren, die Sicherung enthält die Datei.'], 500);
        }
        AuditLog::record('einvoice_downloaded', $document, null, ['number' => $document->number]);

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.$document->number.'.xml"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** E-Rechnung nachträglich erstellen, ohne sie herunterzuladen: Danach geht sie per E-Mail von selbst mit. */
    public function createEInvoice(Document $document, EInvoiceService $einvoice): JsonResponse
    {
        if ($document->isDraft() || ! $document->type->isInvoice()) {
            return response()->json(['message' => 'Eine E-Rechnung gibt es nur zu festgeschriebenen Rechnungen, Anzahlungsrechnungen und Stornorechnungen.'], 422);
        }

        try {
            $einvoice->read($document);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage().' Bitte die Verwaltung informieren, die Sicherung enthält die Datei.'], 500);
        }

        return $this->show($document->refresh());
    }

    /** ZUGFeRD-Fassung der E-Rechnung: archiviertes PDF mit eingebetteter XRechnung-XML, siehe `EInvoiceService::hybridPdf()`. */
    public function zugferd(Document $document, EInvoiceService $einvoice, DocumentArchive $archive): Response|JsonResponse
    {
        if ($document->isDraft() || ! $document->type->isInvoice()) {
            return response()->json(['message' => 'Eine E-Rechnung gibt es nur zu festgeschriebenen Rechnungen, Anzahlungsrechnungen und Stornorechnungen.'], 422);
        }

        try {
            $pdf = $einvoice->hybridPdf($document, $archive);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage().' Bitte die Verwaltung informieren, die Sicherung enthält die Datei.'], 500);
        }
        AuditLog::record('zugferd_downloaded', $document, null, ['number' => $document->number]);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$document->number.'-zugferd.pdf"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Auswahlliste für Formulare. */
    public function types(): JsonResponse
    {
        return response()->json(collect(DocumentType::cases())->map(fn (DocumentType $t) => [
            'value' => $t->value,
            'label' => $t->label(),
            'invoice' => $t->isInvoice(),
            'convertible_to' => collect($t->convertibleTo())->map->value->values(),
        ]));
    }
}
