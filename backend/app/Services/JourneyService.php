<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Enums\Role;
use App\Enums\SectionKind;
use App\Enums\TripOrderStatus;
use App\Enums\VehicleType;
use App\Models\Document;
use App\Models\Journey;
use App\Models\JourneySection;
use App\Models\Trip;
use App\Models\TripOrder;
use App\Support\PlaceName;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reisevorhaben: entstehen automatisch mit dem ersten Angebot aus der Streckenplanung, niemand legt sie von Hand an.
 * Der Dienst hält nur die Klammer (Kunde, Titel, Zeitraum, Abschnitte); Summen und Stand werden aus den Belegen abgeleitet.
 */
class JourneyService
{
    public function __construct(
        private readonly TourSnapshotService $snapshots,
        private readonly SectionPlanService $plans,
        private readonly PaymentService $payments,
    ) {}

    /**
     * Eine abgesagte Reise wird nicht weiter geplant. Innerhalb einer Transaktion aufrufen: Die Reise wird gesperrt, damit eine
     * gleichzeitige Absage nicht dazwischenkommt.
     */
    public function assertActive(?string $journeyId, string $field = 'journey'): void
    {
        if ($journeyId !== null && Journey::whereKey($journeyId)->lockForUpdate()->first()?->isCancelled()) {
            throw ValidationException::withMessages([$field => ['Diese Reise ist abgesagt. Nehmen Sie zuerst auf der Reise die Absage zurück.']]);
        }
    }

    /** Stand der Reise: „abgesagt“, „abgeschlossen“ oder „laufend“. */
    public function state(Journey $journey): string
    {
        return match (true) {
            $journey->isCancelled() => 'abgesagt',
            Journey::query()->completed()->whereKey($journey->id)->exists() => 'abgeschlossen',
            default => 'laufend',
        };
    }

    /** @return array{state: string, cancelled_on: ?string, cancel_reason: ?string} */
    private function stateFields(Journey $journey): array
    {
        return ['state' => $this->state($journey), 'cancelled_on' => $journey->cancelled_on?->toDateString(), 'cancel_reason' => $journey->cancel_reason];
    }

    /**
     * Legt ein Reisevorhaben mit seinem ersten Abschnitt (Hinfahrt) an.
     *
     * @param  ?VehicleType  $type  Fahrzeugtyp des ersten Busses
     * @param  array<string, mixed>|null  $tour  berechnete Tour ohne Archiv-Eintrag (nur wenn $tripId fehlt), siehe TourSnapshotService::fromRequest
     */
    public function start(string $title, ?string $customerId, ?string $dateFrom, ?string $dateTo, ?string $tripId, ?VehicleType $type = null, ?array $tour = null): Journey
    {
        return DB::transaction(function () use ($title, $customerId, $dateFrom, $dateTo, $tripId, $type, $tour) {
            $title = mb_substr(trim($title) !== '' ? trim($title) : 'Reise', 0, 150);
            $journey = Journey::create(['title' => $title, 'customer_id' => $customerId, 'date_from' => $dateFrom, 'date_to' => $dateTo]);
            // Die Strecke heißt wie ihre Tour (wie jede weitere Strecke); ohne gespeicherte Tour wie die Reise.
            // Mit der Tour entsteht auch die eigene Kopie der Strecke: Das Archiv ist danach nur noch Vorlage (siehe tour_data).
            $trip = $tripId ? Trip::with('stops')->find($tripId) : null;
            $journey->sections()->create([
                'position' => 1, 'kind' => SectionKind::Hinfahrt, 'pricing' => 'strecke', 'bus_no' => 1, 'buses' => [1 => $type?->value], 'title' => mb_substr($trip?->title ?? $title, 0, 150),
                'trip_id' => $trip?->id,
                // Aus dem Archiv, sonst aus den Angaben der Berechnung (das Angebot legt nichts im Tour-Archiv an)
                'tour_data' => $trip ? $this->snapshots->tripData($trip) : ($tour ? $this->snapshots->fromRequest($tour, $title) : null),
                'plan' => $trip ? $this->plans->fromTrip($trip) : $this->plans->fromRequest($tour),
            ]);

            return $journey;
        });
    }

