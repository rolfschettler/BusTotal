<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Enums\GermanState;
use App\Enums\TripKind;
use App\Enums\VehicleType;
use App\Models\CompanySetting;
use App\Models\Document;
use App\Models\JourneySection;
use App\Models\PricingSetting;
use App\Models\Vehicle;
use App\Pricing\GermanHolidays;
use App\Pricing\PriceCalculator;
use App\Pricing\TourDay;
use App\Pricing\TourFigures;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Verbindet Streckenplanung, Preisfindung und Belege: aus den Kennzahlen einer geplanten Tour entsteht ein Angebot als Entwurf.
 * Die Module kennen sich nicht gegenseitig: Dieser Dienst reicht nur Zahlen und Positionen weiter.
 */
class QuoteService
{
    public function __construct(
        private readonly PriceCalculator $prices,
        private readonly DocumentService $documents,
        private readonly JourneyService $journeys,
    ) {}

    /**
     * @param  array{loaded_km: float, empty_km: float, drive_s: int, days: int, surcharge_percent?: float, label?: ?string, start_at?: ?string, end_at?: ?string, state?: ?string, vehicle_id?: ?string, trip_kind?: ?string}  $tour
     */
    public function draftFromTour(array $tour, ?string $customerId = null): Document
    {
        // Der Typ bestimmt die Preise: der gewählte Fahrzeugtyp, sonst der Typ des Fahrzeugs; nur der Typ geht weiter, nicht das Fahrzeug selbst.
        $vehicleType = VehicleType::tryFrom((string) ($tour['vehicle_type'] ?? ''))
            ?? (! empty($tour['vehicle_id']) ? Vehicle::withTrashed()->find($tour['vehicle_id'])?->type : null);
        $count = max(1, (int) ($tour['vehicle_count'] ?? 1));

        if (! empty($tour['start_at']) && ! empty($tour['end_at'])) {
            $tour['days'] = $this->daysAway((int) $tour['days'], $this->localDay($tour['start_at']), $this->localDay($tour['end_at']));
        }
        $lines = $this->priceLines($tour, $vehicleType);
        $this->assertKmPrice($lines);

        $label = trim((string) ($tour['label'] ?? ''));
        $from = ! empty($tour['start_at']) ? $this->localDay($tour['start_at'])->toDateString() : null;
        $to = ! empty($tour['end_at']) ? $this->localDay($tour['end_at'])->toDateString() : null;

        // Mit dem ersten Angebot entsteht das Reisevorhaben von selbst (Hinfahrt mit der gespeicherten Tour, falls es eine gibt).
        return DB::transaction(function () use ($customerId, $label, $from, $to, $lines, $tour, $vehicleType, $count) {
            $journey = $this->journeys->start($label, $customerId, $from, $to, $tour['trip_id'] ?? null, [['type' => $vehicleType, 'count' => 1]], $tour['tour'] ?? null);
            // Jeder Bus bekommt seine eigene Strecke, zuerst alle dieselbe
            $first = $journey->sections()->firstOrFail();
            $first->update(['pricing' => 'strecke', 'bus_no' => 1, 'abroad' => (bool) ($tour['abroad'] ?? false), 'one_way' => empty($tour['tour']['round_trip']),
                'start_on' => $from, 'surcharge_percent' => (float) ($tour['surcharge_percent'] ?? 0), 'drivers' => max(1, (int) ($tour['drivers'] ?? 1))]);
            if ($count > 1) {
                $this->journeys->copySection($first, [], $count - 1);
            }
            $sections = $journey->sections()->with('vehicles')->orderBy('position')->get();
            $lines = $sections->flatMap(fn (JourneySection $s) => $this->tagLines($lines, $s, $vehicleType, 1))->all();

            $document = $this->documents->createDraft(DocumentType::Angebot, [
                'customer_id' => $customerId,
                'subject' => $label !== '' ? mb_substr('Busfahrt '.$label, 0, 255) : 'Busfahrt',
                'service_date_from' => $from,
                'service_date_to' => $to ?? $from,
            ], $lines, $journey->id);

            // Stand der Berechnung festhalten: Die Strecken gelten danach als „aktuell“ gegenüber dem Angebot.
            $document->forceFill(['section_signatures' => $sections->mapWithKeys(fn (JourneySection $s) => [$s->id => $this->signature($s->fresh('vehicles'))])->all()])->save();

            return $document;
        });
    }

