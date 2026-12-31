<?php

namespace App\Services;

use App\Enums\SectionKind;
use App\Enums\VehicleType;
use App\Models\Journey;
use App\Models\JourneySection;
use App\Support\PlaceName;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Die Fahrten einer Reise: sammeln, ändern, entfernen, bis der Kunde zugesagt hat (docs/fachlich/ablauf-fahrten.md, Abschnitt 4).
 *
 * Jede Fahrt hat einen Festpreis oder wird nach Strecke abgerechnet. Die Busse sind über die ganze Reise nummeriert: „Bus 1“ ist in jeder
 * Fahrt derselbe. Fährt ein Bus einen Ausflug, der auch hin und zurück fährt, gehört der Ausflug zu dieser Fahrt und hat keinen eigenen Preis.
 * Ein Bus, der dann nicht am Reiseziel steht, kommt vom Betriebshof: Das ist kein Ausflug vor Ort, sondern eine Fahrt wie jede andere.
 */
class RideService
{
    /** Auswahl in der Oberfläche => Art und „nur eine Richtung“ */
    public const WAYS = [
        'hin_rueck' => [SectionKind::Hinfahrt, false],
        'hin' => [SectionKind::Hinfahrt, true],
        'rueck' => [SectionKind::Rueckfahrt, true],
        'vor_ort' => [SectionKind::VorOrt, false],
    ];

    private const MAX_BUSES = 20;

    public function __construct(private readonly JourneyPlanner $planner, private readonly JourneyService $journeys) {}

    /**
     * @param  array<string, mixed>  $data  geprüfte Eingabe (RideController)
     * @return JourneySection die Fahrt, nach Strecke die ihres ersten Busses
     */
    public function add(string $journeyId, array $data): JourneySection
    {
        return DB::transaction(function () use ($journeyId, $data) {
            $journey = $this->open($journeyId);
            if ($journey->sections()->whereNull('ride_id')->exists()) {
                $this->fail('Das ist eine einzelne Fahrt, dazu gibt es keine weitere. Eine zusätzliche Fahrt legen Sie als neue Fahrt an.');
            }
            $buses = $this->chosenBuses($journey, $data);
            $data['way'] = $this->way($journey, array_keys($buses), $data);
            [$kind, $oneWay] = self::WAYS[$data['way']];
            $common = $this->common($data) + ['kind' => $kind, 'one_way' => $oneWay, 'ride_id' => (string) Str::uuid()];

            $home = $kind === SectionKind::VorOrt ? $this->home($journey, array_keys($buses), $data) : null;
            $pricing = $home['pricing'] ?? $data['pricing'] ?? null;
            if ($pricing === null) {
                $this->fail('Bitte wählen, wie die Fahrt abgerechnet wird.', 'billing');
            }
            if ($home === null && $pricing === 'fest' && blank($data['price'] ?? null)) {
                $this->fail('Bitte den vereinbarten Preis angeben.', 'price');
            }

            $this->assertSamePricing($journey, $data['way'], array_keys($buses), $pricing);
            $position = (int) JourneySection::withTrashed()->where('journey_id', $journey->id)->max('position');
            $first = null;
            foreach ($pricing === 'strecke' ? array_keys($buses) : [null] as $bus) {
                $section = $journey->sections()->create($common + ['position' => ++$position, 'pricing' => $pricing] + ($bus === null
                    ? ['buses' => $buses, 'price' => $home === null ? $data['price'] : null] : ['bus_no' => $bus]));
                $this->saveVehicles($section, $bus === null ? $buses : [$bus => $buses[$bus]]);
                $first ??= $section;
            }
            $this->settle($journey);

            return $first;
        });
    }

    /** Eine Fahrt mit Festpreis ändern. Nach Strecke ändert man die geplante Strecke. */
    public function update(JourneySection $section, array $data): void
    {
        DB::transaction(function () use ($section, $data) {
            $journey = $this->open($section->journey_id);
            $section = JourneySection::findOrFail($section->id);
            if (! $section->isCollected() || ! $section->isFixedPrice()) {
                $this->fail('Diese Fahrt ändern Sie in der Streckenplanung.');
            }
            $buses = $this->chosenBuses($journey, $data);
            $data['way'] = $this->way($journey, array_keys($buses), $data, $section->id);
            [$kind, $oneWay] = self::WAYS[$data['way']];
            $common = $this->common($data);
            $home = $kind === SectionKind::VorOrt ? $this->home($journey, array_keys($buses), $data, $section->id) : null;
            if (($home['pricing'] ?? null) === 'strecke') {
                $this->fail('Dieser Bus wird nach Strecke abgerechnet, der Ausflug hat einen Festpreis. Bitte entfernen Sie den Ausflug und legen ihn neu an.', 'bus_numbers');
            }
            if ($home === null && blank($data['price'] ?? null)) {
                $this->fail('Bitte den vereinbarten Preis angeben.', 'price');
            }
            $this->assertSamePricing($journey, $data['way'], array_keys($buses), 'fest', $section->id);
            $section->update($common + ['kind' => $kind, 'one_way' => $oneWay, 'buses' => $buses, 'price' => $home === null ? $data['price'] : null]);
            $this->saveVehicles($section, $buses);
            $this->settle($journey);
        });
    }