    /**
     * Die Reise zu einem Angebot oder Auftrag mit Festpreis: eine Fahrt ohne geplante Strecke. So entsteht auch hier ein Fahrtauftrag, und
     * die Fahrt steht auf der Plantafel. Betreff und Datum folgen dem Beleg (syncFromDraft).
     *
     * @param  array{pickup_place?: ?string, destination?: ?string, one_way?: bool, abroad?: bool, vehicle_type?: ?string, buses?: int}  $trip
     */
    public function startByHand(?string $subject, ?string $customerId, ?string $from, ?string $to, array $trip = []): Journey
    {
        $title = mb_substr(trim((string) $subject), 0, 150) ?: self::UNTITLED;
        $journey = Journey::create(['title' => $title, 'customer_id' => $customerId, 'date_from' => $from, 'date_to' => $to]);
        $journey->sections()->create(['position' => 1, 'kind' => SectionKind::Hinfahrt, 'title' => $title, 'start_on' => $from, 'pricing' => 'fest', 'buses' => self::sameBuses($trip['vehicle_type'] ?? null, $trip['buses'] ?? 1)]
            + array_intersect_key($trip, array_flip(['pickup_place', 'destination', 'one_way', 'abroad'])));

        return $journey;
    }

    /**
     * Eine einzelne Fahrt nach Strecke: je Bus eine Strecke, die noch zu planen ist. Belege entstehen erst aus den geplanten Strecken.
     *
     * @param  array{customer_id: string, pickup_place: string, destination: string, date_from: string, date_to: string, one_way: bool, abroad: bool, vehicle_type: string, buses: int}  $trip
     */
    public function startByRoute(array $trip): Journey
    {
        return DB::transaction(function () use ($trip) {
            $title = self::tripTitle($trip['destination']);
            $journey = Journey::create(['title' => $title, 'customer_id' => $trip['customer_id'], 'date_from' => $trip['date_from'], 'date_to' => $trip['date_to'], 'manual' => true]);
            for ($bus = 1; $bus <= (int) $trip['buses']; $bus++) {
                $journey->sections()->create([
                    'position' => $bus, 'kind' => SectionKind::Hinfahrt, 'title' => $title, 'start_on' => $trip['date_from'], 'pricing' => 'strecke', 'bus_no' => $bus, 'buses' => [$bus => $trip['vehicle_type']],
                ] + array_intersect_key($trip, array_flip(['pickup_place', 'destination', 'one_way', 'abroad'])));
            }

            return $journey;
        });
    }

    /** Bei einem Ziel mit Straße zählt der Ort: „Fahrt nach Friedrichshafen“ */
    public static function tripTitle(string $destination): string
    {
        return mb_substr('Fahrt nach '.PlaceName::town($destination), 0, 150);
    }

