<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Enums\TripKind;
use App\Models\Document;
use App\Models\JourneySection;
use App\Models\Trip;

/**
 * Hält beim Festschreiben die Fahrtbeschreibung eines Belegs fest: je Strecke Halte, Kilometer, Zeiten und Fahrzeuge, so wie sie in
 * diesem Moment im Tour-Archiv stehen. Der Beleg zeigt später genau das, auch wenn die Tour im Archiv geändert oder gelöscht wird.
 *
 * Folgebelege übernehmen den Stand ihres Vorgängers (die Auftragsbestätigung beschreibt, was angeboten wurde); nur Strecken, die
 * der Vorgänger nicht kannte, werden neu aus dem Archiv gelesen. Der Linienzug gehört nicht dazu (zu groß, für den Beleg ohne Wert).
 */
class TourSnapshotService
{
    /** Belegarten mit Fahrtbeschreibung: Anzahlung und Storno haben keine. */
    private const TYPES = [DocumentType::Angebot, DocumentType::Auftragsbestaetigung, DocumentType::Rechnung];

    /** @return array{created_at: string, sections: list<array<string, mixed>>}|null */
    public function build(Document $document): ?array
    {
        if (! in_array($document->type, self::TYPES, true)) {
            return null;
        }

        $document->loadMissing('lines');
        $ids = $document->lines->pluck('journey_section_id')->filter()->unique()->values()->all();
        if ($ids === []) {
            return null;
        }

        // Ausflüge ohne eigene Position gehören zur Beschreibung ihrer Hin- und Rückfahrt
        $included = JourneySection::whereIn('id', $ids)->get()->flatMap(fn (JourneySection $s) => $s->excursions()->modelKeys())->unique()->all();
        $ids = array_values(array_unique([...$ids, ...$included]));

        $known = collect($document->source?->tour_snapshot['sections'] ?? [])->keyBy('section_id');
        $sections = JourneySection::withTrashed()->with(['vehicles', 'trip.stops'])->whereIn('id', $ids)->orderBy('position')->get();

        return [
            'created_at' => now()->toIso8601String(),
            'sections' => $sections->map(function (JourneySection $section) use ($known, $document, $included) {
                // Welche Fahrzeugtypen dieser Strecke stehen wirklich in den Positionen dieses Belegs?
                $types = $document->lines->where('journey_section_id', $section->id)->pluck('vehicle_type')->unique()->all();

                // Neu berechnet (etwa beim neuen Angebot): die Strecke, wie sie jetzt ist. Sonst gilt, was der Vorgänger beschrieben hat.
                $priced = $document->section_signatures[$section->id] ?? null;
                $fresh = $priced !== null && $priced === app(QuoteService::class)->signature($section);
                $entry = ($fresh ? null : $known->get($section->id)) ?? $this->fromArchive($section);
                // Ohne Route gelten die Orte der Strecke, wie sie jetzt sind: Sie tragen keinen Preis
                if (($entry['trip'] ?? null) === null) {
                    $entry = array_merge($entry, ['pickup_place' => $section->pickup_place, 'destination' => $section->destination]);
                }
                if ($section->isFixedPrice()) {
                    $entry = ['pricing' => 'fest', 'one_way' => $section->one_way, 'abroad' => $section->abroad, 'kind_label' => $section->kindLabel(), 'title' => $section->title] + $entry;
                }
                if ($section->isByRoute()) {
                    $entry = ['pricing' => 'strecke', 'one_way' => $section->one_way, 'abroad' => $section->abroad, 'bus_no' => $section->bus_no] + $entry;
                }
                if ($section->isCollected()) {
                    $in = in_array($section->id, $included, true);
                    // Mehrere Fahrten an verschiedenen Tagen: Der Kunde muss sehen, welche wann ist
                    $entry = ['date_from' => $section->start_on?->toDateString(), 'date_to' => $section->endsOn()?->toDateString()] + $entry;
                    // Geht ein enthaltener Ausflug ins Ausland, stehen die Grenzen im Auftrag der Hin- und Rückfahrt
                    $entry = ['included' => $in, 'abroad' => ! $in && ($section->abroad || $section->excursions()->contains('abroad', true))] + $entry;
                }
                $entry['vehicles'] = $section->vehicles
                    // Positionen ohne Fahrzeugtyp (Preis von Hand) gelten für alle Busse der Strecke
                    ->filter(fn ($v) => $section->isByHand() || $types === [] || $types === [null] || in_array($v->vehicle_type?->value, $types, true))
                    ->map(fn ($v) => ['type' => $v->vehicle_type?->value, 'label' => $v->vehicle_type?->label(), 'count' => $v->vehicle_count])
                    ->values()->all();

                return $entry;
            })->values()->all(),
        ];
    }

