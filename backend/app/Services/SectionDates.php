<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\SectionKind;
use App\Models\Document;
use App\Models\JourneySection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Hält Abreise und Rückkehr im Entwurf (Angebot oder Auftragsbestätigung) und das Datum der Strecken gleich, egal wo man es einträgt:
 *  - Reise mit EINER Strecke: Ihr Datum ist die Abreise.
 *  - Mehrere Strecken: Die Hinfahrt bekommt die Abreise, die Rückfahrt die Rückkehr. Fahrten vor Ort bleiben, wie sie sind.
 * Preise werden dabei nie neu gerechnet. Nur wenn das neue Datum einen anderen Preis ergäbe (Zuschlag), gilt die Strecke
 * gegenüber dem Angebot als „geändert“. Festgeschriebene Belege bleiben unverändert.
 */
class SectionDates
{
    public function __construct(private readonly QuoteService $quotes) {}

    /**
     * Vom Beleg an die Strecken. Ein Datum, das an der Strecke fehlt, wird immer ergänzt; ein vorhandenes nur ersetzt,
     * wenn es im Beleg gerade geändert wurde ($fromChanged / $toChanged).
     */
    public function fromDocument(Document $document, bool $fromChanged = false, bool $toChanged = false): void
    {
        [$from, $to] = [$document->service_date_from, $document->service_date_to];
        $sections = $this->sections($document->journey_id);
        if ($sections->contains(fn (JourneySection $s) => $s->isCollected())) {
            // Bei einer Reise stehen die Tage an ihren Fahrten
            return;
        }
        $single = $sections->count() === 1;
        // Nach Strecke: Der erste Bus fährt an der Abreise los, die übrigen behalten ihren Abstand dazu
        $first = $sections->where('pricing', 'strecke')->pluck('start_on')->filter()->min();

        foreach ($sections as $section) {
            [$date, $changed] = match (true) {
                $first !== null && $from !== null && $section->start_on !== null => [$from->copy()->addDays((int) $first->diffInDays($section->start_on)), $fromChanged],
                $single, $section->kind === SectionKind::Hinfahrt => [$from, $fromChanged],
                $section->kind === SectionKind::Rueckfahrt => [$to?->copy()->subDays($this->days($section) - 1), $toChanged],
                default => [null, false],
            };
            if ($date === null || ($section->start_on !== null && ! $changed) || $section->start_on?->isSameDay($date)) {
                continue;
            }
            $this->move($document, $section, $date);
        }
    }

    /** Eine neue Strecke ohne Datum übernimmt es aus dem Entwurf (nur Hinfahrt und Rückfahrt). */
    public function fillNew(JourneySection $section): void
    {
        $draft = $section->start_on === null ? $this->planningDraft($section->journey_id) : null;
        $date = match ($draft === null ? null : $section->kind) {
            SectionKind::Hinfahrt => $draft->service_date_from,
            SectionKind::Rueckfahrt => $draft->service_date_to?->copy()->subDays($this->days($section) - 1),
            default => null,
        };
        if ($date !== null) {
            $section->forceFill(['start_on' => $date->toDateString()])->save();
        }
    }

    /** Von der Strecke an den Entwurf, nachdem ihr Datum eingetragen oder geändert wurde. */
    public function toDraft(JourneySection $section): void
    {
        $draft = $this->planningDraft($section->journey_id);
        if ($draft === null || $section->start_on === null) {
            return;
        }

        if ($section->isByRoute() || $section->isCollected()) {
            $buses = $this->sections($section->journey_id)->whereNotNull('start_on');
            $draft->fill(['service_date_from' => $buses->toBase()->pluck('start_on')->min(), 'service_date_to' => $buses->toBase()->map(fn (JourneySection $s) => $s->endsOn())->max()])->save();

            return;
        }

        $single = $this->sections($section->journey_id)->count() === 1;
        $end = $section->start_on->copy()->addDays($this->days($section) - 1);
        if ($single && $draft->service_date_from && $draft->service_date_to && app(JourneyPlanner::class)->pricedByHand($section)) {
            // Preis von Hand: Wie lange die Reise dauert, steht im Beleg. Eine kürzere Strecke verkürzt sie nicht.
            $end = $end->max($section->start_on->copy()->addDays((int) $draft->service_date_from->diffInDays($draft->service_date_to)));
        }
        $dates = match (true) {
            $single => ['service_date_from' => $section->start_on, 'service_date_to' => $end],
            $section->kind === SectionKind::Hinfahrt => ['service_date_from' => $section->start_on],
            $section->kind === SectionKind::Rueckfahrt => ['service_date_to' => $end],
            default => [],
        };
        if ($dates !== []) {
            $draft->fill($dates)->save();
        }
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

    private function days(JourneySection $section): int
    {
        return max(1, (int) ($section->tour_data['days'] ?? $section->days ?? 1));
    }

    /** @return Collection<int, JourneySection> */
    private function sections(string $journeyId): Collection
    {
        return JourneySection::where('journey_id', $journeyId)->with('vehicles')->orderBy('position')->get();
    }

    private function planningDraft(string $journeyId): ?Document
    {
        return Document::where('journey_id', $journeyId)
            ->whereIn('type', [DocumentType::Angebot->value, DocumentType::Auftragsbestaetigung->value])->where('status', DocumentStatus::Entwurf->value)
            ->orderByDesc('created_at')->orderByDesc('id')->first();
    }
}