    /**
     * Die Kennzahlen einer Strecke für die Preisfindung: aus ihrer Kopie der Tour (`tour_data`), sonst aus den eigenen Angaben
     * (Fahrt vor Ort: der Bus ist schon da, keine Leerfahrt, Gelegenheitsverkehr). Datum und Zuschlag stehen an der Strecke.
     *
     * @return array<string, mixed>
     */
    public function sectionFigures(JourneySection $section): array
    {
        $td = $section->tour_data;
        // Ausflüge mit demselben Bus stehen im vorläufigen Preis der Hin- und Rückfahrt: Ihr km-Stand läuft durch
        foreach ($section->isByRoute() ? $section->excursions() : [] as $trip) {
            foreach (['loaded_km', 'empty_km', 'drive_s'] as $key) {
                $td[$key] = ($td[$key] ?? 0) + (float) ($trip->tour_data[$key] ?? $trip->{$key} ?? 0);
            }
        }

        $days = max(1, (int) ($td['days'] ?? 1));
        if ($section->isByRoute() && $section->start_on) {
            $days = $this->daysAway($days, $section->start_on, $section->endsOn());
        }

        return ($section->tour_data ? [
            'loaded_km' => (float) $td['loaded_km'], 'empty_km' => (float) $td['empty_km'], 'drive_s' => (int) $td['drive_s'],
            'days' => $days, 'trip_kind' => $td['trip_kind'] ?? null,
        ] : [
            'loaded_km' => (float) ($section->loaded_km ?? 0) + (float) ($td['loaded_km'] ?? 0), 'empty_km' => (float) ($td['empty_km'] ?? 0),
            'drive_s' => (int) (($section->drive_s ?? 0) + ($td['drive_s'] ?? 0)), 'days' => max(1, (int) ($section->days ?? 1)), 'trip_kind' => null,
        ]) + [
            'surcharge_percent' => (float) $section->surcharge_percent, 'state' => null,
            // Mittags gewählt, damit der Kalendertag in deutscher Zeit derselbe bleibt.
            'start_at' => $section->start_on ? $section->start_on->toDateString().'T12:00:00Z' : null,
        ] + ($section->isByRoute() && $section->start_on ? ['end_at' => $section->endsOn()->toDateString().'T12:00:00Z'] : [])
            // Nur bei zweien: Der Fingerabdruck der übrigen Strecken bleibt, wie er ist
            + ($section->drivers > 1 ? ['drivers' => $section->drivers] : []);
    }

    /**
     * Die Positionen einer Strecke mit den Preisen der Firma: je Fahrzeugtyp ihre Positionen, jede mal Anzahl der Fahrzeuge,
     * mit Zuordnung zu Strecke und Fahrzeugtyp. Fehlen Preise, gibt es eine Fehlermeldung und nichts wird angelegt.
     *
     * @return list<array<string, mixed>>
     */
    public function linesForSection(JourneySection $section): array
    {
        if ($section->isUnpriced() && $section->isCollected() && $section->isFixedPrice()) {
            throw ValidationException::withMessages(['journey' => ["Für „{$section->title}“ fehlt noch der Preis. Bitte auf der Reise bei dieser Fahrt eintragen."]]);
        }
        if ($section->isUnpriced()) {
            throw ValidationException::withMessages(['journey' => [$section->isByRoute()
                ? "Bus {$section->bus_no} hat noch keine Strecke. Bitte zuerst die Strecke planen oder von einem anderen Bus kopieren."
                : "Die Strecke „{$section->title}“ hat noch keine Kilometer. Bitte zuerst die Strecke planen, dann lässt sich der Preis rechnen."]]);
        }
        if ($section->isIncluded()) {
            return [];
        }
        if ($section->isCollected() && $section->isFixedPrice()) {
            return [$this->fixedPriceLine($section)];
        }
        $section->loadMissing('vehicles');
        $figures = $this->sectionFigures($section);
        $vehicles = $section->vehicles->isEmpty() ? collect([null]) : $section->vehicles;

        $lines = [];
        foreach ($vehicles as $v) {
            $type = $v?->vehicle_type;
            array_push($lines, ...$this->tagLines($this->priceLines($figures, $type), $section, $type, max(1, (int) ($v?->vehicle_count ?? 1))));
        }
        if ($section->isByRoute()) {
            $this->assertKmPrice($lines);
        }

        return $lines;
    }

