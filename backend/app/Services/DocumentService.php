<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\TripOrderStatus;
use App\Models\AuditLog;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\Document;
use App\Models\Journey;
use App\Models\JourneySection;
use App\Models\TripOrder;
use App\Support\LineTexts;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Der eine Weg, Belege anzulegen, festzuschreiben, zu stornieren und weiterzuführen.
 * Andere Module (Angebot ← Streckenplanung, Disposition …) rufen nur diesen Dienst auf und greifen
 * nie direkt auf die Tabellen zu.
 */
class DocumentService
{
    public function __construct(
        private readonly NumberRangeService $numbers,
        private readonly DocumentCalculator $calculator,
        private readonly DocumentArchive $archive,
        private readonly EInvoiceService $einvoice,
        private readonly JourneyService $journeys,
        private readonly TourSnapshotService $snapshots,
        private readonly TripOrderBuilder $tripOrders,
        private readonly AdvanceService $advances,
        private readonly PaymentService $payments,
        private readonly TripBillingService $tripBilling,
        private readonly RegularTripService $regularTrips,
    ) {}

    /** Belege, die eine Fahrt beschreiben */
    private const CARRIES_JOURNEY = [DocumentType::Angebot, DocumentType::Auftragsbestaetigung];

    /**
     * Neuer Entwurf. $lines: Liste mit title, description, quantity, unit, unit_price, tax_rate, tax_note.
     * $trip: Eckdaten der Fahrt, die zu einem Angebot oder Auftrag von Hand entsteht (JourneyService::startByHand).
     */
    public function createDraft(DocumentType $type, array $data, array $lines = [], ?string $journeyId = null, array $trip = []): Document
    {
        return DB::transaction(function () use ($type, $data, $lines, $journeyId, $trip) {
            $trip += Arr::only($data, self::PLACES);
            $data = Arr::except($data, self::TRIP);
            // Jede Fahrt ist eine Reise: Zu einem Angebot oder Auftrag von Hand entsteht sie im Hintergrund.
            if ($journeyId === null && in_array($type, self::CARRIES_JOURNEY, true)) {
                $journeyId = $this->journeys->startByHand($data['subject'] ?? null, $data['customer_id'] ?? null, $data['service_date_from'] ?? null, $data['service_date_to'] ?? null, $trip)->id;
            }
            $document = new Document($data);
            $document->forceFill(['type' => $type, 'status' => DocumentStatus::Entwurf, 'journey_id' => $journeyId]);
            $document->price_mode = $this->agreedPriceMode($document) ?? $document->price_mode ?? 'fest';
            $document->save();

            $this->replaceLines($document, $lines);

            return $document->fresh(['lines', 'customer']);
        });
    }

    /** Angaben zur Fahrt, die bei einem Beleg von Hand an der Strecke stehen */
    private const PLACES = ['pickup_place', 'destination'];

    /** … dazu bei einer Fahrt mit Festpreis */
    private const TRIP = [...self::PLACES, 'one_way', 'abroad', 'vehicle_type', 'buses'];

    /** Die eine Strecke eines Angebots oder Auftrags von Hand; null, wenn die Reise eine geplante Strecke oder mehrere hat. */
    public function byHandSection(Document $document): ?JourneySection
    {
        if ($document->journey_id === null || ! in_array($document->type, self::CARRIES_JOURNEY, true)) {
            return null;
        }
        $sections = JourneySection::where('journey_id', $document->journey_id)->get();

        return $sections->count() === 1 && $sections[0]->isByHand() && ! $sections[0]->isCollected() ? $sections[0] : null;
    }

    /**
     * Festpreis oder nach Strecke: Das steht bei einer einzelnen Fahrt von Anfang an fest und bleibt bis zur Rechnung so.
     *
     * @return 'fest'|'km'|null null: nicht festgelegt (Reise, Beleg ohne Fahrt)
     */
    public function agreedPriceMode(Document $document): ?string
    {
        $kinds = $document->journey_id === null ? collect() : JourneySection::withTrashed()->where('journey_id', $document->journey_id)->whereNotNull('pricing')->pluck('pricing');

        // Eine Reise kann beides enthalten: Nach Kilometern gehen dann nur ihre Fahrten nach Strecke (TripBillingService)
        return $kinds->isEmpty() ? null : ($kinds->contains('strecke') ? 'km' : 'fest');
    }

    /** So steht die Zahl der Busse in der Position */
    public static function busText(int $buses): string
    {
        return $buses === 1 ? '1 Bus' : "{$buses} Busse";
    }

    /** Eckdaten einer Fahrt mit Festpreis übernehmen; Texte, die von selbst entstanden sind, ziehen mit. */
    private function updateTrip(JourneySection $section, array &$data, array &$lines): void
    {
        $before = [$section->destination, (int) ($section->vehicles()->first()?->vehicle_count ?? 1)];
        $this->journeys->updateFixedPrice($section, Arr::only($data, self::TRIP));
        $after = [$section->destination, (int) ($section->vehicles()->first()?->vehicle_count ?? 1)];
        $title = fn (array $t) => JourneyService::tripTitle((string) $t[0]);
        if (($data['subject'] ?? null) === $title($before) && filled($after[0])) {
            $data['subject'] = $title($after);
        }
        foreach ($lines as &$line) {
            if (($line['title'] ?? null) === $title($before) && filled($after[0])) {
                $line['title'] = $title($after);
            }
            if (($line['description'] ?? null) === self::busText($before[1])) {
                $line['description'] = self::busText($after[1]);
            }
        }
    }