    /**
     * Die geplante Strecke eines Busses auf andere Busse übertragen, ohne neue Anfrage beim Kartendienst. Danach ist jede eigenständig.
     *
     * @param  list<string>  $targets  Strecken anderer Busse dieser Fahrt; sie behalten ihren Fahrzeugtyp
     * @param  int  $extra  so viele Busse kommen neu dazu
     */
    public function copySection(JourneySection $source, array $targets, int $extra = 0): void
    {
        DB::transaction(function () use ($source, $targets, $extra) {
            $this->assertActive($source->journey_id);
            app(JourneyPlanner::class)->assertEditable(Journey::lockForUpdate()->findOrFail($source->journey_id));
            $source = $source->fresh();
            if (! $source->isByRoute() || $source->isByHand()) {
                $this->fail('Kopieren lässt sich nur eine geplante Strecke einer einzelnen Fahrt.');
            }
            $buses = JourneySection::where('journey_id', $source->journey_id)->get();
            // In einer Reise nur auf die Busse derselben Fahrt
            $ride = $buses->where('ride_id', $source->ride_id);
            $chosen = $ride->whereIn('id', $targets)->where('id', '!=', $source->id);
            if ($chosen->count() !== count(array_unique($targets)) || ($chosen->isEmpty() && $extra < 1)) {
                $this->fail('Bitte wählen, für welche Busse die Strecke gelten soll.');
            }
            $last = (int) $buses->flatMap(fn (JourneySection $s) => $s->busNumbers())->max();
            if ($last + $extra > 20) {
                $this->fail('Eine Fahrt hat höchstens 20 Busse.');
            }

            $route = Arr::only($source->getAttributes(), ['title', 'pickup_place', 'destination', 'one_way', 'abroad', 'trip_id', 'tour_data', 'plan', 'loaded_km', 'drive_s', 'days', 'start_on', 'surcharge_percent', 'drivers']);
            foreach ($chosen as $target) {
                $target->setRawAttributes($route + $target->getAttributes())->save();
            }
            $position = (int) JourneySection::withTrashed()->where('journey_id', $source->journey_id)->max('position');
            for ($i = 1; $i <= $extra; $i++) {
                $new = (new JourneySection)->setRawAttributes($route);
                $new->forceFill(['journey_id' => $source->journey_id, 'position' => $position + $i, 'kind' => $source->kind, 'pricing' => 'strecke', 'bus_no' => $last + $i,
                    'buses' => [$last + $i => array_values($source->busTypes())[0] ?? null], 'ride_id' => $source->ride_id])->save();
            }
            app(SectionDates::class)->toDraft($source);
            $source->isCollected() ? app(RideService::class)->settle(Journey::findOrFail($source->journey_id)) : $this->refreshDates(Journey::findOrFail($source->journey_id));
        });
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['journey' => [$message]]);
    }

    private const UNTITLED = 'Busfahrt';

    /**
     * Geplante Strecke eines Busses ändern: Titel, Datum, Zuschlag, Fahrzeugtyp, eine neu berechnete Route und von Hand überschriebene Kennzahlen. Die Art
     * bleibt. Die Positionen im Angebot ändern sich erst mit „Angebot aktualisieren“.
     *
     * @param  ?VehicleType  $type  null: unverändert
     * @param  array<string, mixed>|null  $tour  neu berechnete Route (siehe TourPayload); ersetzt Kopie und Plan der Strecke
     * @param  array{loaded_km: float, empty_km: float, drive_s: int, days: int}|null  $figures  gültige Kennzahlen, auch von Hand
     */
    public function updateSection(JourneySection $section, array $data, ?VehicleType $type = null, ?array $tour = null, ?array $figures = null): JourneySection
    {
        return DB::transaction(function () use ($section, $data, $type, $tour, $figures) {
            $this->assertActive($section->journey_id);
            app(JourneyPlanner::class)->assertEditable(Journey::findOrFail($section->journey_id));
            if ($section->isFixedPrice()) {
                $this->fail('Diese Fahrt hat einen Festpreis. Ändern Sie sie auf der Reise.');
            }
            $section->fill(array_intersect_key($data, array_flip(['title', 'start_on', 'surcharge_percent', 'one_way', 'abroad', 'drivers'])));
            // Orte trägt nur eine Strecke ohne Route, sonst stehen sie in der Route
            if ($section->tour_data === null && $tour === null) {
                $section->fill(array_intersect_key($data, array_flip(['pickup_place', 'destination'])));
            }
            if ($tour !== null) {
                $section->fill([
                    'tour_data' => $this->snapshots->fromRequest($tour, $section->title),
                    'plan' => $this->plans->fromRequest($tour),
                    // Die Route kommt nicht mehr aus der Tour im Archiv, und eigene Angaben gelten nicht mehr.
                    'trip_id' => null, 'loaded_km' => null, 'drive_s' => null, 'days' => null,
                ]);
            }
            if ($figures !== null) {
                if ($section->tour_data !== null) {
                    $section->tour_data = array_merge($section->tour_data, $figures);
                } else {
                    // Strecke ohne Route: Eigene Angaben kennen keine Leerfahrt.
                    $section->fill(array_intersect_key($figures, array_flip(['loaded_km', 'drive_s', 'days'])));
                }
            }
            if (isset($data['trip_kind']) && $section->tour_data !== null) {
                $section->tour_data = array_merge($section->tour_data, ['trip_kind' => $data['trip_kind']->value, 'trip_kind_label' => $data['trip_kind']->label()]);
            }
            if ($type !== null) {
                $section->buses = [(int) $section->bus_no => $type->value];
                // „Bus 1“ ist in jeder Fahrt der Reise derselbe, also auch überall derselbe Typ
                $others = JourneySection::where('journey_id', $section->journey_id)->whereKeyNot($section->id)->get()
                    ->filter(fn (JourneySection $s) => $section->isCollected() && array_key_exists((int) $section->bus_no, $s->busTypes()));
                foreach ($others as $other) {
                    $other->update(['buses' => [(int) $section->bus_no => $type->value] + $other->busTypes()]);
                }
            }
            // Der letzte Tag hängt auch am Zeitplan
            $dateChanged = $section->isDirty(['start_on', 'tour_data', 'plan', 'days']);
            $section->save();
            if ($dateChanged) {
                app(SectionDates::class)->toDraft($section->fresh());
            }
            if ($tour !== null) {
                $this->followDestination($section);
            }
            $journey = Journey::findOrFail($section->journey_id);
            $section->isCollected() ? app(RideService::class)->settle($journey) : $this->refreshDates($journey);

            return $section->fresh();
        });
    }

    /** Geht die Strecke jetzt woanders hin, heißen auch Strecke und Fahrt so, solange ihr niemand einen eigenen Namen gegeben hat. */
    private function followDestination(JourneySection $section): void
    {
        $stops = $section->tour_data['stops'] ?? [];
        $to = PlaceName::short((string) (end($stops)['label'] ?? ''));
        if ($to === '') {
            return;
        }
        $prefix = $section->isCollected() ? strtok($section->title, ' ') : 'Fahrt';
        $old = "$prefix nach {$section->destination}";
        $section->fill(['pickup_place' => PlaceName::short((string) $stops[0]['label']), 'destination' => $to]);
        if ($section->title === $old) {
            $section->title = mb_substr("$prefix nach $to", 0, 150);
            $section->tour_data = array_merge($section->tour_data, ['title' => $section->title]);
        }
        $section->save();
        if ($section->bus_no === 1 && ! $section->isCollected() && $old !== self::tripTitle($to)) {
            Journey::whereKey($section->journey_id)->where('title', $old)->first()?->update(['title' => self::tripTitle($to)]);
        }
    }

    /**
     * Eine Strecke zum Bearbeiten in der Streckenplanung: immer der aktuelle Stand. Gibt es schon einen festgeschriebenen
     * Beleg, kommt dessen Nummer für den Hinweis mit (der Beleg behält seinen Stand, bis eine neue Fassung ihn ersetzt).
     *
     * @return array<string, mixed>
     */
    public function sectionForEdit(Journey $journey, JourneySection $section): array
    {
        $td = $section->tour_data;
        $status = app(JourneyPlanner::class)->status($journey);
        $issued = $status['issued_id'];

        return [
            'journey' => ['id' => $journey->id, 'title' => $journey->title],
            'id' => $section->id, 'kind' => $section->kind->value, 'kind_label' => $section->kindLabel(), 'title' => $section->title,
            'pickup_place' => $section->pickup_place, 'destination' => $section->destination,
            'start_on' => $section->start_on?->toDateString(), 'surcharge_percent' => (float) $section->surcharge_percent,
            'vehicle_type' => array_values($section->busTypes())[0] ?? null,
            'figures' => $td ? [
                'loaded_km' => (float) $td['loaded_km'], 'empty_km' => (float) $td['empty_km'], 'drive_s' => (int) $td['drive_s'], 'days' => (int) $td['days'],
            ] : [
                'loaded_km' => (float) ($section->loaded_km ?? 0), 'empty_km' => 0.0, 'drive_s' => (int) ($section->drive_s ?? 0), 'days' => max(1, (int) ($section->days ?? 1)),
            ],
            'tour' => $td,
            'plan' => $this->plans->forClient($section->plan),
            'frozen_by' => $issued === null ? null : Document::whereKey($issued)->value('number'),
            'one_way' => $section->one_way,
            // Einzelne Fahrt nach Strecke: welcher Bus, und ob sie ins Ausland geht; sonst null
            'by_route' => $section->isByRoute() ? ['bus_no' => $section->bus_no, 'abroad' => (bool) $section->abroad, 'drivers' => max(1, (int) $section->drivers), 'included' => $section->isIncluded()] : null,
            // Warum sich die Strecke nicht mehr ändern lässt; null: Sie lässt sich ändern
            'locked' => $status['locked'],
            // Was „Neue Fahrt“ oder die Reise schon sagt, trägt niemand ein zweites Mal ein
            'date_to' => ($section->isCollected() ? $section->endsOn() : $journey->date_to)?->toDateString(),
        ];
    }

    /**
     * Eckdaten einer Fahrt mit Festpreis im Entwurf ändern. Solange nichts zugesagt ist, ist alles frei.
     *
     * @param  array<string, mixed>  $trip  wie bei startByHand
     */
    public function updateFixedPrice(JourneySection $section, array $trip): void
    {
        $now = $section->busTypes();
        $section->update(array_intersect_key($trip, array_flip(['pickup_place', 'destination', 'one_way', 'abroad']))
            + ['buses' => self::sameBuses($trip['vehicle_type'] ?? array_values($now)[0] ?? null, $trip['buses'] ?? count($now))]);
    }

    /** @return array<int, ?string> Nummer => Fahrzeugtyp */
    private static function sameBuses(?string $type, int $count): array
    {
        return array_fill(1, max(1, $count), $type);
    }

    /**
     * Der Zeitraum der Reise aus den Tagen ihrer Strecken (erster bis letzter Einsatztag). Strecken ohne Datum zählen nicht; gibt es keines,
     * bleibt der Zeitraum, wie er ist.
     */
    public function refreshDates(Journey $journey): void
    {
        $sections = JourneySection::where('journey_id', $journey->id)->whereNotNull('start_on')->get();
        if ($sections->isEmpty()) {
            return;
        }
        $ends = $sections->toBase()->map(fn (JourneySection $s) => $s->endsOn());
        if ($sections->contains(fn (JourneySection $s) => $s->isByHand() && ! $s->isCollected())) {
            // Ein Bus ist noch zu planen: Die Rückkehr aus „Neue Fahrt“ gilt weiter
            $ends->push($journey->date_to);
        }
        $journey->update(['date_from' => $sections->toBase()->pluck('start_on')->min(), 'date_to' => $ends->filter()->max()]);
    }

    /**
     * Ein Entwurf von Angebot oder Auftragsbestätigung wurde geändert: Kunde und Fahrtdatum gelten auch für die Reise. Abreise und
     * Rückkehr gehen an die Strecken weiter (siehe SectionDates).
     */
    public function syncFromDraft(Document $document, bool $fromChanged = false): void
    {
        if ($document->journey_id === null || ! in_array($document->type, [DocumentType::Angebot, DocumentType::Auftragsbestaetigung], true)) {
            return;
        }

        $journey = Journey::find($document->journey_id);
        if ($journey === null) {
            return;
        }

        if ($journey->isCollection()) {
            // Name und Tage der Reise stehen an ihren Fahrten
            $journey->update(['customer_id' => $document->customer_id ?? $journey->customer_id]);

            return;
        }
        // Ein leeres Datum im Beleg löscht nicht den Zeitraum, den die Tour mitgebracht hat.
        $from = $document->service_date_from ?? $journey->date_from;
        $to = $document->service_date_to ?? $journey->date_to;
        // Nach einer späteren Abreise darf das Ende nicht davor liegen.
        if ($from !== null && $to !== null && $to->lt($from)) {
            $to = $from;
        }
        $journey->update(['customer_id' => $document->customer_id ?? $journey->customer_id, 'date_from' => $from, 'date_to' => $to]);

        app(SectionDates::class)->fromDocument($document, $fromChanged);

        // Bei einem Beleg von Hand heißt die Fahrt wie der Betreff
        $sections = $journey->sections()->get();
        if ($sections->count() === 1 && $sections[0]->isByHand() && filled($document->subject)) {
            $title = mb_substr(trim($document->subject), 0, 150);
            $journey->update(['title' => $title]);
            $sections[0]->update(['title' => $title]);
        }
    }

    /**
     * Die Reise eines Belegs für die Anzeige: Titel und alle Belege der Reise in Reihenfolge der Anlage, damit der Beleg die
     * Kette Angebot → Auftrag → Rechnung zeigen kann. Null, wenn der Beleg zu keiner Reise gehört.
     *
     * @return array<string, mixed>|null
     */
    public function summary(Document $document): ?array
    {
        if ($document->journey_id === null) {
            return null;
        }

        $journey = Journey::find($document->journey_id);
        if ($journey === null) {
            return null;
        }

        $documents = Document::where('journey_id', $journey->id)->orderBy('created_at')->orderBy('id')->get();
        $paid = $this->payments->paidTotals($documents->pluck('id')->all());
        $settled = $this->payments->deductingInvoices($documents->toBase());

        return [
            'id' => $journey->id,
            'title' => $journey->title,
            'date_from' => $journey->date_from?->toDateString(),
            'date_to' => $journey->date_to?->toDateString(),
            'sections' => $journey->sections()->get()->map(fn (JourneySection $s) => [
                'id' => $s->id, 'kind' => $s->kind->value, 'kind_label' => $s->kindLabel(), 'title' => $s->title, 'bus_no' => $s->bus_no, 'trip_id' => $s->trip_id,
                'own' => $s->ownFigures(),
                'vehicles' => $s->vehicles(),
            ])->all(),
            'documents' => $documents->map(fn (Document $d) => [
                'id' => $d->id, 'type' => $d->type->value, 'number' => $d->number, 'status' => $d->status->value,
                'cancelled' => $d->isVoid(), 'replaced' => $d->isReplaced(),
                'gross_total' => $d->gross_total, 'payment_state' => $this->payments->summary($d, $paid[$d->id] ?? 0, $settled)['state'] ?? null, 'sent_at' => $d->sent_at?->toIso8601String(),
            ])->all(),
            'trip_orders' => $this->tripOrderSummary($journey),
            'trip_order_list' => $this->tripOrderRows($journey),
            'route_check' => app(RouteComparison::class)->forJourney($journey),
            // Erst hier geholt: Der Planer braucht seinerseits diesen Dienst
            'quote' => app(JourneyPlanner::class)->status($journey),
        ] + $this->stateFields($journey);
    }

    /**
     * Der Stand der Reise, aus ihren Belegen abgeleitet (nichts davon ist gespeichert): der weitestgehende festgeschriebene Beleg
     * (Rechnung vor Auftragsbestätigung vor Angebot, nicht storniert, bei gleicher Art der neueste) mit seinem Betrag. Ein Entwurf gilt
     * noch nicht: Er zählt nur, solange nichts festgeschrieben ist (`stage_draft`).
     *
     * @param  iterable<Document>  $documents  die Belege EINER Reise
     * @return array{stage: ?string, stage_draft: bool, stage_document_id: ?string, amount: ?string, document_count: int}
     */
    public function overview(iterable $documents): array
    {
        $rank = ['angebot' => 1, 'auftragsbestaetigung' => 2, 'rechnung' => 3];
        $documents = collect($documents);
        $order = fn (Document $d) => [$d->isDraft() ? 0 : 1, $rank[$d->type->value], $d->created_at];
        $best = null;
        foreach ($documents as $d) {
            if (isset($rank[$d->type->value]) && ! $d->isVoid() && ($best === null || $order($d) >= $order($best))) {
                $best = $d;
            }
        }

        return [
            'stage' => $best?->type->value,
            'stage_draft' => (bool) $best?->isDraft(),
            'stage_document_id' => $best?->id,
            'amount' => $best?->gross_total,
            'document_count' => $documents->count(),
        ];
    }

    /**
     * Alles zu einer Reise für die Detailseite: Strecken mit Fahrzeugbedarf und Tour, Belege mit Betrag und Stand.
     *
     * @return array<string, mixed>
     */
    public function detail(Journey $journey): array
    {
        $journey->load(['customer', 'sections']);
        $documents = Document::where('journey_id', $journey->id)->orderBy('created_at')->orderBy('id')->get();

        // Zahlstand der Rechnungen und Anzahlungen (eine Abfrage), damit „Nächster Schritt“ zum Zahlungseingang führen kann
        $paid = $this->payments->paidTotals($documents->pluck('id')->all());
        $settled = $this->payments->deductingInvoices($documents->toBase());

        return [
            'id' => $journey->id,
            'title' => $journey->title,
            // Eine Reise sammelt Fahrten; noch leer wird sie gerade geplant
            'collection' => $journey->sections->isEmpty() ? (bool) $journey->manual : $journey->sections->contains(fn (JourneySection $s) => $s->isCollected()),
            'buses' => app(RideService::class)->buses($journey->sections),
            'date_from' => $journey->date_from?->toDateString(),
            'date_to' => $journey->date_to?->toDateString(),
            'customer' => $journey->customer ? [
                'id' => $journey->customer->id, 'customer_number' => $journey->customer->customer_number, 'display_name' => $journey->customer->display_name,
            ] : null,
            'sections' => $journey->sections->map(fn (JourneySection $sec) => [
                'id' => $sec->id, 'kind' => $sec->kind->value, 'kind_label' => $sec->kindLabel(), 'title' => $sec->title,
                'start_on' => $sec->start_on?->toDateString(), 'surcharge_percent' => (float) $sec->surcharge_percent,
                'own' => $sec->ownFigures(), 'by_route' => $sec->isByRoute(), 'bus_no' => $sec->bus_no, 'drivers' => max(1, (int) $sec->drivers),
                // Fahrt einer Reise; `included`: Ausflug, der mit der Hin- und Rückfahrt abgerechnet wird
                'ride' => $sec->isCollected() ? [
                    'id' => $sec->ride_id, 'way' => $sec->kind === SectionKind::Hinfahrt ? ($sec->one_way ? 'hin' : 'hin_rueck') : ($sec->kind === SectionKind::VorOrt ? 'vor_ort' : 'rueck'),
                    'pricing' => $sec->pricing, 'price' => $sec->price, 'abroad' => (bool) $sec->abroad, 'bus_numbers' => $sec->busNumbers(), 'included' => $sec->isIncluded(), 'ends_on' => $sec->endsOn()?->toDateString(),
                ] : null,
                // Nur ohne Route, sonst stehen die Orte in `trip`
                'pickup_place' => $sec->tour_data ? null : $sec->pickup_place, 'destination' => $sec->tour_data ? null : $sec->destination,
                'vehicles' => $sec->vehicles(),
                // Die Kopie der Strecke, nie die Tour im Archiv. Weicht sie vom gültigen Beleg ab, sagt das der Zustand der Strecke (JourneyPlanner)
                'trip' => $sec->tour_data ? [
                    'id' => $sec->trip_id, 'title' => $sec->tour_data['title'], 'loaded_km' => $sec->tour_data['loaded_km'], 'empty_km' => $sec->tour_data['empty_km'],
                    'drive_s' => $sec->tour_data['drive_s'], 'days' => $sec->tour_data['days'], 'round_trip' => ! empty($sec->tour_data['round_trip']),
                    'from' => $sec->tour_data['stops'][0]['label'] ?? null, 'to' => collect($sec->tour_data['stops'])->last()['label'] ?? null,
                ] : null,
            ])->all(),
            'documents' => $documents->map(fn (Document $d) => [
                'id' => $d->id, 'type' => $d->type->value, 'number' => $d->number, 'status' => $d->status->value, 'cancelled' => $d->isVoid(), 'replaced' => $d->isReplaced(),
                'document_date' => $d->document_date?->toDateString(), 'gross_total' => $d->gross_total, 'subject' => $d->subject,
                'payment_state' => $this->payments->summary($d, $paid[$d->id] ?? 0, $settled)['state'] ?? null, 'sent_at' => $d->sent_at?->toIso8601String(),
            ])->all(),
            'trip_orders' => $this->tripOrderSummary($journey),
            'trip_order_list' => $this->tripOrderRows($journey),
            'route_check' => app(RouteComparison::class)->forJourney($journey),
        ] + $this->overview($documents) + $this->stateFields($journey);
    }

    /**
     * Die Fahrtaufträge der Reise, einer je Bus, mit Stand und nächstem Schritt.
     *
     * @return list<array<string, mixed>>
     */
    private function tripOrderRows(Journey $journey): array
    {
        $attention = app(TripAttention::class);
        $query = TripOrder::query()->select('trip_orders.*')->where('trip_orders.journey_id', $journey->id);
        $attention->select($query);
        $role = auth()->user()?->role ?? Role::Buchhaltung;

        return $query->with(['vehicle', 'driver', 'driver2', 'legs', 'document'])
            // Stornierte stehen unter den geltenden
            ->orderByRaw('trip_orders.cancelled_at is not null')->orderBy('date_from')->orderBy('vehicle_type')->orderBy('bus_no')->get()
            ->map(fn (TripOrder $o) => [
                'id' => $o->id, 'number' => $o->number, 'title' => $o->title, 'bus_no' => $o->bus_no,
                'vehicle_type_label' => $o->vehicle_type?->label(),
                'status' => $o->status->value, 'status_label' => $o->statusLabel(),
                'cancelled_at' => $o->cancelled_at?->toIso8601String(), 'changed_at' => $o->changed_at?->toIso8601String(),
                'date_from' => $o->date_from?->toDateString(), 'date_to' => $o->date_to?->toDateString(),
                'vehicle' => $o->vehicle?->display_name, 'external_company' => $o->external_company,
                'drivers' => array_values(array_filter([$o->driver?->display_name, $o->driver2?->display_name])),
                'legs' => $o->legs->pluck('title')->all(),
                'next_step' => $attention->describe($o, $o->step, $role),
            ])->all();
    }

    /**
     * Die Fahrtaufträge einer Reise im Überblick (abgeleitet, nichts gespeichert).
     *
     * @return array{count: int, to_plan: int, planned: int, issued: int, done: int, cancelled: int}
     */
    public function tripOrderSummary(Journey $journey): array
    {
        $orders = TripOrder::where('journey_id', $journey->id)->notVoided()->get(['status', 'cancelled_at']);
        [$cancelled, $active] = $orders->partition(fn (TripOrder $o) => $o->isCancelled());
        $n = fn (TripOrderStatus $s) => $active->where('status', $s)->count();

        return [
            'count' => $orders->count(),
            'to_plan' => $n(TripOrderStatus::Entwurf), 'planned' => $n(TripOrderStatus::Disponiert),
            'issued' => $n(TripOrderStatus::Ausgegeben), 'done' => $n(TripOrderStatus::Erledigt),
            'cancelled' => $cancelled->count(),
        ];
    }

    /** Ein Entwurf wurde gelöscht: Eine Reise des Kurzwegs ohne Belege bleibt nicht übrig, eine von Hand geplante schon. */
    public function removeIfEmpty(?string $journeyId): void
    {
        if ($journeyId === null || Document::where('journey_id', $journeyId)->exists()) {
            return;
        }

        // Eine von Hand geplante Reise (Neue Reise planen) bleibt auch ohne Entwurf bestehen; nur die des Kurzwegs verschwindet.
        $journey = Journey::whereKey($journeyId)->first();
        if ($journey && ! $journey->manual) {
            $journey->delete();
        }
    }
}