    /** Die Strecke, wie sie jetzt ist. @return array<string, mixed> */
    public function fromArchive(JourneySection $section): array
    {
        return [
            'section_id' => $section->id,
            'kind' => $section->kind->value,
            'kind_label' => $section->kindLabel(),
            'title' => $section->title,
            // Die Kopie der Strecke (entstand mit dem Angebot); nur ältere Strecken ohne Kopie lesen noch das Archiv
            'trip' => $section->tour_data ?? ($section->trip ? $this->tripData($section->trip) : null),
            // Strecke ohne Tour (etwa eine Fahrt vor Ort): Kilometer, Fahrzeit und Tage, wie sie eingegeben wurden
            'own' => $section->ownFigures(),
        ];
    }

    /**
     * Die Kopie einer berechneten Tour, die NICHT im Archiv steht (Angebot direkt aus der Streckenplanung): gleiche Form wie
     * tripData(), aus den geprüften Angaben der Anfrage. So muss ein Angebot nichts im Tour-Archiv anlegen.
     *
     * @param  array<string, mixed>  $t
     * @return array<string, mixed>
     */
    public function fromRequest(array $t, string $fallbackTitle): array
    {
        $kind = TripKind::tryFrom((string) ($t['trip_kind'] ?? '')) ?? TripKind::Gelegenheit;

        return [
            'title' => mb_substr(trim((string) ($t['title'] ?? '')) ?: $fallbackTitle, 0, 150),
            'trip_kind' => $kind->value,
            'trip_kind_label' => $kind->label(),
            'loaded_km' => (float) $t['loaded_km'],
            'empty_km' => (float) $t['empty_km'],
            'drive_s' => (int) $t['drive_s'],
            'elapsed_s' => (int) ($t['elapsed_s'] ?? $t['drive_s']),
            'days' => max(1, (int) $t['days']),
            'round_trip' => (bool) ($t['round_trip'] ?? false),
            'stops' => array_map(fn (array $s) => [
                'label' => (string) $s['label'], 'dwell_minutes' => (int) ($s['dwell_minutes'] ?? 0), 'driver_free' => (bool) ($s['driver_free'] ?? false),
            ], $t['stops'] ?? []),
            'legs' => array_map(fn (array $l) => [
                'from' => (string) $l['from'], 'to' => (string) $l['to'],
                'distance_m' => (int) $l['distance_m'], 'duration_s' => (int) $l['duration_s'], 'empty' => (bool) ($l['empty'] ?? false),
            ], $t['legs'] ?? []),
        ];
    }

    /** Die Tour als Kopie: Halte, Kilometer, Zeiten, Teilstrecken (ohne Linienzug). @return array<string, mixed> */
    public function tripData(Trip $trip): array
    {
        $trip->loadMissing('stops');

        return [
            'title' => $trip->title,
            'trip_kind' => $trip->trip_kind->value,
            'trip_kind_label' => $trip->trip_kind->label(),
            'loaded_km' => $trip->loaded_km,
            'empty_km' => $trip->empty_km,
            'drive_s' => $trip->drive_s,
            'elapsed_s' => $trip->elapsed_s,
            'days' => $trip->days,
            'round_trip' => $trip->round_trip,
            'stops' => $trip->stops->map(fn ($s) => ['label' => $s->label, 'dwell_minutes' => $s->dwell_minutes, 'driver_free' => $s->driver_free])->all(),
            // Teilstrecken der berechneten Route (Von, Nach, Länge, Dauer, Leerfahrt); ohne gespeicherte Route leer
            'legs' => collect($trip->route['legs'] ?? [])->map(fn ($l) => [
                'from' => $l['from']['label'] ?? '', 'to' => $l['to']['label'] ?? '',
                'distance_m' => (int) ($l['distance_m'] ?? 0), 'duration_s' => (int) ($l['duration_s'] ?? 0), 'empty' => (bool) ($l['empty'] ?? false),
            ])->all(),
        ];
    }
}
