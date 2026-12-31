<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\SectionKind;
use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\Journey;
use App\Models\JourneySection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Die Reise planen und mit ihrem Beleg abgleichen. Nach der Zusage (festgeschriebene Auftragsbestätigung) ändert sich nichts mehr.
 *
 * Es gibt immer genau eine nächste Aktion (`action` in status()):
 *  - create        noch kein Beleg: „Angebot erstellen“ (oder bei telefonischer Zusage gleich die Auftragsbestätigung)
 *  - sync          offener Entwurf: neue und geänderte Strecken übernehmen; unveränderte behalten alle Handänderungen
 *  - new_offer     Angebot ist fest: „Angebot bearbeiten“, es ersetzt das alte beim Festschreiben
 *  - restart       Auftrag ist bestätigt: „Stornieren und neu“ (DocumentService::restart), nur dort, nie über quote()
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
     * geplante Route ändert weder Preis noch Reisetage.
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
     * `locked`: warum sich die Strecken nicht mehr ändern lassen (siehe lock()).
     *
     * @return array{draft_id: ?string, draft_type: ?string, issued_id: ?string, issued_type: ?string, sections: list<array{id: string, state: string}>, action: ?string, pending: int, locked: ?string}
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

        return [
            'draft_id' => $draft?->id, 'draft_type' => $draft?->type->value,
            'issued_id' => $issued?->id, 'issued_type' => $issued?->type->value,
            'sections' => $sections,
            'action' => match (true) {
                $journey->isCancelled() => null,
                $draft !== null => $pending > 0 ? 'sync' : null,
                $order => $this->documents->restartProblem($journey->id) === null ? 'restart' : null,
                $issued !== null => 'new_offer',
                default => $sections === [] || in_array('ohne_preis', array_column($sections, 'state'), true) ? null : 'create',
            },
            'pending' => $pending,
            'locked' => $this->lock($journey),
        ];
    }

    /**
     * Warum sich die Strecken nicht mehr ändern lassen, mit dem Weg zur Lösung; null: Sie lassen sich ändern. Die Oberfläche bietet eine
     * Änderung dann gar nicht erst an.
     */
    public function lock(Journey $journey): ?string
    {
        if ($journey->isCancelled()) {
            return 'Diese Reise ist abgesagt. Nehmen Sie zuerst auf der Reise die Absage zurück.';
        }
        if ($problem = $this->documents->restartProblem($journey->id)) {
            return $problem;
        }
        if ($order = $this->documents->validOrder($journey->id)) {
            return DocumentService::promised($order);
        }
        if (JourneySection::where('journey_id', $journey->id)->where('pricing', 'fest')->whereNull('ride_id')->exists()) {
            return self::FIXED_PRICE;
        }

        return null;
    }

    /** Zu einer Fahrt nach Strecke kommt keine zweite: Jeder Bus hat genau eine. */
    public function assertNoSingleTrip(Journey $journey): void
    {
        if ($journey->isCollection()) {
            $this->fail('Zu dieser Reise kommt nichts über die Streckenplanung dazu. Nehmen Sie auf der Reise „Fahrt hinzufügen“.');
        }
        if (JourneySection::where('journey_id', $journey->id)->where('pricing', 'strecke')->exists()) {
            $this->fail('Das ist eine einzelne Fahrt, dazu gibt es keine weitere Strecke. Fährt noch ein Bus mit, kopieren Sie die Strecke. Eine zusätzliche Fahrt legen Sie als neue Fahrt an.');
        }
    }

    /** @throws ValidationException wenn sich die Strecken der Reise nicht mehr ändern lassen */
    public function assertEditable(Journey $journey): void
    {
        if ($locked = $this->lock($journey)) {
            $this->fail($locked);
        }
    }

    /** @return list<array{id: string, state: string}> */
    private function states(Journey $journey, ?Document $offer): array
    {
        $withLines = $offer
            ? DocumentLine::where('document_id', $offer->id)->whereNotNull('journey_section_id')->pluck('journey_section_id')->unique()->flip()
            : collect();

        return JourneySection::where('journey_id', $journey->id)->with('vehicles')->orderBy('position')->get()
            ->map(function (JourneySection $s) use ($withLines, $offer) {
                if ($s->isIncluded()) {
                    // Hat keine eigene Position: Im Entwurf zählt er zur Hin- und Rückfahrt, ein festgeschriebener Beleg nennt ihn oder nicht
                    $known = $offer !== null && ($offer->isDraft() || in_array($s->id, array_column($offer->tour_snapshot['sections'] ?? [], 'section_id'), true));

                    return ['id' => $s->id, 'state' => $s->isUnpriced() ? 'ohne_preis' : ($known ? 'aktuell' : 'neu')];
                }
                $priced = $offer?->section_signatures[$s->id] ?? null;
                $state = match (true) {
                    // Ohne Kilometer käme nur ein sinnloser Mindestpreis heraus: Solche Strecken werden nie gerechnet
                    ! $withLines->has($s->id) => $s->isUnpriced() ? 'ohne_preis' : 'neu',
                    $priced === null => 'von_hand',
                    $priced !== $this->quotes->signature($s) => $s->isByHand() && ! $s->isCollected() ? 'von_hand' : ($s->isUnpriced() ? 'ohne_preis' : 'geaendert'),
                    default => 'aktuell',
                };

                return ['id' => $s->id, 'state' => $state];
            })->all();
    }

    /**
     * Die nächste Aktion ausführen (siehe oben). `$type` zählt nur, solange es noch keinen Beleg gibt.
     *
     * @return array{id: string, created: bool, updated: list<string>} `updated`: Titel der neu berechneten Strecken
     */
    public function quote(Journey $journey, DocumentType $type = DocumentType::Angebot): array
    {
        return DB::transaction(function () use ($journey, $type) {
            $this->journeys->assertActive($journey->id);
            if ($draft = $this->draft($journey)) {
                return $this->sync($journey, $draft);
            }
            if ($issued = $this->issued($journey)) {
                if ($issued->type === DocumentType::Auftragsbestaetigung) {
                    $this->fail($this->lock($journey));
                }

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

        $this->assertExcursionDays($sections);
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

        $this->assertExcursionDays(JourneySection::where('journey_id', $journey->id)->get());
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

    /** Einen Ausflug vor Ort fährt ein Bus, der dann am Reiseziel steht. Nach einer Änderung der Fahrten kann das anders sein. */
    private function assertExcursionDays(iterable $sections): void
    {
        $sections = collect($sections)->filter(fn (JourneySection $s) => $s->isCollected());
        foreach ($sections->filter(fn (JourneySection $s) => $s->kind === SectionKind::VorOrt) as $trip) {
            [$from, $to] = [$trip->start_on->toDateString(), $trip->endsOn()->toDateString()];
            foreach ($trip->busNumbers() as $bus) {
                if (! collect(JourneySection::stays($sections, $bus))->contains(fn (array $s) => $from >= $s['date_from'] && ($s['date_to'] === null || $to <= $s['date_to']))) {
                    $this->fail("„{$trip->title}“: Bus {$bus} steht am {$trip->start_on->format('d.m.Y')} nicht am Reiseziel. Bitte die Tage anpassen, oder den Ausflug entfernen und neu anlegen.");
                }
            }
        }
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
     * Strecke entfernen, mit ihren Positionen im Entwurf. Steht sie schon in einem festgeschriebenen Angebot, behält es seinen Stand.
     */
    public function removeSection(JourneySection $section): void
    {
        DB::transaction(function () use ($section) {
            $this->journeys->assertActive($section->journey_id);
            $issued = DocumentLine::where('journey_section_id', $section->id)
                ->whereHas('document', fn ($q) => $q->where('status', '!=', DocumentStatus::Entwurf->value))->exists();
            if ($issued && JourneySection::where('journey_id', $section->journey_id)->count() === 1) {
                $this->fail('Das ist die einzige Fahrt der Reise. Findet die Reise nicht statt, nehmen Sie „Reise absagen“.');
            }
            $this->assertEditable(Journey::findOrFail($section->journey_id));
            if ($section->isByRoute() && ! $section->isCollected() && JourneySection::where('journey_id', $section->journey_id)->count() === 1) {
                $this->fail('Eine Fahrt braucht mindestens einen Bus. Findet sie nicht statt, löschen Sie die Reise oder sagen sie ab.');
            }

            $drafts = Document::where('journey_id', $section->journey_id)->where('status', DocumentStatus::Entwurf->value)
                ->whereHas('lines', fn ($q) => $q->where('journey_section_id', $section->id))->get();
            foreach ($drafts as $draft) {
                $this->documents->removeSectionLines($draft, $section->id);
            }

            $journey = Journey::findOrFail($section->journey_id);
            $issued ? $section->delete() : $section->forceDelete();
            if ($section->isCollected()) {
                app(RideService::class)->settle($journey);

                return;
            }
            // Die Busse bleiben fortlaufend nummeriert
            foreach (JourneySection::where('journey_id', $journey->id)->where('pricing', 'strecke')->orderBy('bus_no')->get() as $i => $s) {
                $s->update(['bus_no' => $i + 1]);
            }
            $this->journeys->refreshDates($journey);
        });
    }

    /** @throws ValidationException */
    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['journey' => [$message]]);
    }
}