    /** Entwurf ändern (Kopfdaten und alle Positionen). Festgeschriebene Belege sind gesperrt. */
    public function updateDraft(Document $document, array $data, array $lines): Document
    {
        return DB::transaction(function () use ($document, $data, $lines) {
            $document = $this->lockDraft($document);
            $collection = in_array($document->type, self::CARRIES_JOURNEY, true) && Journey::find($document->journey_id)?->isCollection();
            if ($collection) {
                // Die Reisetage stehen an den Fahrten
                $data = Arr::except($data, ['service_date_from', 'service_date_to']);
            }
            $section = $this->byHandSection($document);
            if ($section?->isFixedPrice()) {
                $this->updateTrip($section, $data, $lines);
            } else {
                $section?->update(Arr::only($data, self::PLACES));
            }
            $document->fill(Arr::except($data, self::TRIP));
            $document->price_mode = $this->agreedPriceMode($document) ?? $document->price_mode;
            $fromChanged = $document->isDirty('service_date_from');
            $toChanged = $document->isDirty('service_date_to');
            $document->save();
            $this->replaceLines($document, $this->honestTexts($document, $lines));
            if ($collection) {
                $this->takeFixedPrices($document);
            }
            // Kunde und Fahrtdatum des ersten Belegs gelten auch für die Reise und ihre Strecken.
            $this->journeys->syncFromDraft($document, $fromChanged, $toChanged);

            return $document->fresh(['lines', 'customer']);
        });
    }

    /** Der Festpreis einer Fahrt steht an einer Stelle: Im Beleg geändert, gilt er auch auf der Reise. */
    private function takeFixedPrices(Document $document): void
    {
        $quotes = app(QuoteService::class);
        $signatures = $document->section_signatures ?? [];
        foreach ($document->lines()->get()->whereNotNull('journey_section_id')->groupBy('journey_section_id') as $id => $lines) {
            $section = JourneySection::find($id);
            $price = round($lines->sum(fn ($l) => (float) $l->quantity * (float) $l->unit_price), 2);
            if (! $section?->isFixedPrice() || $section->isIncluded() || $price <= 0 || $price === $section->price) {
                continue;
            }
            $current = ($signatures[$id] ?? null) === $quotes->signature($section);
            $section->update(['price' => $price]);
            if ($current) {
                $signatures[$id] = $quotes->signature($section);
            }
        }
        $document->forceFill(['section_signatures' => $signatures])->save();
    }

    /** Nach einer Änderung von Hand: Angaben zur Berechnung, die nicht mehr zum Betrag passen, entfallen (LineTexts). */
    private function honestTexts(Document $document, array $lines): array
    {
        $lines = LineTexts::calculated($this->lineArrays($document), array_values($lines));

        return $document->type === DocumentType::Anzahlung ? LineTexts::advance($lines, $document->source?->tax_summary ?? []) : $lines;
    }

    /** Entwurf löschen. Erlaubt, weil noch keine Nummer vergeben ist (keine Lücke im Nummernkreis). */
    public function deleteDraft(Document $document): void
    {
        DB::transaction(function () use ($document) {
            // Das Protokoll schreibt das Modell selbst (Auditable).
            $locked = $this->lockDraft($document);
            if ($old = $locked->restarts) {
                $this->fail("Dieser Entwurf tritt an die Stelle von {$old->number}, der Auftrag ist schon storniert. Findet die Fahrt nicht statt, nehmen Sie auf der Reise „Reise absagen“.");
            }
            $this->regularTrips->releaseDraft($locked);
            $locked->delete();
            // Ein gelöschter erster Entwurf nimmt seine Reise mit, wenn sonst kein Beleg dazugehört.
            $this->journeys->removeIfEmpty($locked->journey_id);
        });
    }

