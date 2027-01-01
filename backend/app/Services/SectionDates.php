<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\Document;
use App\Models\JourneySection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Hält Abreise und Rückkehr im Entwurf (Angebot oder Auftragsbestätigung) und das Datum der Strecken gleich, egal wo man es einträgt:
 *  - Einzelne Fahrt: Ihr Datum ist die Abreise. Fahren mehrere Busse nach Strecke, behalten sie ihren Abstand zum ersten.
 *  - Reise: Die Tage stehen an ihren Fahrten, der Entwurf übernimmt den ersten und den letzten.
 * Preise werden dabei nie neu gerechnet. Nur wenn das neue Datum einen anderen Preis ergäbe (Zuschlag), gilt die Strecke
 * gegenüber dem Angebot als „geändert“. Festgeschriebene Belege bleiben unverändert.
 */
class SectionDates
{
    public function __construct(private readonly QuoteService $quotes) {}

    /**
     * Vom Beleg an die Strecken. Ein Datum, das an der Strecke fehlt, wird immer ergänzt; ein vorhandenes nur ersetzt,
     * wenn es im Beleg gerade geändert wurde ($fromChanged).
     */
    public function fromDocument(Document $document, bool $fromChanged = false): void
    {
        $from = $document->service_date_from;
        $sections = $this->sections($document->journey_id);
        if ($sections->contains(fn (JourneySection $s) => $s->isCollected())) {
            // Bei einer Reise stehen die Tage an ihren Fahrten
            return;
        }
        // Nach Strecke: Der erste Bus fährt an der Abreise los, die übrigen behalten ihren Abstand dazu
        $first = $sections->where('pricing', 'strecke')->pluck('start_on')->filter()->min();

        foreach ($sections as $section) {
            $date = $first !== null && $section->start_on !== null ? $from?->copy()->addDays((int) $first->diffInDays($section->start_on)) : $from;
            if ($date === null || ($section->start_on !== null && ! $fromChanged) || $section->start_on?->isSameDay($date)) {
                continue;
            }
            $this->move($document, $section, $date);
        }
    }

    /** Von der Strecke an den Entwurf, nachdem ihr Datum eingetragen oder geändert wurde. */
    public function toDraft(JourneySection $section): void
    {
        $draft = $this->planningDraft($section->journey_id);
        if ($draft === null || $section->start_on === null) {
            return;
        }

        $dated = $this->sections($section->journey_id)->whereNotNull('start_on')->toBase();
        $draft->fill(['service_date_from' => $dated->pluck('start_on')->min(), 'service_date_to' => $dated->map(fn (JourneySection $s) => $s->endsOn())->max()])->save();
    }

    /** Datum setzen. War die Strecke im Angebot aktuell und ändert sich ihr Preis nicht, bleibt sie aktuell. */
    private function move(Document $document, JourneySection $section, Carbon $date): void
    {
        $priced = $document->section_signatures[$section->id] ?? null;
        $current = $priced !== null && $priced === $this->quotes->signature($section);
        $before = $current ? $this->prices($section) : null;

        $section->forceFill(['start_on' => $date->toDateString()])->save();

        // Auch ohne bildbaren Preis (Strecke ohne Kilometer): Dann gäbe es nichts neu zu rechnen.
        if ($current && $before === $this->prices($section)) {
            $document->forceFill(['section_signatures' => [$section->id => $this->quotes->signature($section)] + $document->section_signatures])->save();
        }
    }

    /** @return list<array<int, string>>|null Menge, Preis und Steuersatz je Position; null, wenn kein Preis zu bilden ist */
    private function prices(JourneySection $section): ?array
    {
        try {
            return array_map(fn (array $l) => [(string) $l['quantity'], (string) $l['unit_price'], (string) $l['tax_rate']], $this->quotes->linesForSection($section));
        } catch (ValidationException) {
            return null;
        }
    }

    /** @return Collection<int, JourneySection> */
    private function sections(string $journeyId): Collection
    {
        return JourneySection::where('journey_id', $journeyId)->orderBy('position')->get();
    }

    private function planningDraft(string $journeyId): ?Document
    {
        return Document::where('journey_id', $journeyId)
            ->whereIn('type', [DocumentType::Angebot->value, DocumentType::Auftragsbestaetigung->value])->where('status', DocumentStatus::Entwurf->value)
            ->orderByDesc('created_at')->orderByDesc('id')->first();
    }
}