    /** Fahrt einer Reise mit Festpreis: eine Position für alle ihre Busse. @return array<string, mixed> */
    private function fixedPriceLine(JourneySection $section): array
    {
        $count = count($section->busNumbers());
        $days = $section->start_on->format('d.m.Y').($section->endsOn()->isSameDay($section->start_on) ? '' : ' bis '.$section->endsOn()->format('d.m.Y'));

        return [
            'title' => $section->title, 'description' => implode(' · ', array_filter([$section->kindLabel(), DocumentService::busText($count), $days, $this->excursionNote($section)])),
            'quantity' => '1', 'unit' => 'pauschal', 'trip_kind' => TripKind::Gelegenheit->value, 'unit_price' => number_format($section->price, 2, '.', ''),
            'tax_rate' => PricingSetting::current()->taxRateFor(TripKind::Gelegenheit), 'tax_note' => null, 'journey_section_id' => $section->id, 'vehicle_type' => null,
        ];
    }

    /** „mit Ausflug nach Wismar“: Der Kunde sieht, was im Preis enthalten ist */
    private function excursionNote(JourneySection $section): string
    {
        $titles = $section->excursions()->pluck('title');

        return $titles->isEmpty() ? '' : 'einschließlich '.$titles->implode(', ');
    }

    /** Abgerechnet wird nach gefahrenen Kilometern: Ohne Preis je Kilometer geht das nicht. */
    private function assertKmPrice(array $lines): void
    {
        if (! in_array('km', array_column($lines, 'unit'), true)) {
            throw ValidationException::withMessages(['pricing' => ['Für diesen Fahrzeugtyp fehlt der Preis je Kilometer. Bitte unter Einstellungen › „Preise“ eintragen oder die Fahrt mit Festpreis anlegen.']]);
        }
    }

    /**
     * Fingerabdruck aller Eingaben, aus denen die Positionen der Strecke entstehen (Kennzahlen, Fahrzeuge, Datum, Zuschlag, Texte).
     * Ändert sich etwas davon, ist die Strecke gegenüber dem Angebot „geändert“.
     */
    public function signature(JourneySection $section): string
    {
        $section->loadMissing('vehicles');

        return hash('sha256', json_encode([
            $this->sectionFigures($section),
            $section->kind->value,
            $section->title,
            $section->vehicles->map(fn ($v) => [$v->vehicle_type?->value, (int) $v->vehicle_count])->sortBy(fn ($v) => $v[0])->values()->all(),
            ...($section->isByRoute() ? [$section->bus_no] : []),
            ...($section->isCollected() ? [$section->excursions()->map(fn (JourneySection $s) => [$s->id, $s->title])->all()] : []),
            ...($section->isCollected() && $section->isFixedPrice() ? [$section->price, $section->busNumbers(), $section->one_way, $section->endsOn()?->toDateString()] : []),
        ], JSON_UNESCAPED_UNICODE));
    }