    /**
     * Festschreiben: Pflichtangaben prüfen, Absender und Empfänger kopieren, Nummer vergeben, sperren.
     * Nummer und Sperre passieren in EINER Transaktion: Schlägt etwas fehl, bleibt der Entwurf und
     * keine Nummer wird verbraucht.
     */
    public function finalize(Document $document, bool $acceptPartialAdvance = false, bool $withoutTripValues = false): Document
    {
        return DB::transaction(function () use ($document, $acceptPartialAdvance, $withoutTripValues) {
            $document = $this->lockDraft($document);
            // Die Anzahlungen mitsperren, bevor etwas gelesen wird: Während des Festschreibens ändert sich ihr Zahlungsstand nicht.
            if ($document->type === DocumentType::Rechnung && $document->journey_id !== null) {
                Document::where('journey_id', $document->journey_id)->where('type', DocumentType::Anzahlung)->lockForUpdate()->get(['id']);
            }
            $document->load(['lines', 'customer']);
            // Zu einer abgesagten Reise entsteht keine Zusage mehr; Rechnungen (etwa über eine Stornogebühr) bleiben möglich.
            if (in_array($document->type, self::PLANNING_TYPES, true)) {
                $this->journeys->assertActive($document->journey_id, 'document');
            }

            // Anzahlungen, die seit dem Anlegen des Entwurfs festgeschrieben (oder storniert) wurden, zählen jetzt.
            $this->refreshDeductions($document);

            $company = CompanySetting::current();
            $customer = $document->customer;

            $errors = $this->validateForFinalize($document, $company, $customer, $acceptPartialAdvance);
            array_push($errors, ...$this->regularTrips->problems($document));
            // Eine Anzahlung nach der Rechnung würde nie abgezogen.
            if ($document->type === DocumentType::Anzahlung && ($invoice = $this->finalizedInvoice($document))) {
                $errors[] = "Der Auftrag ist schon abgerechnet (Rechnung {$invoice->number}). Bitte diesen Entwurf löschen.";
            }
            // Was zugesagt ist, steht fest: Ein zweiter Auftrag entsteht nur, wenn der erste storniert ist.
            if ($document->type === DocumentType::Auftragsbestaetigung && ($valid = $this->validOrder($document->journey_id))) {
                $errors[] = "Zu dieser Reise gilt schon der Auftrag {$valid->number}. Soll sich etwas ändern, nehmen Sie dort „Stornieren und neu“ und löschen diesen Entwurf.";
            }
            // Ein Bus, dessen Strecke nicht im Beleg steht, bekäme keinen Fahrtauftrag oder den falschen Preis
            if (in_array($document->type, self::CARRIES_JOURNEY, true) && ($this->agreedPriceMode($document) === 'km' || Journey::find($document->journey_id)?->isCollection())) {
                $planner = app(JourneyPlanner::class);
                $states = array_column($planner->status(Journey::findOrFail($document->journey_id))['sections'], 'state');
                if (in_array('ohne_preis', $states, true)) {
                    $errors[] = 'Auf der Reise fehlt bei einer Fahrt noch die geplante Strecke oder der Preis. Bitte dort ergänzen und danach „'.($document->type === DocumentType::Angebot ? 'Angebot' : 'Auftrag').' aktualisieren“.';
                } elseif (array_diff($states, ['aktuell']) !== []) {
                    $errors[] = 'Die Strecken haben sich geändert, die Positionen passen nicht mehr dazu. Bitte zuerst auf der Reise „'.($document->type === DocumentType::Angebot ? 'Angebot' : 'Auftrag').' aktualisieren“.';
                }
            }
            // Erst erfassen, dann abrechnen; ohne diese Angaben ist eine ausdrückliche Entscheidung.
            array_push($errors, ...$this->tripBilling->required($document));
            $trips = $this->tripBilling->problems($document);
            if (! $withoutTripValues) {
                array_push($errors, ...$trips);
            }
            if ($errors !== []) {
                // „advance“ nennt die Meldungen, die zur Anzahlung gehören: Die Oberfläche zeigt diese schon im Kasten „Anzahlung klären“.
                $advance = array_values(array_intersect($errors, $this->advanceProblems($document, $acceptPartialAdvance)));

                throw ValidationException::withMessages(['document' => $errors] + ($advance !== [] ? ['advance' => $advance] : [])
                    + (! $withoutTripValues && $trips !== [] ? ['trips' => $trips] : [])
                    + $this->finalizeFieldErrors($document));
            }

            $date = $document->document_date ?? Carbon::today();
            $terms = $document->payment_term_days ?? $customer->payment_term_days ?? $company->payment_term_days;

            $document->load('source');
            $document->forceFill([
                // Die Fahrtbeschreibung der Strecken, wie sie jetzt gilt (GoBD: später nicht mehr änderbar)
                'tour_snapshot' => $this->snapshots->build($document),
                // Die Fahrtenliste der Monatsrechnung, vor dem Erzeugen von PDF und E-Rechnung
                'trip_list' => $this->regularTrips->list($document) ?: null,
                'seller' => $this->sellerSnapshot($company),
                'recipient' => $this->recipientSnapshot($customer),
                'document_date' => $date,
                'payment_term_days' => $document->type->isInvoice() ? $terms : $document->payment_term_days,
                'due_date' => $document->type->isInvoice() ? Carbon::parse($date)->addDays((int) $terms) : null,
                'currency' => 'EUR',
            ]);

            // Wer nur den bezahlten Teil abzieht, entscheidet das ausdrücklich; es steht im Protokoll.
            $partial = array_values(array_filter($this->advances->open($document), fn (array $a) => $a['state'] === 'teilweise'));

            $document = $this->issueArchived($document);
            if ($partial !== []) {
                AuditLog::record('advance_partial_accepted', $document, null, ['advances' => $partial]);
            }

            if ($withoutTripValues && $trips !== []) {
                AuditLog::record('billed_without_trip_values', $document, null, ['open' => $trips]);
            }
            $this->tripBilling->bill($document);
            $this->regularTrips->bill($document);

            // Je Reise gilt ein Angebot: Das neue ersetzt das alte.
            if ($document->type === DocumentType::Angebot) {
                Document::where('journey_id', $document->journey_id)->where('type', $document->type)->where('id', '!=', $document->id)
                    ->where('status', DocumentStatus::Festgeschrieben)->valid()->get()
                    ->each(fn (Document $old) => $old->forceFill(['replaced_by_id' => $document->id])->save());
            }
            // Mit der Auftragsbestätigung entstehen die Fahrtaufträge (einer je Bus); scheitert das, bleibt der Beleg Entwurf.
            $this->tripOrders->apply($document);

            return $document;
        });
    }

    /**
     * Rechnung stornieren: erzeugt einen eigenen, sofort festgeschriebenen Storno-Beleg (Gutschrift) mit
     * negativen Mengen. Der Original-Beleg bleibt unverändert, nur der Verweis auf den Storno wird gesetzt.
     */
    public function cancel(Document $document): Document
    {
        return DB::transaction(function () use ($document) {
            $original = Document::lockForUpdate()->findOrFail($document->id);
            $original->load('lines');

            if (! $original->type->isInvoice() || $original->type === DocumentType::Gutschrift) {
                $this->fail('Nur Rechnungen und Anzahlungsrechnungen können storniert werden.');
            }
            if ($original->isDraft()) {
                $this->fail('Ein Entwurf wird nicht storniert, sondern gelöscht.');
            }
            if ($original->cancelled_by_id !== null) {
                $this->fail('Dieser Beleg ist bereits storniert.');
            }

            if ($invoice = $this->payments->deductingInvoice($original)) {
                $this->fail("Diese Anzahlung ist in der Rechnung {$invoice['number']} abgezogen. Bitte zuerst die Rechnung stornieren.");
            }

            $storno = new Document;
            $storno->forceFill([
                'type' => DocumentType::Gutschrift,
                'status' => DocumentStatus::Entwurf,
                'customer_id' => $original->customer_id,
                'source_id' => $original->id,
                'journey_id' => $original->journey_id,
                'cancels_id' => $original->id,
                'price_mode' => $original->price_mode,
                // Dieselben Angaben wie im Original: Absender und Empfänger werden NICHT neu aus den Stammdaten geholt.
                'seller' => $original->seller,
                'recipient' => $original->recipient,
                'subject' => 'Storno zu '.$original->number,
                'service_date_from' => $original->service_date_from,
                'service_date_to' => $original->service_date_to,
                'document_date' => Carbon::today(),
                'currency' => $original->currency,
            ])->save();

            $lines = $original->lines->map(fn ($line) => [
                'title' => $line->title,
                'description' => $line->description,
                'quantity' => $this->negate((string) $line->quantity),
                'unit' => $line->unit,
                'trip_kind' => $line->trip_kind?->value,
                'unit_price' => (string) $line->unit_price,
                'tax_rate' => (string) $line->tax_rate,
                'tax_note' => $line->tax_note,
                'journey_section_id' => $line->journey_section_id,
                'vehicle_type' => $line->vehicle_type,
            ])->all();
            // Eine stornierte Schlussrechnung gibt ihre Anzahlungen wieder frei: Der Storno spiegelt auch den Abzug.
            $storno->deductions = collect($original->deductions ?? [])->map(fn ($d) => array_merge($d, [
                'net' => $this->negate((string) $d['net']),
                'tax' => $this->negate((string) $d['tax']),
                'gross' => $this->negate((string) $d['gross']),
                'rates' => array_map(fn (array $r) => array_merge($r, [
                    'net' => $this->negate((string) $r['net']),
                    'tax' => $this->negate((string) $r['tax']),
                    'gross' => $this->negate((string) $r['gross']),
                ]), $d['rates'] ?? []),
            ]))->all();
            $this->replaceLines($storno, $lines);

            $storno = $this->issueArchived($storno);

            $original->forceFill(['cancelled_by_id' => $storno->id])->save();
            $this->tripBilling->release($original);
            AuditLog::record('cancelled', $original, null, ['cancelled_by_id' => $storno->id, 'number' => $storno->number]);

            return $storno->fresh(['lines', 'customer']);
        });
    }

