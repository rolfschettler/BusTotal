<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\AuditLog;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\Document;
use App\Models\JourneySection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
        private readonly TripOrderService $tripOrders,
        private readonly AdvanceService $advances,
        private readonly PaymentService $payments,
        private readonly TripBillingService $tripBilling,
        private readonly RegularTripService $regularTrips,
    ) {}

    /**
     * Neuer Entwurf. $lines: Liste mit title, description, quantity, unit, unit_price, tax_rate, tax_note.
     */
    public function createDraft(DocumentType $type, array $data, array $lines = [], ?string $journeyId = null): Document
    {
        return DB::transaction(function () use ($type, $data, $lines, $journeyId) {
            $document = new Document($data);
            $document->forceFill(['type' => $type, 'status' => DocumentStatus::Entwurf, 'journey_id' => $journeyId])->save();

            $this->replaceLines($document, $lines);

            return $document->fresh(['lines', 'customer']);
        });
    }

    /** Entwurf ändern (Kopfdaten und alle Positionen). Festgeschriebene Belege sind gesperrt. */
    public function updateDraft(Document $document, array $data, array $lines): Document
    {
        return DB::transaction(function () use ($document, $data, $lines) {
            $document = $this->lockDraft($document);
            $document->fill($data);
            $fromChanged = $document->isDirty('service_date_from');
            $toChanged = $document->isDirty('service_date_to');
            $document->save();
            $this->replaceLines($document, $lines);
            // Kunde und Fahrtdatum des ersten Belegs gelten auch für die Reise und ihre Strecken.
            $this->journeys->syncFromDraft($document, $fromChanged, $toChanged);

            return $document->fresh(['lines', 'customer']);
        });
    }

    /** Entwurf löschen. Erlaubt, weil noch keine Nummer vergeben ist (keine Lücke im Nummernkreis). */
    public function deleteDraft(Document $document): void
    {
        DB::transaction(function () use ($document) {
            // Das Protokoll schreibt das Modell selbst (Auditable).
            $locked = $this->lockDraft($document);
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
            if ($document->type === DocumentType::Rechnung && $document->source_id !== null) {
                Document::where('source_id', $document->source_id)->where('type', DocumentType::Anzahlung)->lockForUpdate()->get(['id']);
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
            if ($document->type === DocumentType::Anzahlung && $document->source_id !== null && ($invoice = $this->finalizedInvoice($document->source_id))) {
                $errors[] = "Der Auftrag ist schon abgerechnet (Rechnung {$invoice->number}). Bitte diesen Entwurf löschen.";
            }
            // Erst erfassen, dann abrechnen; „ohne Fahrtwerte“ ist eine ausdrückliche Entscheidung.
            $trips = $this->tripBilling->problems($document);
            if (! $withoutTripValues) {
                array_push($errors, ...$trips);
            }
            if ($errors !== []) {
                // „advance“ nennt die Meldungen, die zur Anzahlung gehören: Die Oberfläche zeigt diese schon im Kasten „Anzahlung klären“.
                $advance = array_values(array_intersect($errors, $this->advanceProblems($document, $acceptPartialAdvance)));

                throw ValidationException::withMessages(['document' => $errors] + ($advance !== [] ? ['advance' => $advance] : [])
                    + (! $withoutTripValues && $trips !== [] ? ['trips' => $trips] : []));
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

            // Mit der Auftragsbestätigung entstehen die Fahrtaufträge als Entwürfe (je Strecke und Bus); scheitert das, bleibt der Beleg Entwurf.
            $this->tripOrders->createFromConfirmation($document);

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
     * Arten, die es aus einem Vorgänger nur einmal (gleichzeitig gültig, auch als Entwurf) geben darf: die Auftragsbestätigung als
     * die eine Zusage, je Auftrag eine Anzahlungsrechnung und eine Rechnung. Nach einem Storno ist der Platz wieder frei.
     */
    private const SINGLE_FOLLOW_UP = [DocumentType::Auftragsbestaetigung, DocumentType::Anzahlung, DocumentType::Rechnung];

    /**
     * Der gültige (nicht stornierte) Folgebeleg der Art `$type` zu `$source`, wenn die Art nur einmal vorkommen darf; sonst null.
     * Die Monatsrechnung über regelmäßige Fahrten hat keinen Vorgänger (RegularTripService).
     */
    public function activeFollowUp(Document $source, DocumentType $type): ?Document
    {
        if (! in_array($type, self::SINGLE_FOLLOW_UP, true)) {
            return null;
        }

        return Document::where('source_id', $source->id)->where('type', $type)->whereNull('cancelled_by_id')->orderBy('created_at')->first();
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
        foreach (self::SINGLE_FOLLOW_UP as $type) {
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
     * Belegkette eines Belegs ohne Reise (Angebot → Auftrag → Anzahlung, Rechnung, Storno) in Reihenfolge der Anlage, mit Zahlstand
     * und letztem Kontakt. Daraus macht die Oberfläche Linienplan und „Nächster Schritt“. Null bei Belegen einer Reise. Die Kette
     * folgt `source_id` wie in ProcessList::CHAINS.
     *
     * @return list<array<string, mixed>>|null
     */
    public function chain(Document $document): ?array
    {
        if ($document->journey_id !== null) {
            return null;
        }

        $root = $document;
        while ($root->source_id !== null && ($parent = Document::whereNull('journey_id')->find($root->source_id))) {
            $root = $parent;
        }
        $all = collect([$root]);
        for ($level = $all; $level->isNotEmpty();) {
            $level = Document::whereNull('journey_id')->whereIn('source_id', $level->pluck('id'))->get();
            $all = $all->concat($level);
        }

        return $all->sortBy([['created_at', 'asc'], ['id', 'asc']])->map(function (Document $d) {
            $pay = $this->payments->summary($d);
            $contact = $d->type === DocumentType::Angebot
                ? $d->contactNotes()->orderByDesc('contacted_on')->orderByDesc('created_at')->orderByDesc('id')->first() : null;

            return [
                'id' => $d->id, 'type' => $d->type->value, 'number' => $d->number, 'status' => $d->status->value,
                'cancelled' => $d->cancelled_by_id !== null,
                'payment' => $pay ? ['state' => $pay['state'], 'open' => $pay['open'], 'paid' => $pay['paid'], 'billed' => $pay['payable']] : null,
                'contact_result' => $contact?->result,
            ];
        })->values()->all();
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
            if ($target === DocumentType::Anzahlung && ($invoice = $this->finalizedInvoice($source->id))) {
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
                'type' => $target, 'status' => DocumentStatus::Entwurf, 'source_id' => $source->id,
                'journey_id' => $source->journey_id,   // die Reise bleibt über die ganze Kette dieselbe
            ])->save();

            $lines = $target === DocumentType::Anzahlung
                ? $this->advanceLines($source, $percent ?? self::DEFAULT_ADVANCE_PERCENT)
                : $source->lines->map(fn ($l) => [
                    'title' => $l->title, 'description' => $l->description, 'quantity' => (string) $l->quantity,
                    'unit' => $l->unit, 'trip_kind' => $l->trip_kind?->value, 'unit_price' => (string) $l->unit_price,
                    'tax_rate' => (string) $l->tax_rate, 'tax_note' => $l->tax_note,
                    'journey_section_id' => $l->journey_section_id, 'vehicle_type' => $l->vehicle_type,
                ])->all();
            $this->replaceLines($document, $lines);

            return $document->fresh(['lines', 'customer']);
        });
    }

    /** Die gültige festgeschriebene Rechnung zu einem Auftrag. */
    private function finalizedInvoice(string $sourceId): ?Document
    {
        return Document::where('source_id', $sourceId)->where('type', DocumentType::Rechnung)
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
            $this->replaceLines($document, $this->tripBilling->take($document, $this->lineArrays($document), $ref, $price, $km));

            return $document->fresh(['lines', 'customer']);
        });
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
            || JourneySection::where('journey_id', $document->journey_id)->whereIn('id', $sectionIds)->count() !== count($sectionIds))) {
            $this->fail('Eine Position gehört zu einer Strecke, die nicht zu dieser Reise gehört.');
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

        array_push($errors, ...$this->advanceProblems($document, $acceptPartialAdvance));

        // E-Rechnung: Fehlt etwas, das die XRechnung verlangt, wird nicht festgeschrieben (keine Nummer verbraucht).
        if ($isInvoice && $customer !== null && $customer->einvoice) {
            array_push($errors, ...$this->einvoice->problems($document, $this->sellerSnapshot($company), $this->recipientSnapshot($customer)));
        }

        // Gilt auch für Entwürfe, die ohne Datum entstanden sind (Angebot aus einer Tour ohne Abfahrt) und nie gespeichert wurden.
        if ($document->type->requiresServiceDate() && $document->service_date_from === null) {
            $errors[] = 'Bitte das Abreisedatum (Leistungszeitpunkt) angeben.';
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
            'offen' => "Die Anzahlungsrechnung {$a['number']} ({$euro($a['billed'])}) ist noch nicht bezahlt. Bitte die Zahlung buchen oder die Anzahlungsrechnung stornieren.",
            default => "Von der Anzahlungsrechnung {$a['number']} sind erst {$euro($a['paid'])} von {$euro($a['billed'])} bezahlt. Bitte den Rest buchen oder „Nur den bezahlten Betrag abziehen“ ankreuzen.",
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