    /**
     * Die Positionen für eine Tour und einen Fahrzeugtyp aus den Preisen der Firma.
     *
     * @return list<array<string, mixed>>
     */
    private function priceLines(array $tour, ?VehicleType $vehicleType): array
    {
        if (! PricingSetting::current()->hasAnyPrice($vehicleType)) {
            throw ValidationException::withMessages(['pricing' => ['In den Einstellungen sind noch keine Preise hinterlegt. Bitte zuerst unter „Preise“ eintragen.']]);
        }

        $lines = $this->prices->quote(new TourFigures(
            loadedKm: (float) $tour['loaded_km'],
            emptyKm: (float) $tour['empty_km'],
            driveSeconds: (int) $tour['drive_s'],
            days: max(1, (int) $tour['days']),
            surchargePercent: (float) ($tour['surcharge_percent'] ?? 0),
            vehicleType: $vehicleType,
            calendarDays: $this->calendarDays($tour),
            // Ohne Angabe: Gelegenheitsverkehr (Regelsatz). Linienverkehr und Schülerfahrt müssen gewählt werden.
            tripKind: TripKind::tryFrom((string) ($tour['trip_kind'] ?? '')) ?? TripKind::Gelegenheit,
            drivers: max(1, (int) ($tour['drivers'] ?? 1)),
        ));

        if ($lines === []) {
            throw ValidationException::withMessages(['pricing' => ['Mit den hinterlegten Preisen ergibt diese Tour keine Position.']]);
        }

        return $lines;
    }

    /**
     * Hängt die Positionen an ihren Abschnitt und Fahrzeugtyp. Mehrere gleiche Fahrzeuge: jede Position mal Anzahl. Die Beschreibung
     * nennt Abschnitt, Strecke und Fahrzeuge, damit jede Position auch im PDF und in der E-Rechnung für sich verständlich ist.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private function tagLines(array $lines, JourneySection $section, ?VehicleType $type, int $count): array
    {
        $note = trim($section->kindLabel().': '.$section->title).($section->isByRoute() ? " · Bus {$section->bus_no}" : '');
        if ($extra = $this->excursionNote($section)) {
            $note .= " · $extra";
        }
        if ($type !== null) {
            $note .= ' · '.($count > 1 ? "$count × " : '').$type->label();
        }

        return array_map(fn (array $l) => [
            'quantity' => $count > 1 ? rtrim(rtrim(number_format((float) $l['quantity'] * $count, 3, '.', ''), '0'), '.') : $l['quantity'],
            // Wie sich die Menge ergibt, steht vorn: So sieht man es auch in der zugeklappten Zeile
            'description' => ($l['description'] ? $l['description'].' · ' : '').$note,
            'journey_section_id' => $section->id,
            'vehicle_type' => $type?->value,
        ] + $l, $lines);
    }

    /**
     * Tage für Tagespauschale und Übernachtung: von der Abfahrt bis zur Rückkehr, auch die Tage, an denen der Bus am Ziel steht.
     * Die Streckenplanung zählt nur Tage, an denen gefahren wird.
     */
    private function daysAway(int $drivingDays, Carbon $from, Carbon $to): int
    {
        return max(1, $drivingDays, (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1);
    }

    /** Der Kalendertag eines Zeitpunkts in deutscher Zeit (der Browser sendet UTC: 00:30 Uhr hier ist dort noch der Vortag). */
    private function localDay(string $at): Carbon
    {
        return Carbon::parse($at)->setTimezone('Europe/Berlin')->startOfDay();
    }

    /**
     * Die Kalendertage der Tour vom Start- bis zum Endtag mit Samstag, Sonntag und Feiertag. Ohne Starttermin gibt es keine Tage.
     * Das Bundesland der Feiertage kommt aus der Tour, sonst vom Betriebssitz; ohne beides zählen nur Samstag und Sonntag.
     *
     * @return list<TourDay>
     */
    private function calendarDays(array $tour): array
    {
        if (empty($tour['start_at'])) {
            return [];
        }

        $first = $this->localDay($tour['start_at']);
        // Ohne Endzeit rechnen wir mit den Einsatztagen; ein Ende vor dem Start zählt nicht.
        $last = ! empty($tour['end_at']) ? $this->localDay($tour['end_at']) : $first->copy()->addDays(max(1, (int) $tour['days']) - 1);
        if ($last->lt($first)) {
            $last = $first->copy();
        }

        $state = GermanState::tryFrom((string) ($tour['state'] ?? '')) ?? GermanState::tryFrom((string) CompanySetting::current()->state);

        $days = [];
        for ($d = $first->copy(); $d->lte($last) && count($days) < 62; $d->addDay()) {
            $days[] = new TourDay($d->toDateString(), $d->isSaturday(), $d->isSunday(), $state ? GermanHolidays::name($d, $state) : null);
        }

        return $days;
    }
}