    /** Belege der Planung: Bei einer abgesagten Reise werden sie nicht mehr angelegt oder festgeschrieben. */
    private const PLANNING_TYPES = [DocumentType::Angebot, DocumentType::Auftragsbestaetigung, DocumentType::Anzahlung];

    /**
     * Der gültige Folgebeleg der Art `$type`, auch als Entwurf. Je Reise gibt es nur eine Auftragsbestätigung, eine Anzahlungsrechnung und
     * eine Rechnung; nach einem Storno ist der Platz wieder frei.
     */
    public function activeFollowUp(Document $source, DocumentType $type): ?Document
    {
        return $source->journey_id === null ? null
            : Document::where('journey_id', $source->journey_id)->where('type', $type)->valid()->orderBy('created_at')->first();
    }

    /**
     * Für die Oberfläche: je Art, die nur einmal vorkommen darf, der vorhandene Folgebeleg (Nummer, Stand), damit statt der Taste
     * ein Verweis erscheint.
     *
     * Bei festgeschriebenen Folgebelegen mit Zahlungen (Anzahlung, Rechnung) steht der Zahlstand dabei (`payment`), damit der Beleg davor
     * zeigen kann, ob das Geld schon da ist.
     *
     * @return array<string, array{id: string, number: ?string, status: string, payment?: array{state: string, open: string, paid: string, billed: string}}>
     */
    public function existingFollowUps(Document $source): array
    {
        $out = [];
        foreach ($source->type->convertibleTo() as $type) {
            if ($d = $this->activeFollowUp($source, $type)) {
                $out[$type->value] = ['id' => $d->id, 'number' => $d->number, 'status' => $d->status->value];
                if ($p = $this->payments->summary($d)) {
                    $out[$type->value]['payment'] = ['state' => $p['state'], 'open' => $p['open'], 'paid' => $p['paid'], 'billed' => $p['payable']];
                }
            }
        }

        return $out;
    }

    /**
     * Folgebeleg als neuen Entwurf aus einem festgeschriebenen Beleg (Angebot → Auftragsbestätigung → Rechnung).
     * Kunde, Texte und Positionen werden kopiert, der Verweis auf den Vorgänger bleibt (source_id).
     */
    public function convert(Document $source, DocumentType $target, ?float $percent = null): Document
    {
        return DB::transaction(function () use ($source, $target, $percent) {
            // Zeilensperre: Zwei gleichzeitige Klicks dürfen nicht beide eine Auftragsbestätigung anlegen.
            Document::whereKey($source->id)->lockForUpdate()->first();
            $source->load('lines');

            if ($source->isDraft()) {
                $this->fail('Bitte den Beleg zuerst festschreiben.');
            }
            if (! in_array($target, $source->type->convertibleTo(), true)) {
                $this->fail("Aus {$source->type->label()} kann kein(e) {$target->label()} erstellt werden.");
            }
            if ($source->replaced_by_id !== null) {
                $new = $source->replacedBy->number ?? 'einen neuen Entwurf';
                $this->fail("{$source->number} gilt nicht mehr und wurde durch $new ersetzt. Bitte dort weitermachen.");
            }
            if (Document::where('journey_id', $source->journey_id)->where('type', $source->type)->where('status', DocumentStatus::Entwurf)->exists()) {
                $this->fail("Zu dieser Reise gibt es eine neuere Fassung von {$source->type->label()} als Entwurf. Bitte diesen Entwurf zuerst festschreiben oder löschen.");
            }
            if ($target === DocumentType::Anzahlung && ($invoice = $this->finalizedInvoice($source))) {
                $this->fail("Der Auftrag ist schon abgerechnet (Rechnung {$invoice->number}). Eine Anzahlungsrechnung ist nicht mehr möglich.");
            }
            if (in_array($target, self::PLANNING_TYPES, true)) {
                $this->journeys->assertActive($source->journey_id, 'document');
            }
            if ($existing = $this->activeFollowUp($source, $target)) {
                $what = $existing->number ?? 'ein Entwurf';
                $then = $existing->isDraft() ? ' Bitte diesen Entwurf festschreiben oder löschen.' : '';
                $this->fail("Zu diesem {$source->type->label()} gibt es schon eine {$target->label()} ({$what}).{$then}");
            }

            $lines = $target === DocumentType::Anzahlung ? $this->advanceLines($source, $percent ?? self::DEFAULT_ADVANCE_PERCENT) : $this->copyLines($source);

            $document = $this->copy($source, $target, $source->id, $lines);

            return $target === DocumentType::Rechnung ? $this->takeTripValues($document) : $document;
        });
    }

    /**
     * Was rückerfasst ist, steht von selbst in der Rechnung: gefahrene Kilometer, Leistungen und Kosten für den Kunden, zuletzt der
     * Auslandsanteil. Niemand muss dafür etwas übernehmen.
     */
    private function takeTripValues(Document $invoice, ?TripOrder $only = null): Document
    {
        while ($item = $this->tripBilling->next($invoice, $only)) {
            $this->takeLine($invoice, $item['ref']);
            $invoice = $invoice->fresh(['lines', 'customer']);
        }

        return $invoice;
    }