    /** Nach jeder Änderung: Busse ohne Lücke nummerieren, Fahrten ordnen, Reisetage übernehmen. */
    public function settle(Journey $journey): void
    {
        $sections = JourneySection::where('journey_id', $journey->id)->get();
        $numbers = $sections->flatMap(fn (JourneySection $s) => $s->busNumbers())->unique()->sort()->values();
        $new = $numbers->mapWithKeys(fn (int $old, int $i) => [$old => $i + 1]);
        foreach ($sections as $s) {
            $s->isByRoute() ? $s->bus_no = $new[$s->bus_no] : $s->buses = collect($s->buses)->mapWithKeys(fn ($type, $no) => [$new[$no] => $type])->all();
            $s->save();
        }

        $rank = [SectionKind::Hinfahrt->value => 0, SectionKind::VorOrt->value => 1, SectionKind::Rueckfahrt->value => 2];
        $sorted = $sections->sortBy(fn (JourneySection $s) => sprintf('%s|%d|%05d|%03d', $s->start_on?->toDateString(), $rank[$s->kind->value], $s->position, $s->bus_no))->values();
        if ($sorted->pluck('id')->all() !== $sections->sortBy('position')->pluck('id')->values()->all()) {
            // Je Reise gibt es jede Stelle nur einmal, auch bei entfernten Fahrten: hinten neu nummerieren
            $position = (int) JourneySection::withTrashed()->where('journey_id', $journey->id)->max('position');
            foreach ($sorted as $s) {
                $s->forceFill(['position' => ++$position])->save();
            }
        }
        if ($first = $sections->firstWhere('start_on', '!=', null)) {
            app(SectionDates::class)->toDraft($first);
        }
        $this->journeys->refreshDates($journey->fresh());
    }

    /**
     * Alle Busse der Reise für die Auswahl. `stays`: wann der Bus am Reiseziel steht (JourneySection::stays).
     *
     * @param  Collection<int, JourneySection>  $sections
     * @return list<array{no: int, type: ?string, type_label: ?string, stays: list<array<string, mixed>>}>
     */
    public function buses(Collection $sections): array
    {
        $buses = [];
        foreach ($sections->filter(fn (JourneySection $s) => $s->isCollected()) as $s) {
            foreach ($s->busTypes() as $no => $type) {
                $buses[$no] ??= ['no' => $no, 'type' => $type, 'type_label' => $type === null ? null : VehicleType::from($type)->label(), 'stays' => JourneySection::stays($sections, $no)];
            }
        }
        ksort($buses);

        return array_values($buses);
    }

    // ---------- intern ----------

    private function open(string $journeyId): Journey
    {
        $this->journeys->assertActive($journeyId);
        $this->planner->assertEditable($journey = Journey::lockForUpdate()->findOrFail($journeyId));

        return $journey;
    }

    /** @return array<string, mixed> */
    private function common(array $data): array
    {
        $destination = trim($data['destination']);
        $town = PlaceName::town($destination);

        return [
            'title' => mb_substr(match ($data['way']) {
                'rueck' => "Rückfahrt nach {$town}",
                'vor_ort' => "Ausflug nach {$town}",
                default => "Fahrt nach {$town}",
            }, 0, 150),
            'pickup_place' => trim($data['pickup_place']), 'destination' => $destination, 'abroad' => (bool) $data['abroad'], 'start_on' => $data['date_from'],
            'days' => (int) Carbon::parse($data['date_from'])->diffInDays(Carbon::parse($data['date_to'])) + 1,
        ];
    }

