<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\Journey;
use App\Models\JourneySection;
use App\Models\TripOrder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Die Reise planen und mit ihrem Beleg abgleichen: dem Angebot, nach der Zusage der Auftragsbestätigung.
 *
 * Es gibt immer genau eine nächste Aktion (`action` in status()):
 *  - create        noch kein Beleg: „Angebot erstellen“ (oder bei telefonischer Zusage gleich die Auftragsbestätigung)
 *  - sync          offener Entwurf: neue und geänderte Strecken übernehmen; unveränderte behalten alle Handänderungen
 *  - new_offer     Angebot ist fest: „Neues Angebot“, es ersetzt das alte beim Festschreiben
 *  - change_order  Auftrag ist bestätigt: „Auftrag ändern“, die neue Auftragsbestätigung passt auch die Fahrtaufträge an
 *
 * Zustand einer Strecke gegenüber diesem Beleg (Signatur: QuoteService::signature, gespeichert am Beleg):
 *  - neu       keine Positionen im Beleg (oder es gibt noch keinen)
 *  - geaendert Positionen vorhanden, aber die Eingaben haben sich seit der Berechnung geändert
 *  - von_hand  Preis von Hand im Beleg, wird nie ungefragt überschrieben
 *  - ohne_preis  keine Positionen im Beleg und keine Kilometer: Es gibt nichts zu rechnen, bis die Strecke geplant ist
 *  - aktuell   sonst
 */
class JourneyPlanner
{
    /** Stände, die der Beleg noch nicht kennt */
    private const OPEN = ['neu', 'geaendert'];

    public function __construct(
        private readonly QuoteService $quotes,
        private readonly DocumentService $documents,
        private readonly JourneyService $journeys,
    ) {}

    /** Festpreis oder geplante Strecke, nie beides (docs/fachlich/ablauf-fahrten.md) */
    private const FIXED_PRICE = 'Diese Fahrt hat einen Festpreis. Dazu gibt es keine geplante Strecke und keine weitere. Eine zusätzliche Fahrt legen Sie als neue Fahrt an.';

    /** Der offene Entwurf, an dem gerade geplant wird: die Auftragsbestätigung geht vor dem Angebot. */
    public function draft(Journey $journey): ?Document
    {
        return $this->latest($journey, DocumentStatus::Entwurf);
    }

    /**
     * Steht die Strecke mit einem Preis von Hand im geltenden Beleg? Dann sind ihre Positionen nicht aus der Strecke gerechnet: Eine später
     * geplante Route ändert weder Preis noch Reisetage und kommt ohne „Auftrag ändern“ in den Fahrtauftrag.
     */
    public function pricedByHand(JourneySection $section): bool
    {
        $journey = Journey::findOrFail($section->journey_id);

        return (array_column($this->states($journey, $this->current($journey)), 'state', 'id')[$section->id] ?? null) === 'von_hand';
    }

    /** Der Beleg, dessen Stand gerade gilt: ein Entwurf vor dem festgeschriebenen. */
    public function current(Journey $journey): ?Document
    {
        return $this->draft($journey) ?? $this->issued($journey);
    }

    /** Was festgeschrieben gilt: die Auftragsbestätigung, sonst das Angebot. */
    private function issued(Journey $journey): ?Document
    {
        return $this->latest($journey, DocumentStatus::Festgeschrieben);
    }