    /**
     * Eine Fahrt wurde rückerfasst: Gibt es schon einen Rechnungsentwurf, stehen ihre Angaben auch dort. Positionen dieser Fahrt, die
     * nach einer Korrektur der Rückerfassung nicht mehr gelten, entfallen.
     */
    public function takeReport(TripOrder $order): void
    {
        $draft = $order->journey_id === null || $order->collective_only ? null : Document::where('journey_id', $order->journey_id)
            ->where('type', DocumentType::Rechnung)->where('status', DocumentStatus::Entwurf)->lockForUpdate()->first();
        if ($draft === null) {
            return;
        }
        $lines = $this->lineArrays($draft);
        $known = $this->tripBilling->refs($draft);
        $own = ["extra:{$order->id}:", "cost:{$order->id}:"];
        $valid = array_values(array_filter($lines, fn (array $l) => ! Str::startsWith((string) $l['source_ref'], $own) || in_array($l['source_ref'], $known, true)));
        if (count($valid) !== count($lines)) {
            $this->replaceLines($draft, $valid);
        }
        $this->takeTripValues($draft->fresh(['lines', 'customer']), $order);
    }

    /**
     * „Angebot bearbeiten“: dasselbe Angebot noch einmal als Entwurf. Es ersetzt das alte erst mit dem Festschreiben.
     * Positionen entfernter Strecken fallen weg.
     */
    public function revise(Document $source): Document
    {
        return DB::transaction(function () use ($source) {
            $source = Document::lockForUpdate()->findOrFail($source->id);
            if ($source->type !== DocumentType::Angebot) {
                $this->fail(self::promised($source));
            }
            $gone = JourneySection::onlyTrashed()->where('journey_id', $source->journey_id)->pluck('id')->all();
            $lines = array_values(array_filter($this->copyLines($source), fn (array $l) => ! in_array($l['journey_section_id'], $gone, true)));

            return $this->copy($source, $source->type, $source->source_id, $lines);
        });
    }

    /** Warum sich an einem zugesagten Auftrag nichts mehr ändern lässt, mit dem Weg zur Lösung */
    public static function promised(Document $order): string
    {
        return "Der Kunde hat zugesagt, der Auftrag {$order->number} ist fest. Ändert sich Ort, Tag, Bus oder Preis, nehmen Sie „Stornieren und neu“.";
    }

    /**
     * „Stornieren und neu“, der einzige Weg, Zugesagtes zu ändern: Der Auftrag und seine Fahrtaufträge gelten sofort nicht mehr, Busse und
     * Fahrer sind frei. An seine Stelle tritt ein Entwurf mit denselben Angaben. Der Vorgang bleibt derselbe, deshalb zieht die spätere
     * Rechnung auch eine Anzahlung ab, die zum alten Auftrag gestellt wurde.
     */
    public function restart(Document $order, string $reason): Document
    {
        return DB::transaction(function () use ($order, $reason) {
            // Erst die Reise sperren, wie beim Absagen: Beides zugleich geht nicht
            $this->journeys->assertActive($order->journey_id, 'document');
            $order = Document::lockForUpdate()->findOrFail($order->id);
            if ($order->type !== DocumentType::Auftragsbestaetigung || $order->isDraft()) {
                $this->fail('Nur ein festgeschriebener Auftrag lässt sich stornieren und neu anlegen.');
            }
            if ($order->isVoid()) {
                $this->fail("{$order->number} ist schon storniert.");
            }
            if ($problem = $this->restartProblem($order->journey_id)) {
                $this->fail($problem);
            }

            $new = $this->copy($order, $order->type, $order->source_id, $this->copyLines($order));
            $order->forceFill(['replaced_by_id' => $new->id, 'cancel_reason' => trim($reason)])->save();
            $trips = TripOrder::where('journey_id', $order->journey_id)->whereNull('cancelled_at')->lockForUpdate()->get();
            foreach ($trips as $trip) {
                // Der stornierte Auftrag steht am Fahrtauftrag, damit er mit einer zurückgenommenen Absage nicht wieder auflebt
                $trip->forceFill(['cancelled_at' => now(), 'document_id' => $order->id])->save();
            }
            AuditLog::record('cancelled', $order, null, ['reason' => trim($reason), 'replaced_by_id' => $new->id, 'trip_orders' => $trips->pluck('id')->all()]);

            return $new;
        });
    }

    /** Was „Stornieren und neu“ entgegensteht: eine Rechnung oder eine rückerfasste Fahrt. Beides muss zuerst zurückgenommen werden. */
    public function restartProblem(string $journeyId): ?string
    {
        $done = fn () => TripOrder::where('journey_id', $journeyId)->whereNull('cancelled_at')
            ->where(fn ($w) => $w->where('status', TripOrderStatus::Erledigt->value)->orWhere('billing_status', 'abgerechnet'))->exists();

        return $this->changeProblems($journeyId)[0]
            ?? ($done() ? 'Die Fahrt ist schon rückerfasst. Für eine Änderung am Auftrag bitte zuerst im Fahrtauftrag die Rückerfassung zurücknehmen.' : null);
    }

    /**
     * Was einer Änderung des bestätigten Auftrags entgegensteht: eine Rechnung, auch als Entwurf (sie hätte noch die alten Positionen).
     *
     * @return list<string>
     */
    public function changeProblems(?string $journeyId): array
    {
        $invoice = Document::where('journey_id', $journeyId)->where('type', DocumentType::Rechnung)->valid()->first();

        return match (true) {
            $invoice === null => [],
            $invoice->isDraft() => ['Zu diesem Auftrag gibt es schon einen Rechnungsentwurf. Bitte den Entwurf löschen und nach der Änderung neu erstellen.'],
            default => ["Der Auftrag ist schon abgerechnet (Rechnung {$invoice->number}). Für eine Änderung bitte zuerst die Rechnung stornieren."],
        };
    }

    /** Die gültige festgeschriebene Auftragsbestätigung einer Reise */
    public function validOrder(?string $journeyId): ?Document
    {
        return $journeyId === null ? null : Document::where('journey_id', $journeyId)->where('type', DocumentType::Auftragsbestaetigung)
            ->where('status', DocumentStatus::Festgeschrieben)->valid()->orderByDesc('finalized_at')->first();
    }