    /** Vorhandene Busse und zusätzliche mit der nächsten freien Nummer. @return array<int, ?string> Nummer => Fahrzeugtyp */
    private function chosenBuses(Journey $journey, array $data): array
    {
        $known = collect($this->buses($journey->sections()->with('vehicles')->get()))->pluck('type', 'no');
        $chosen = array_map(intval(...), $data['bus_numbers'] ?? []);
        if (array_diff($chosen, $known->keys()->all()) !== []) {
            $this->fail('Die Busse der Reise haben sich geändert. Bitte die Seite neu laden.', 'bus_numbers');
        }
        $extra = (int) ($data['new_buses'] ?? 0);
        if ($chosen === [] && $extra === 0) {
            $this->fail('Bitte wählen, welcher Bus fährt.', 'bus_numbers');
        }
        if ($known->count() + $extra > self::MAX_BUSES) {
            $this->fail('Eine Reise hat höchstens '.self::MAX_BUSES.' Busse.', 'new_buses');
        }
        if ($extra > 0 && blank($data['vehicle_type'] ?? null)) {
            $this->fail('Bitte den Fahrzeugtyp wählen.', 'vehicle_type');
        }
        $buses = $known->only($chosen)->all();
        $last = (int) $known->keys()->max();
        for ($i = 1; $i <= $extra; $i++) {
            $buses[$last + $i] = $data['vehicle_type'];
        }
        ksort($buses);

        return $buses;
    }

    /**
     * Steht keiner dieser Busse dann am Reiseziel, kommt er vom Betriebshof und fährt dorthin zurück: hin und zurück wie jede Fahrt.
     *
     * @param  list<int>  $numbers
     */
    private function way(Journey $journey, array $numbers, array $data, ?string $except = null): string
    {
        return $data['way'] === 'vor_ort' && array_filter($this->staysOf($journey, $numbers, $data, $except)) === [] ? 'hin_rueck' : $data['way'];
    }

    /**
     * Die Hin- und Rückfahrt, zu der ein Ausflug mit diesen Bussen gehört; null: eigene Abrechnung (hin und zurück getrennt).
     *
     * @param  list<int>  $numbers
     * @return array<string, mixed>|null
     */
    private function home(Journey $journey, array $numbers, array $data, ?string $except = null): ?array
    {
        $stays = collect($this->staysOf($journey, $numbers, $data, $except));
        if ($stays->contains(null)) {
            $this->fail('Ein Teil dieser Busse steht schon am Reiseziel, ein anderer kommt vom Betriebshof. Bitte legen Sie die Fahrt für sie getrennt an.', 'bus_numbers');
        }
        if ($stays->unique(fn (array $s) => $s['home'] ? $s['pricing'] : '')->count() > 1) {
            $this->fail('Diese Busse werden verschieden abgerechnet. Bitte legen Sie den Ausflug für jeden Bus einzeln an.', 'bus_numbers');
        }

        return $stays->first()['home'] ? $stays->first() : null;
    }

    /** Je Bus der Aufenthalt am Reiseziel, in den der Ausflug fällt. @return array<int, ?array<string, mixed>> */
    private function staysOf(Journey $journey, array $numbers, array $data, ?string $except): array
    {
        $sections = $journey->sections()->get()->where('id', '!=', $except);

        return collect($numbers)->mapWithKeys(fn (int $no) => [$no => collect(JourneySection::stays($sections, $no))
            ->first(fn (array $s) => $data['date_from'] >= $s['date_from'] && ($s['date_to'] === null || $data['date_to'] <= $s['date_to']))])->all();
    }

    /** Der km-Stand läuft über den Ausflug durch: Hin- und Rückfahrt und Ausflug desselben Busses haben deshalb dieselbe Abrechnung. */
    private function assertSamePricing(Journey $journey, string $way, array $numbers, string $pricing, ?string $except = null): void
    {
        $trip = $way !== 'hin_rueck' ? null : $journey->sections()->get()->first(fn (JourneySection $s) => $s->id !== $except && $s->isCollected()
            && $s->kind === SectionKind::VorOrt && $s->pricing !== $pricing && array_intersect($s->busNumbers(), $numbers) !== []);
        if ($trip !== null) {
            $this->fail("„{$trip->title}“ mit demselben Bus wird anders abgerechnet. Bitte entfernen Sie den Ausflug und legen ihn danach neu an.", 'billing');
        }
    }

    /** @param  array<int, ?string>  $buses */
    private function saveVehicles(JourneySection $section, array $buses): void
    {
        $section->vehicles()->delete();
        foreach (collect($buses)->groupBy(fn ($type) => (string) $type) as $type => $same) {
            $section->vehicles()->create(['vehicle_type' => $type ?: null, 'vehicle_count' => $same->count()]);
        }
    }

    private function fail(string $message, string $field = 'journey'): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