    private function latest(Journey $journey, DocumentStatus $status): ?Document
    {
        return Document::where('journey_id', $journey->id)->where('status', $status->value)->valid()
            ->whereIn('type', [DocumentType::Angebot->value, DocumentType::Auftragsbestaetigung->value])
            ->orderByRaw("type = 'auftragsbestaetigung' desc")->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /**
     * Stand von Reise und Beleg für die Oberfläche.
     *
     * `locked`: warum sich die Strecken nicht mehr ändern lassen (siehe lock()); `editable` je Strecke, weil eine mit Preis von Hand noch in den Fahrtauftrag darf.
     *
     * @return array{draft_id: ?string, draft_type: ?string, issued_id: ?string, issued_type: ?string, sections: list<array{id: string, state: string, editable: bool}>, action: ?string, pending: int, blocked: ?string, locked: ?string}
     */
    public function status(Journey $journey): array
    {
        $draft = $this->draft($journey);
        $issued = $this->issued($journey);
        $base = $draft ?? $issued;
        $sections = $this->states($journey, $base);
        $pending = count(array_filter($sections, fn (array $s) => in_array($s['state'], self::OPEN, true)));
        if ($draft === null && $issued !== null) {
            // Entfernte Strecken, die der gültige Beleg noch nennt
            $pending += JourneySection::onlyTrashed()->where('journey_id', $journey->id)
                ->whereIn('id', DocumentLine::where('document_id', $issued->id)->select('journey_section_id'))->count();
        }
        $order = $issued?->type === DocumentType::Auftragsbestaetigung;
        $locked = $this->lock($journey);
        // Nur ein anderer Preis geht auch nach der Rückerfassung noch, geänderte Strecken nicht
        $blocked = $draft === null && $order ? ($this->documents->changeProblems($journey->id)[0] ?? ($pending > 0 ? $locked : null)) : null;
        $open = $locked !== null && $this->hasOpenOrder($journey);

        return [
            'draft_id' => $draft?->id, 'draft_type' => $draft?->type->value,
            'issued_id' => $issued?->id, 'issued_type' => $issued?->type->value,
            'sections' => array_map(fn (array $s) => $s + ['editable' => $this->editable($s['state'], $locked, $open)], $sections),
            'action' => match (true) {
                $journey->isCancelled() || $blocked !== null => null,
                $draft !== null => $pending > 0 ? 'sync' : null,
                $order => 'change_order',
                $issued !== null => 'new_offer',
                default => $sections === [] || in_array('ohne_preis', array_column($sections, 'state'), true) ? null : 'create',
            },
            'pending' => $pending,
            'blocked' => $blocked,
            'locked' => $locked,
        ];
    }

    /**
     * Warum sich die Strecken nicht mehr ändern lassen, mit dem Weg zur Lösung; null: Sie lassen sich ändern. Nach der Rechnung oder der
     * Rückerfassung käme eine Änderung weder in den Auftrag noch in den Fahrtauftrag. Die Oberfläche bietet sie dann gar nicht erst an.
     */
    public function lock(Journey $journey): ?string
    {
        if ($journey->isCancelled()) {
            return 'Diese Reise ist abgesagt. Nehmen Sie zuerst auf der Reise die Absage zurück.';
        }
        if ($problem = $this->documents->changeProblems($journey->id)[0] ?? null) {
            return $problem;
        }
        if (JourneySection::where('journey_id', $journey->id)->where('pricing', 'fest')->exists()) {
            return self::FIXED_PRICE;
        }

        return $this->orders($journey)->contains(fn (TripOrder $o) => $this->isClosed($o))
            ? 'Die Fahrt ist schon rückerfasst. Für eine Änderung an den Strecken bitte zuerst im Fahrtauftrag die Rückerfassung zurücknehmen.' : null;
    }

    /** @throws ValidationException wenn sich die Strecken der Reise (oder diese eine) nicht mehr ändern lassen */
    public function assertEditable(Journey $journey, ?JourneySection $section = null): void
    {
        $locked = $this->lock($journey);
        if ($locked !== null && ! ($section && $this->editable($this->pricedByHand($section) ? 'von_hand' : '', $locked, $this->hasOpenOrder($journey)))) {
            $this->fail($locked);
        }
    }

    /** Eine Strecke mit Preis von Hand ändert keinen Beleg: Sie darf in den Fahrtauftrag, solange er offen ist. */
    private function editable(string $state, ?string $locked, bool $openOrder): bool
    {
        return $locked === null || ($locked !== self::FIXED_PRICE && $state === 'von_hand' && $openOrder);
    }

    private function hasOpenOrder(Journey $journey): bool
    {
        return ! $journey->isCancelled() && $this->orders($journey)->contains(fn (TripOrder $o) => ! $this->isClosed($o));
    }

    private function isClosed(TripOrder $order): bool
    {
        return app(RouteComparison::class)->closed($order);
    }

    /** @return Collection<int, TripOrder> */
    private function orders(Journey $journey): Collection
    {
        return TripOrder::where('journey_id', $journey->id)->whereNull('cancelled_at')->get();
    }

    /** @return list<array{id: string, state: string}> */
    private function states(Journey $journey, ?Document $offer): array
    {
        $withLines = $offer
            ? DocumentLine::where('document_id', $offer->id)->whereNotNull('journey_section_id')->pluck('journey_section_id')->unique()->flip()
            : collect();

        return JourneySection::where('journey_id', $journey->id)->with('vehicles')->orderBy('position')->get()
            ->map(function (JourneySection $s) use ($withLines, $offer) {
                $priced = $offer?->section_signatures[$s->id] ?? null;
                $state = match (true) {
                    // Ohne Kilometer käme nur ein sinnloser Mindestpreis heraus: Solche Strecken werden nie gerechnet
                    ! $withLines->has($s->id) => $s->isByHand() ? 'ohne_preis' : 'neu',
                    $priced === null => 'von_hand',
                    $priced !== $this->quotes->signature($s) => $s->isByHand() ? 'von_hand' : 'geaendert',
                    default => 'aktuell',
                };

                return ['id' => $s->id, 'state' => $state];
            })->all();
    }

    /**
     * Die nächste Aktion ausführen (siehe oben). `$type` zählt nur, solange es noch keinen Beleg gibt.
     *
     * @return array{id: string, created: bool, updated: list<string>}  `updated`: Titel der neu berechneten Strecken
     */
    public function quote(Journey $journey, DocumentType $type = DocumentType::Angebot): array
    {
        return DB::transaction(function () use ($journey, $type) {
            $this->journeys->assertActive($journey->id);
            if ($draft = $this->draft($journey)) {
                return $this->sync($journey, $draft);
            }
            if ($issued = $this->issued($journey)) {
                return ['created' => true] + $this->sync($journey, $this->documents->revise($issued));
            }

            return $this->create($journey, $type);
        });
    }

    /** @return array{id: string, created: bool, updated: list<string>} */
    private function create(Journey $journey, DocumentType $type): array
    {
        $sections = JourneySection::where('journey_id', $journey->id)->with('vehicles')->orderBy('position')->get();
        if ($sections->isEmpty()) {
            $this->fail('Die Reise hat noch keine Strecke. Bitte zuerst eine Strecke hinzufügen.');
        }

        // Erst alles berechnen: Fehlen Preise für eine Strecke, entsteht kein halbes Angebot.
        $lines = [];
        foreach ($sections as $s) {
            array_push($lines, ...$this->quotes->linesForSection($s));
        }

        $document = $this->documents->createDraft($type, [
            'customer_id' => $journey->customer_id,
            'subject' => mb_substr($journey->title, 0, 255),
            'service_date_from' => $journey->date_from?->toDateString(),
            'service_date_to' => ($journey->date_to ?? $journey->date_from)?->toDateString(),
        ], $lines, $journey->id);

        $this->stamp($document, $sections);

        return ['id' => $document->id, 'created' => true, 'updated' => $sections->pluck('title')->all()];
    }

    /** @return array{id: string, created: bool, updated: list<string>} */
    private function sync(Journey $journey, Document $draft): array
    {
        $states = collect($this->states($journey, $draft))->keyBy('id');
        $todo = JourneySection::where('journey_id', $journey->id)->with('vehicles')->orderBy('position')->get()
            ->filter(fn (JourneySection $s) => in_array($states[$s->id]['state'], self::OPEN, true))->values();

        // Erst alles berechnen, dann ändern: scheitert die Preisfindung einer Strecke, bleibt der Entwurf, wie er war.
        $new = [];
        foreach ($todo as $s) {
            $new[$s->id] = $this->quotes->linesForSection($s);
        }
        foreach ($todo as $s) {
            $this->documents->removeSectionLines($draft, $s->id);
            $this->documents->appendLines($draft, $new[$s->id]);
        }
        $this->orderLines($journey, $draft);
        $this->stamp($draft, $todo);

        return ['id' => $draft->id, 'created' => false, 'updated' => $todo->pluck('title')->all()];
    }

    /**
     * Die Positionen der Strecken im Entwurf stehen wie auf der Reise (Ausflug vor der Rückfahrt). Positionen ohne Strecke
     * bleiben an ihrem Platz, innerhalb einer Strecke bleibt die Reihenfolge.
     */
    private function orderLines(Journey $journey, Document $draft): void
    {
        $rank = JourneySection::where('journey_id', $journey->id)->pluck('position', 'id');
        $lines = DocumentLine::where('document_id', $draft->id)->orderBy('position')->get()->filter(fn (DocumentLine $l) => isset($rank[$l->journey_section_id]))->values();
        $slots = $lines->pluck('position')->all();
        $moved = $lines->sortBy(fn (DocumentLine $l) => $rank[$l->journey_section_id])->values()
            ->map(fn (DocumentLine $l, int $i) => [$l, $slots[$i]])->filter(fn (array $m) => $m[0]->position !== $m[1]);
        // Je Beleg gibt es jede Nummer nur einmal: erst auf freie Nummern hinter allen Positionen, dann an den richtigen Platz
        $free = (int) DocumentLine::where('document_id', $draft->id)->max('position');
        foreach ($moved as [$line]) {
            $line->forceFill(['position' => ++$free])->save();
        }
        foreach ($moved as [$line, $position]) {
            $line->forceFill(['position' => $position])->save();
        }
    }

    /** Merkt am Beleg, mit welchen Eingaben die Positionen dieser Strecken berechnet wurden. */
    private function stamp(Document $document, iterable $sections): void
    {
        $document = $document->fresh();
        $signatures = $document->section_signatures ?? [];
        foreach ($sections as $s) {
            $signatures[$s->id] = $this->quotes->signature($s->fresh('vehicles'));
        }
        $document->forceFill(['section_signatures' => $signatures])->save();
    }

    /**
     * Strecke entfernen, mit ihren Positionen im Entwurf. Steht sie schon in einem festgeschriebenen Beleg, behält er seinen Stand; aus
     * Auftrag und Fahrtauftrag verschwindet sie mit „Auftrag ändern“.
     */
    public function removeSection(JourneySection $section): void
    {
        DB::transaction(function () use ($section) {
            $this->journeys->assertActive($section->journey_id);
            $issued = DocumentLine::where('journey_section_id', $section->id)
                ->whereHas('document', fn ($q) => $q->where('status', '!=', DocumentStatus::Entwurf->value))->exists();
            if ($issued && JourneySection::where('journey_id', $section->journey_id)->count() === 1) {
                $this->fail('Das ist die einzige Strecke der Reise. Findet die Reise nicht statt, nehmen Sie „Reise absagen“.');
            }
            // Entfernen ändert immer den Auftrag, auch bei einem Preis von Hand
            $this->assertEditable(Journey::findOrFail($section->journey_id));

            $drafts = Document::where('journey_id', $section->journey_id)->where('status', DocumentStatus::Entwurf->value)
                ->whereHas('lines', fn ($q) => $q->where('journey_section_id', $section->id))->get();
            foreach ($drafts as $draft) {
                $this->documents->removeSectionLines($draft, $section->id);
            }

            $journey = Journey::findOrFail($section->journey_id);
            $issued ? $section->delete() : $section->forceDelete();
            $this->journeys->refreshDates($journey);
        });
    }

    /** @throws ValidationException */
    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['journey' => [$message]]);
    }
}