    /** @return list<array<string, mixed>> */
    private function copyLines(Document $source): array
    {
        return array_map(fn (array $l) => array_diff_key($l, ['id' => 1, 'source_ref' => 1]), $this->lineArrays($source));
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function copy(Document $source, DocumentType $target, ?string $sourceId, array $lines): Document
    {
        $document = new Document([
            'customer_id' => $source->customer_id,
            'subject' => $source->subject,
            'intro_text' => $source->intro_text,
            'footer_text' => $source->footer_text,
            'service_date_from' => $source->service_date_from,
            'service_date_to' => $source->service_date_to,
            'price_mode' => $source->price_mode ?? 'fest',
        ]);
        $document->forceFill([
            'type' => $target, 'status' => DocumentStatus::Entwurf, 'source_id' => $sourceId,
            'journey_id' => $source->journey_id,   // die Reise bleibt über die ganze Kette dieselbe
            'section_signatures' => $source->section_signatures,
        ])->save();

        $this->replaceLines($document, $lines);

        return $document->fresh(['lines', 'customer']);
    }

    /** Die gültige festgeschriebene Rechnung derselben Reise. */
    private function finalizedInvoice(Document $of): ?Document
    {
        return $of->journey_id === null ? null : Document::where('journey_id', $of->journey_id)->where('type', DocumentType::Rechnung)
            ->where('status', DocumentStatus::Festgeschrieben)->whereNull('cancelled_by_id')->first();
    }

    /** Vorbelegung der Anzahlung in Prozent des Auftrags. Im Entwurf frei änderbar. */
    public const DEFAULT_ADVANCE_PERCENT = 30.0;

    /**
     * Positionen einer Anzahlungsrechnung: je Steuersatz des Ursprungsbelegs eine Position mit dem Anteil am Netto.
     * Der Steuersatz folgt dem Auftrag (die Steuer auf die Anzahlung entsteht mit dem Satz der Leistung).
     */
    private function advanceLines(Document $source, float $percent): array
    {
        $label = rtrim(rtrim(number_format($percent, 2, ',', ''), '0'), ',');
        $groups = $source->tax_summary ?? [];

        return collect($groups)->map(function ($g) use ($source, $percent, $label) {
            $cents = (int) round(((float) $g['net']) * 100 * $percent / 100);

            return [
                'title' => "Anzahlung {$label} % auf {$source->type->label()} {$source->number}",
                'description' => null,
                'quantity' => '1',
                'unit' => 'pauschal',
                'unit_price' => number_format($cents / 100, 2, '.', ''),
                'tax_rate' => (string) $g['rate'],
                'tax_note' => null,
            ];
        })->all();
    }

    /** Einen Vorschlag aus der Rückerfassung in den Rechnungsentwurf übernehmen. */
    public function takeTripLine(Document $document, string $ref, ?string $price, ?string $km = null): Document
    {
        return DB::transaction(function () use ($document, $ref, $price, $km) {
            $document = $this->lockDraft($document);
            $this->takeLine($document, $ref, $price, $km);

            return $document->fresh(['lines', 'customer']);
        });
    }

    private function takeLine(Document $document, string $ref, ?string $price = null, ?string $km = null): void
    {
        $before = $this->lineArrays($document);
        // Der Zuschlag bleibt wie im Auftrag, der Ausgleich zum Mindestpreis ist schon neu berechnet
        $this->replaceLines($document, LineTexts::calculated($before, $this->tripBilling->take($document, $before, $ref, $price, $km), true));
    }

    /** Abzüge eines Rechnungsentwurfs nach dem heutigen Zahlungsstand neu bestimmen und die Summen nachrechnen. */
    public function refreshDeductions(Document $document): void
    {
        if ($document->type === DocumentType::Rechnung && $document->isDraft()) {
            $deductions = $this->advances->deductions($document);
            $cash = $this->tripBilling->cashPaid($document);
            // Nur speichern, wenn sich etwas geändert hat (die Datenbank ordnet die Schlüssel im JSON um).
            if ($deductions == ($document->deductions ?? []) && (float) $cash === (float) $document->cash_paid) {
                return;
            }
            $document->deductions = $deductions;
            $document->cash_paid = $cash;
            $this->calculator->apply($document);
        }
    }

    // ---------- intern ----------

    /**
     * Festschreiben samt Archiv-PDF. Scheitert die Erzeugung oder Ablage des PDFs, bricht alles ab: Die Transaktion
     * wird zurückgerollt, der Entwurf bleibt unverändert und keine Nummer ist verbraucht. Der Nutzer kann es erneut versuchen.
     * Scheitert danach noch etwas, wird die abgelegte Datei wieder entfernt (sie gehört dann zu keinem Beleg).
     */
    private function issueArchived(Document $document): Document
    {
        try {
            return $this->issue($document);
        } catch (\Throwable $e) {
            $this->archive->discard($document);
            $this->einvoice->discard($document);
            if ($e instanceof ValidationException) {
                throw $e;
            }
            report($e);
            $this->fail('Das PDF des Belegs konnte nicht erzeugt werden. Der Beleg wurde nicht festgeschrieben und es wurde keine Nummer vergeben. Bitte später erneut versuchen.');
        }
    }

    /**
     * Nummer vergeben, Archiv-PDF erzeugen und ablegen, sperren. Nur innerhalb einer Transaktion aufrufen.
     * Das PDF wird aus dem Beleg im Speicher gerendert (mit Nummer und Status), bevor er gespeichert wird.
     */
    private function issue(Document $document): Document
    {
        $number = $this->numbers->next($document->type->numberRange());

        $document->forceFill([
            'number' => $number,
            'status' => DocumentStatus::Festgeschrieben,
            'finalized_at' => now(),
            'finalized_by' => auth()->id(),
        ]);
        $this->archive->store($document);
        // E-Rechnung: Wünscht der Empfänger sie, entsteht die XML im selben Zug (und scheitert das Festschreiben mit).
        if ($this->einvoice->wanted($document->type, (array) $document->recipient)) {
            $this->einvoice->archive($document);
        }
        $document->save();

        AuditLog::record('finalized', $document, null, ['number' => $number, 'type' => $document->type->value]);

        return $document;
    }

    /** Beleg mit Zeilensperre laden und sicherstellen, dass er noch ein Entwurf ist. */
    private function lockDraft(Document $document): Document
    {
        $locked = Document::lockForUpdate()->findOrFail($document->id);
        if (! $locked->isDraft()) {
            $this->fail('Dieser Beleg ist bereits festgeschrieben und kann nicht mehr geändert werden.');
        }

        return $locked;
    }

    /** Positionen eines Entwurfs anhängen (zum Beispiel die einer weiteren Strecke). Festgeschriebene Belege sind gesperrt. */
    public function appendLines(Document $document, array $newLines): Document
    {
        return DB::transaction(function () use ($document, $newLines) {
            $document = $this->lockDraft($document);
            $this->replaceLines($document, [...$this->lineArrays($document), ...$newLines]);

            return $document->fresh(['lines', 'customer']);
        });
    }

    /** Die Positionen eines Abschnitts aus einem Entwurf entfernen. */
    public function removeSectionLines(Document $document, string $sectionId): Document
    {
        return DB::transaction(function () use ($document, $sectionId) {
            $document = $this->lockDraft($document);
            $keep = array_values(array_filter($this->lineArrays($document), fn (array $l) => $l['journey_section_id'] !== $sectionId));
            $this->replaceLines($document, $keep);

            return $document->fresh(['lines', 'customer']);
        });
    }

    /** Die vorhandenen Positionen in der Form, die replaceLines erwartet. */
    private function lineArrays(Document $document): array
    {
        return $document->lines()->get()->map(fn ($l) => [
            'id' => $l->id, 'source_ref' => $l->source_ref,
            'title' => $l->title, 'description' => $l->description, 'quantity' => (string) $l->quantity, 'unit' => $l->unit,
            'trip_kind' => $l->trip_kind?->value, 'unit_price' => (string) $l->unit_price, 'tax_rate' => (string) $l->tax_rate,
            'tax_note' => $l->tax_note, 'journey_section_id' => $l->journey_section_id, 'vehicle_type' => $l->vehicle_type,
        ])->all();
    }

    private function replaceLines(Document $document, array $lines): void
    {
        // Eine Position darf nur zu einer Strecke der eigenen Reise gehören.
        $sectionIds = array_values(array_unique(array_filter(array_column($lines, 'journey_section_id'))));
        if ($sectionIds !== [] && ($document->journey_id === null
            || JourneySection::withTrashed()->where('journey_id', $document->journey_id)->whereIn('id', $sectionIds)->count() !== count($sectionIds))) {
            $this->fail('Eine Position gehört zu einer Strecke, die nicht zu dieser Reise gehört.');
        }

        // Von Hand geschriebene Positionen gehören zur einen Strecke der Fahrt, damit Fahrtauftrag und Abrechnung sie finden
        if ($document->journey_id !== null && $document->type !== DocumentType::Anzahlung) {
            $sections = JourneySection::where('journey_id', $document->journey_id)->get();
            if ($sections->count() === 1 && $sections[0]->isByHand()) {
                $lines = array_map(fn (array $l) => ['journey_section_id' => $l['journey_section_id'] ?? $sections[0]->id] + $l, $lines);
            }
        }

        $document->lines()->delete();
        foreach (array_values($lines) as $i => $line) {
            $row = $document->lines()->make(array_intersect_key($line, array_flip([
                'title', 'description', 'quantity', 'unit', 'trip_kind', 'unit_price', 'tax_rate', 'tax_note', 'journey_section_id', 'vehicle_type', 'source_ref',
            ])));
            $row->unit = $row->unit ?: 'Stk';
            $row->position = $i + 1;
            $row->save();
        }
        // Eine Schlussrechnung zieht die Anzahlungen ihres Ursprungsbelegs ab (der Storno setzt seine Abzüge selbst).
        if ($document->type === DocumentType::Rechnung && $document->isDraft()) {
            $document->deductions = $this->advances->deductions($document);
            $document->cash_paid = $this->tripBilling->cashPaid($document);
        }
        $this->calculator->apply($document);
    }

    /** Was beim Festschreiben fehlt, je Feld: Das Formular markiert genau diese Felder rot (gleiche Regeln wie validateForFinalize). */
    private function finalizeFieldErrors(Document $document): array
    {
        $fields = [];
        $type = $document->type;
        $from = $document->service_date_from;
        $to = $document->service_date_to;

        if ($document->customer === null) {
            $fields['customer_id'] = 'Bitte einen Kunden auswählen.';
        }
        if ($type->requiresServiceDate() && $from === null) {
            $fields['service_date_from'] = 'Bitte das Abreisedatum (Leistungszeitpunkt) angeben.';
        }
        if ($type->requiresReturnDate() && $to === null) {
            $fields['service_date_to'] = 'Bitte das Rückkehrdatum angeben. Bei einer Tagesfahrt ist es der Tag der Abreise.';
        } elseif ($type->isInvoice() && $from !== null && $to !== null && $to->lt($from)) {
            $fields['service_date_to'] = 'Das Ende der Leistung liegt vor dem Beginn.';
        }

        foreach ($this->missingPlaces($document) as $field => $text) {
            $fields[$field] = $text;
        }
        $lines = $document->lines->values();
        if ($lines->isNotEmpty() && in_array($type, self::CARRIES_JOURNEY, true) && $lines->every(fn ($line) => (float) $line->unit_price == 0.0)) {
            $fields['lines.0.unit_price'] = 'Bitte den Preis eintragen.';
        }
        foreach ($lines as $i => $line) {
            if (blank($line->title)) {
                $fields["lines.{$i}.title"] = 'Bitte die Bezeichnung eintragen.';
            }
            if ((float) $line->quantity == 0.0) {
                $fields["lines.{$i}.quantity"] = 'Die Menge darf nicht 0 sein.';
            }
            if ($type->isInvoice() && (float) $line->tax_rate == 0.0 && blank($line->tax_note)) {
                $fields["lines.{$i}.tax_note"] = 'Bitte den Grund für 0 % Steuer angeben.';
            }
        }

        return array_map(fn (string $text) => [$text], $fields);
    }

    /** Bei Festpreis stehen Abholort und Ziel nur hier: Ohne sie wüsste der Fahrer nicht, wohin. @return array<string, string> */
    private function missingPlaces(Document $document): array
    {
        $section = $this->byHandSection($document);

        return $section?->isFixedPrice() ? array_filter([
            'pickup_place' => blank($section->pickup_place) ? 'Bitte den Abholort angeben.' : null,
            'destination' => blank($section->destination) ? 'Bitte das Ziel angeben.' : null,
        ]) : [];
    }

    /** Pflichtangaben nach § 14 Abs. 4 UStG (Rechnungen) bzw. Mindestangaben (Angebot, Auftragsbestätigung). */
    private function validateForFinalize(Document $document, CompanySetting $company, ?Customer $customer, bool $acceptPartialAdvance): array
    {
        $errors = [];
        $isInvoice = $document->type->isInvoice();

        if ($customer === null) {
            $errors[] = 'Bitte einen Kunden auswählen.';
        } else {
            if (blank($customer->display_name)) {
                $errors[] = 'Beim Kunden fehlt der Name.';
            }
            if ($isInvoice && (blank($customer->street) || blank($customer->postal_code) || blank($customer->city))) {
                $errors[] = 'Beim Kunden fehlt die Anschrift (Straße, PLZ, Ort).';
            }
        }

        if ($document->lines->isEmpty()) {
            $errors[] = 'Der Beleg hat keine Positionen.';
        } elseif (in_array($document->type, self::CARRIES_JOURNEY, true) && $document->lines->every(fn ($line) => (float) $line->unit_price == 0.0)) {
            // „Neue Fahrt“ legt ein Angebot auch ohne Preis an: Er darf nicht vergessen werden.
            $errors[] = 'Bitte den Preis eintragen.';
        }
        foreach ($document->lines as $line) {
            if (blank($line->title)) {
                $errors[] = "Position {$line->position}: Bezeichnung fehlt.";
            }
            if ((float) $line->quantity == 0.0) {
                $errors[] = "Position {$line->position}: Menge darf nicht 0 sein.";
            }
            if ($isInvoice && (float) $line->tax_rate == 0.0 && blank($line->tax_note)) {
                $errors[] = "Position {$line->position}: Bei 0 % Steuer bitte den Grund angeben (z. B. steuerfrei, Ausland).";
            }
        }

        array_push($errors, ...array_values($this->missingPlaces($document)), ...$this->advanceProblems($document, $acceptPartialAdvance));

        // E-Rechnung: Fehlt etwas, das die XRechnung verlangt, wird nicht festgeschrieben (keine Nummer verbraucht).
        if ($isInvoice && $customer !== null && $customer->einvoice) {
            array_push($errors, ...$this->einvoice->problems($document, $this->sellerSnapshot($company), $this->recipientSnapshot($customer)));
        }

        // Gilt auch für Entwürfe, die ohne Datum entstanden sind (Angebot aus einer Tour ohne Abfahrt) und nie gespeichert wurden.
        if ($document->type->requiresServiceDate() && $document->service_date_from === null) {
            $errors[] = 'Bitte das Abreisedatum (Leistungszeitpunkt) angeben.';
        }
        if ($document->type->requiresReturnDate() && $document->service_date_to === null) {
            $errors[] = 'Bitte das Rückkehrdatum angeben. Bei einer Tagesfahrt ist es der Tag der Abreise.';
        }

        if ($isInvoice) {
            if (blank($company->name) || blank($company->street) || blank($company->postal_code) || blank($company->city)) {
                $errors[] = 'In den Firmendaten fehlen Name oder Anschrift.';
            }
            if (blank($company->tax_number) && blank($company->vat_id)) {
                $errors[] = 'In den Firmendaten fehlt die Steuernummer oder USt-IdNr.';
            }
            if ($document->service_date_to !== null && $document->service_date_from !== null
                && $document->service_date_to->lt($document->service_date_from)) {
                $errors[] = 'Das Ende der Leistung liegt vor dem Beginn.';
            }
        }

        return $errors;
    }

    /** Eine Rechnung wird erst festgeschrieben, wenn jede Anzahlung des Auftrags geklärt ist (bezahlt oder storniert). */
    private function advanceProblems(Document $document, bool $acceptPartial): array
    {
        $euro = fn (string $v) => number_format((float) $v, 2, ',', '.').' €';

        return array_map(fn (array $a) => match ($a['state']) {
            'entwurf' => 'Zu diesem Auftrag gibt es noch eine Anzahlungsrechnung als Entwurf. Bitte diese festschreiben oder löschen.',
            'offen' => "Die Anzahlungsrechnung {$a['number']} ({$euro($a['billed'])}) ist noch nicht bezahlt. Bitte die Zahlung erfassen oder die Anzahlungsrechnung stornieren.",
            default => "Von der Anzahlungsrechnung {$a['number']} sind erst {$euro($a['paid'])} von {$euro($a['billed'])} bezahlt. Bitte den Rest erfassen oder „Nur den bezahlten Betrag abziehen“ ankreuzen.",
        }, array_values(array_filter($this->advances->open($document), fn (array $a) => ! $acceptPartial || $a['state'] !== 'teilweise')));
    }

    public function sellerSnapshot(CompanySetting $company): array
    {
        return $company->only([
            'name', 'legal_form', 'street', 'postal_code', 'city', 'country', 'phone', 'email', 'website',
            'tax_number', 'vat_id', 'commercial_register', 'managing_director', 'bank_name', 'iban', 'bic',
            'letterhead_note', 'footer_text',
        ]);
    }

    public function recipientSnapshot(Customer $customer): array
    {
        return array_merge(
            $customer->only([
                'customer_number', 'debitor_number', 'type', 'company_name', 'salutation', 'first_name', 'last_name',
                'street', 'postal_code', 'city', 'country', 'vat_id', 'email', 'buyer_reference', 'einvoice',
            ]),
            ['name' => $customer->display_name, 'type' => $customer->type->value],
        );
    }

    private function negate(string $value): string
    {
        return str_starts_with($value, '-') ? substr($value, 1) : '-'.$value;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['document' => [$message]]);
    }
}
