<?php

namespace App\Services;

use App\Enums\TripOrderStatus;
use App\Models\AuditLog;
use App\Models\Driver;
use App\Models\TripOrder;
use App\Models\TripOrderLeg;
use App\Models\Vehicle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Der eine Weg, Fahrtaufträge einzuteilen und auszugeben. Angelegt, abgetrennt und zusammengelegt werden sie im TripOrderBuilder.
 */
class TripOrderService
{
    public function __construct(private readonly NumberRangeService $numbers, private readonly TripAvailability $availability, private readonly TripOrderBuilder $builder, private readonly SameBusTrips $sameBus) {}

    /** Fahrzeuge bis zu so vielen Sitzplätzen dürfen mit Klasse D1 gefahren werden (höchstens 16 Fahrgäste, Klasse D1 nach FeV). */
    private const D1_MAX_SEATS = 17;

    /** Daran erkennt assign(), ob inzwischen jemand anders eingeteilt hat */
    public const BASE = ['vehicle_id', 'external_company', 'driver_id', 'driver2_id', 'date_from', 'date_to', ...self::BASE_TIMES];

    public const BASE_TIMES = ['starts_at', 'ends_at'];

    /**
     * Fahrzeug (eigenes oder Fremdunternehmer), Fahrer 1 und 2 und die Eckdaten zuweisen. Prüfungen sind **Warnungen** (siehe
     * warnings()), nie eine Sperre: Der Disponent entscheidet. Hart abgelehnt werden nur unmögliche Angaben.
     *
     * Nach dem Ausgeben (Nummer vergeben) wird jede Änderung an Fahrzeug, Fahrern und Terminen mit `changed_at` vermerkt und
     * protokolliert: Die Oberfläche erinnert daran, neu zu drucken und den Fahrer zu informieren. Erledigte und abgerechnete Aufträge sind gesperrt.
     *
     * @param  array<string, mixed>  $data  Schlüssel aus TripOrder::$fillable, dazu `legs`: je Strecke `id`, Ziel, Tage und Zeiten (TripOrderLeg::MOMENTS)
     *                                      oder `boardings`; fehlende Schlüssel bleiben unverändert
     * @param  array<string, ?string>|null  $base  Einteilung, die der Benutzer beim Ändern vor sich hatte (Schlüssel aus self::BASE). Hat
     *                                             inzwischen jemand anders eingeteilt, wird nichts überschrieben.
     *
     * Bleibt der Bus am Ziel, gilt ein Wechsel von Bus oder Fahrer für alle Fahrten des Einsatzes (SameBusTrips).
     */
    public function assign(TripOrder $order, array $data, ?array $base = null): TripOrder
    {
        return $this->store($order, $data, $base, true);
    }

    private function store(TripOrder $order, array $data, ?array $base, bool $wholeStay): TripOrder
    {
        $legs = (array) ($data['legs'] ?? []);
        unset($data['legs']);

        return DB::transaction(function () use ($order, $data, $legs, $base, $wholeStay) {
            $order = TripOrder::lockForUpdate()->findOrFail($order->id);

            $this->assertNotCancelled($order);
            if ($order->status === TripOrderStatus::Erledigt || $order->billing_status === 'abgerechnet') {
                $this->fail('Dieser Fahrtauftrag ist rückerfasst und kann nicht mehr geändert werden.');
            }

            $this->assertUnchangedSince($order, $base ?? []);

            $before = $order->only(TripOrder::CREW);
            $order->fill($this->onlyManual($order, $data));
            $others = $wholeStay && $order->only(TripOrder::CREW) !== $before ? $this->sameBus->others($order) : collect();
            $order->fill($crew = $this->sameBus->crew($before, $order->only(TripOrder::CREW), $others));
            $this->validateAssignment($order);
            $legsChanged = $this->saveLegs($order, $legs);

            $issued = $order->isIssued();
            $changes = array_diff_key($order->getDirty(), array_flip(['contact_name', 'contact_phone', 'driver_note', 'notes', 'collective_only']));
            if ($legsChanged) {
                $changes['legs'] = true;
            }

            if ($issued && $changes !== []) {
                $order->changed_at = now();
            }
            $this->builder->refreshStatus($order->syncSpan())->save();

            if ($issued && $changes !== []) {
                AuditLog::record('reassigned', $order, null, ['fields' => array_keys($changes)]);
            }

            foreach ($others->filter(fn (TripOrder $o) => $o->only(TripOrder::CREW) !== $crew) as $other) {
                $this->store($other, $crew, null, false);
            }

            return $order->fresh(['vehicle', 'driver', 'driver2', 'legs.boardings']);
        });
    }

    /** Vorschläge aus Planung und Kundenstamm werden nicht abgeschrieben: So ziehen sie mit, wenn sie sich dort ändern. */
    private function onlyManual(TripOrder $order, array $data): array
    {
        if (array_key_exists('depot_place', $data)) {
            $text = trim((string) $data['depot_place']);
            $data['depot_place'] = $text === '' || $text === $order->plannedDepot() ? null : $text;
        }
        if (array_key_exists('contact_name', $data) || array_key_exists('contact_phone', $data)) {
            $now = $order->contact();
            $name = trim((string) (array_key_exists('contact_name', $data) ? $data['contact_name'] : $now['name']));
            $phone = trim((string) (array_key_exists('contact_phone', $data) ? $data['contact_phone'] : $now['phone']));
            $same = ['name' => $name, 'phone' => $phone] === $order->customerContact();
            $data['contact_name'] = $same || $name === '' ? null : $name;
            $data['contact_phone'] = $same || $phone === '' ? null : $phone;
        }

        return $data;
    }

    /** Zwei Benutzer teilen zur selben Zeit ein: Der zweite erfährt, was der erste gespeichert hat, statt es zu überschreiben. */
    private function assertUnchangedSince(TripOrder $order, array $base): void
    {
        foreach (array_intersect_key($base, array_flip(self::BASE)) as $field => $seen) {
            $now = $order->{$field};
            if (in_array($field, self::BASE_TIMES, true)) {
                $now = $now?->toIso8601String();
                $seen = blank($seen) ? null : Carbon::parse($seen)->utc()->toIso8601String();
            }
            $now = $now instanceof Carbon ? $now->toDateString() : $now;
            if (($now ?: null) !== ($seen ?: null)) {
                $order->loadMissing(['vehicle', 'driver', 'driver2']);
                $who = implode(', ', array_filter([$order->vehicle?->display_name ?? $order->external_company, $order->driver?->display_name, $order->driver2?->display_name]));
                throw ValidationException::withMessages(['conflict' => ['Jemand anders hat diese Fahrt gerade geändert. Jetzt eingetragen: '.($who === '' ? 'noch niemand' : $who).'. Ihre Änderung wurde nicht gespeichert.']]);
            }
        }
    }

    /**
     * Zustiegsstellen in eine feste Form bringen: leere Zeilen entfallen, jede andere braucht einen Ort.
     *
     * @param  array<int, mixed>  $rows
     * @return list<array{kind: string, place: string, time: ?string, passengers: ?string}>
     */
    private function normalizeBoardings(array $rows): array
    {
        // Die geprüften Daten können die Zeilen in anderer Reihenfolge liefern: nach der Zeilennummer ordnen
        ksort($rows);
        $out = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $place = trim((string) ($row['place'] ?? ''));
            $time = trim((string) ($row['time'] ?? ''));
            $count = trim((string) ($row['passengers'] ?? ''));
            $kind = ($row['kind'] ?? 'zustieg') === 'ausstieg' ? 'ausstieg' : 'zustieg';
            if ($place === '' && $time === '' && $count === '') {
                continue;
            }
            if ($place === '') {
                $this->fail('Bitte bei jedem Zu- und Ausstieg den Ort angeben.');
            }
            $out[] = ['kind' => $kind, 'place' => $place, 'time' => $time === '' ? null : $time, 'passengers' => $count === '' ? null : $count];
        }

        return $out;
    }

    /**
     * Zeiten und Zustiege der Strecken übernehmen. Die Tage folgen den Zeiten, in deutscher Zeit.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return bool ob sich etwas geändert hat
     */
    private function saveLegs(TripOrder $order, array $rows): bool
    {
        $legs = $order->legs()->with('boardings')->get()->keyBy('id');
        $changed = false;
        foreach ($rows as $row) {
            $leg = $legs->get($row['id'] ?? null) ?? $this->fail('Diese Strecke gehört nicht mehr zu diesem Fahrtauftrag. Bitte die Seite neu laden.');
            // Orte der geplanten Strecke werden nicht abgeschrieben: So ziehen sie mit, wenn sie sich ändert
            foreach (['pickup_place' => $leg->plannedPickup(), 'destination' => $leg->plannedDestination()] as $field => $planned) {
                if (array_key_exists($field, $row)) {
                    $text = trim((string) $row[$field]);
                    $row[$field] = $text === '' || $text === $planned ? null : $text;
                }
            }
            $leg->fill($row);
            $this->assertAgreed($leg, array_search($row['id'], array_column($rows, 'id'), true));
            if (blank($leg->return_place) || trim($leg->return_place) === $leg->pickupText()) {
                $leg->return_place = null;
            }
            foreach (['date_from' => 'starts_at', 'date_to' => 'ends_at'] as $day => $moment) {
                if ($leg->isDirty([$day, $moment]) && $leg->{$moment} !== null) {
                    $leg->{$day} = $leg->{$moment}->copy()->setTimezone(TripAvailability::TIMEZONE)->toDateString();
                }
            }
            if ($leg->date_from !== null && ($leg->date_to === null || $leg->date_to->lt($leg->date_from))) {
                $leg->date_to = $leg->date_from;
            }
            $changed = $changed || $leg->isDirty();
            $leg->save();

            if (array_key_exists('boardings', $row)) {
                $new = $this->normalizeBoardings((array) $row['boardings']);
                if ($new !== $leg->boardings->map(fn ($b) => ['kind' => $b->kind, 'place' => $b->place, 'time' => $b->time, 'passengers' => $b->passengers])->all()) {
                    $changed = true;
                    $leg->boardings()->delete();
                    foreach ($new as $i => $b) {
                        $leg->boardings()->create($b + ['position' => $i + 1]);
                    }
                }
            }
        }
        if ($changed) {
            $this->validateTimes($order->legs()->get());
        }

        return $changed;
    }

    /**
     * Bei Festpreis sind Abholort, Ziel und Reisetage mit dem Auftrag vereinbart. Der Bus darf am Abend davor losfahren und nach
     * Mitternacht zurück sein. Fehlte der Abholort im Auftrag, lässt er sich nachtragen.
     */
    private function assertAgreed(TripOrderLeg $leg, int $i): void
    {
        if (! $leg->isAgreed()) {
            return;
        }
        $errors = [];
        foreach (['pickup_place' => ['Der Abholort', $leg->plannedPickup()], 'destination' => ['Das Ziel', $leg->plannedDestination()]] as $field => [$name, $agreed]) {
            if ($agreed !== '' && filled($leg->{$field})) {
                $errors["legs.$i.$field"] = "$name „{$agreed}“ ist mit dem Auftrag vereinbart und lässt sich hier nicht ändern.";
            }
        }
        $day = fn (?Carbon $m) => $m?->copy()->setTimezone(TripAvailability::TIMEZONE)->toDateString();
        [$from, $to] = [$leg->route['day'] ?? null, $leg->route['day_to'] ?? $leg->route['day'] ?? null];
        $begin = $day($leg->starts_at) ?? $leg->date_from?->toDateString();
        $end = $day($leg->ends_at) ?? $leg->date_to?->toDateString();
        if ($from !== null && $begin !== null && ($begin > $from || $begin < Carbon::parse($from)->subDay()->toDateString())) {
            $errors["legs.$i.date_from"] = 'Die Abreise am '.Carbon::parse($from)->format('d.m.Y').' ist mit dem Auftrag vereinbart. Der Bus darf an diesem Tag oder am Tag davor losfahren.';
        }
        if ($to !== null && $end !== null && ($end < $to || $end > Carbon::parse($to)->addDay()->toDateString())) {
            $errors["legs.$i.date_to"] = 'Die Rückkehr am '.Carbon::parse($to)->format('d.m.Y').' ist mit dem Auftrag vereinbart. Der Bus darf an diesem Tag oder am Tag danach zurück sein.';
        }
        // Nach Strecke ist der Tag die Abfahrt am Betriebshof: Die Gäste können nach Mitternacht einsteigen
        if ($leg->isFixedPrice() && $from !== null && $leg->departure_at !== null && $day($leg->departure_at) !== $from) {
            $errors["legs.$i.departure_at"] = 'Die Gäste fahren laut Auftrag am '.Carbon::parse($from)->format('d.m.Y').' ab.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages(array_map(fn (string $text) => [$text], $errors));
        }
    }

    /** Die erste Zahl aus einer Personenzahl wie „20“ oder „ca. 20 Pers.“; null, wenn keine Zahl darin steht. */
    public function passengerCount(?string $text): ?int
    {
        return $text !== null && preg_match('/\d+/', $text, $m) === 1 ? (int) $m[0] : null;
    }

    /**
     * Ausgeben: Nummer vergeben, Stand „ausgegeben“. Nur ein geplanter Auftrag (Bus und Fahrer oder Fremdunternehmer, alle Uhrzeiten) wird
     * ausgegeben. Nummer und Stand entstehen in einer Transaktion, scheitert etwas, wird keine Nummer verbraucht.
     */
    public function issue(TripOrder $order): TripOrder
    {
        return DB::transaction(function () use ($order) {
            $order = TripOrder::lockForUpdate()->findOrFail($order->id);

            $this->assertNotCancelled($order);
            if ($order->isIssued()) {
                $this->fail('Dieser Fahrtauftrag ist schon ausgegeben.');
            }
            $missing = $this->missingText($order);
            if ($missing !== '' || $order->status !== TripOrderStatus::Disponiert) {
                $this->fail($missing ?: 'Dieser Fahrtauftrag ist noch nicht geplant. Bitte öffnen und speichern Sie ihn.');
            }

            // Nach einem Zurücknehmen gilt die alte Nummer weiter: keine Lücke und keine zweite Nummer für denselben Auftrag.
            $number = $order->number ?? $this->numbers->next('fahrtauftrag');
            $order->forceFill([
                'number' => $number, 'status' => TripOrderStatus::Ausgegeben, 'issued_at' => now(), 'issued_by' => auth()->id(), 'changed_at' => null,
            ])->save();
            AuditLog::record('issued', $order, null, ['number' => $number]);

            return $order->fresh(['vehicle', 'driver', 'driver2']);
        });
    }

    /**
     * Ausgabe zurücknehmen (zu früh ausgegeben): Der Auftrag ist wieder frei änderbar und behält seine Nummer. Der
     * Zeitpunkt der bisherigen Ausgabe steht im Änderungsprotokoll.
     */
    public function revoke(TripOrder $order): TripOrder
    {
        return DB::transaction(function () use ($order) {
            $order = TripOrder::lockForUpdate()->findOrFail($order->id);

            $this->assertNotCancelled($order);
            if ($order->status !== TripOrderStatus::Ausgegeben || $order->billing_status === 'abgerechnet') {
                $this->fail('Zurücknehmen lässt sich nur ein ausgegebener, noch nicht rückerfasster Fahrtauftrag.');
            }

            $issuedAt = $order->issued_at?->toIso8601String();
            $order->forceFill([
                'status' => TripOrderStatus::Entwurf, 'issued_at' => null, 'issued_by' => null, 'changed_at' => null,
            ]);
            $this->builder->refreshStatus($order)->save();
            AuditLog::record('issue_revoked', $order, null, ['number' => $order->number, 'issued_at' => $issuedAt]);

            return $order->fresh(['vehicle', 'driver', 'driver2']);
        });
    }

    private function assertNotCancelled(TripOrder $order): void
    {
        if ($order->isCancelled()) {
            $this->fail($order->journey_id === null
                ? 'Diese Fahrt ist gestrichen. Wählen Sie zuerst „Fahrt findet doch statt“.'
                : 'Dieser Fahrtauftrag ist mit der Reise abgesagt. Nehmen Sie zuerst auf der Reise die Absage zurück.');
        }
    }

    /** „Noch einzutragen: Ziel, Uhrzeiten (Abfahrt Betriebshof, Rückkehr Betriebshof). Noch zu disponieren: Bus, Fahrer.“ */
    public function missingText(TripOrder $order): string
    {
        $m = $order->load('legs')->missing();
        $facts = $order->missingFacts();
        $crew = array_keys(array_filter(['Bus' => $m['vehicle'], 'Fahrer' => $m['driver']]));

        return implode(' ', array_filter([
            $facts === [] ? null : 'Noch einzutragen: '.implode(', ', $facts).'.',
            $crew === [] ? null : 'Noch zu disponieren: '.implode(', ', $crew).'.',
        ]));
    }

    /** @param Collection<int, TripOrderLeg> $legs in ihrer Reihenfolge */
    private function validateTimes(Collection $legs): void
    {
        $previous = null;
        foreach ($legs as $leg) {
            $labels = $leg->labels();
            $name = $legs->count() > 1 ? "{$leg->title}: " : '';
            $order = array_filter([
                $labels['start'] => $leg->starts_at,
                'Bereitstellung' => $leg->staging_at,
                'Abfahrt beim Kunden' => $leg->departure_at,
                'Ankunft am Ziel (geschätzt)' => $leg->hasArrival() ? $leg->arrival_at : null,
                'Abfahrt zur Rückfahrt' => $leg->return_at,
                'Ankunft nach der Rückfahrt (geschätzt)' => $leg->hasReturnArrival() ? $leg->return_arrival_at : null,
                $labels['end'] => $leg->ends_at,
            ]);
            // Steht der Bus schon am Ziel, steigen die Gäste vor der Abfahrt ein
            if (! $leg->from_depot && isset($order['Bereitstellung'])) {
                $order = ['Bereitstellung' => $order['Bereitstellung']] + $order;
            }
            $last = null;
            foreach ($order as $label => $moment) {
                if ($last !== null && $moment->lt($order[$last])) {
                    $this->fail("{$name}„{$label}“ liegt vor „{$last}“. Bitte die Zeiten prüfen.");
                }
                $last = $label;
            }
            if ($leg->hasTimes() && $leg->ends_at->equalTo($leg->starts_at)) {
                $this->fail("{$name}„{$labels['end']}“ muss nach „{$labels['start']}“ liegen.");
            }
            $begin = $order === [] ? null : reset($order);
            if ($previous !== null && $begin !== null && $begin->lt($previous[1])) {
                $this->fail("„{$leg->title}“ beginnt, bevor „{$previous[0]}“ zu Ende ist. Bitte die Zeiten prüfen.");
            }
            if ($order !== []) {
                $previous = [$leg->title, end($order)];
            }
        }
    }

    private function validateAssignment(TripOrder $order): void
    {
        if ($order->vehicle_id !== null && filled($order->external_company)) {
            $this->fail('Bitte entweder ein eigenes Fahrzeug oder einen Fremdunternehmer angeben, nicht beides.');
        }
        if ($order->vehicle_id !== null && ! Vehicle::whereKey($order->vehicle_id)->exists()) {
            $this->fail('Das Fahrzeug wurde nicht gefunden.');
        }
        foreach (['driver_id', 'driver2_id'] as $field) {
            if ($order->{$field} !== null && ! Driver::whereKey($order->{$field})->exists()) {
                $this->fail('Der Fahrer wurde nicht gefunden.');
            }
        }
        if ($order->driver2_id !== null && $order->driver_id === null) {
            $this->fail('Bitte zuerst Fahrer 1 angeben, dann Fahrer 2.');
        }
        if ($order->driver_id !== null && $order->driver_id === $order->driver2_id) {
            $this->fail('Fahrer 1 und Fahrer 2 dürfen nicht dieselbe Person sein.');
        }
    }

    /**
     * Hinweise zur Zuweisung. Nie eine Sperre, jeder Hinweis nennt, was zu prüfen ist.
     *
     * @param  array{trips: Collection, absences: Collection, blocks: Collection}|null  $pool  schon geladene Fahrten, Abwesenheiten und Sperren (Plantafel), sonst werden sie geladen
     * @return list<array{code: string, field: string, text: string, state?: string, day?: string, other?: string}> state, day und other nur bei Terminkonflikten
     */
    public function warnings(TripOrder $order, ?array $pool = null): array
    {
        // Ein abgesagter Auftrag wird nicht mehr disponiert, es gibt nichts zu prüfen.
        if ($order->isCancelled()) {
            return [];
        }
        $order->loadMissing(['vehicle', 'driver', 'driver2']);
        $from = $order->date_from;
        $to = $order->date_to ?? $from;
        if ($from !== null && ($order->vehicle_id !== null || $order->driver_id !== null)) {
            if ($pool === null) {
                $this->availability->link(collect([$order]));
                $pool = $this->availability->pool($from, $order->busyUntilDay());
            }
        }
        $out = [];
        $add = function (string $code, string $field, string $text, array $conflict = []) use (&$out) {
            $out[] = ['code' => $code, 'field' => $field, 'text' => $text] + $conflict;
        };

        $comparison = app(RouteComparison::class);
        $clock = fn (Carbon $c) => $c->copy()->timezone('Europe/Berlin')->format('d.m., H:i');
        foreach ($comparison->closed($order) ? [] : $order->loadMissing('legs')->legs as $leg) {
            foreach ($comparison->legTimes($leg) as $field => $t) {
                if ($t['state'] === 'zu_knapp') {
                    $add('route_times', $field, "„{$t['label']}“ um {$clock($t['entered'])} Uhr ist zu knapp. Nach der geplanten Strecke ist es frühestens {$clock($t['planned'])} Uhr.");
                }
            }
        }

        $vehicle = $order->vehicle;
        if ($vehicle !== null) {
            if ($order->vehicle_type !== null && $vehicle->type !== $order->vehicle_type) {
                $add('vehicle_type', 'vehicle', "Gebucht ist {$order->vehicle_type->label()}, das Fahrzeug {$vehicle->display_name} ist ein(e) {$vehicle->type->label()}.");
            }
            $count = $this->passengerCount($order->passengers === null ? null : (string) $order->passengers);
            if ($count !== null && $vehicle->seats !== null && $vehicle->seats < $count) {
                $add('seats', 'vehicle', "Das Fahrzeug {$vehicle->display_name} hat {$vehicle->seats} Sitzplätze, vorgesehen sind {$count} Fahrgäste.");
            }
            foreach ($this->deadlineProblems($vehicle, Vehicle::DEADLINES, $to) as $text) {
                $add('vehicle_deadline', 'vehicle', "Fahrzeug {$vehicle->display_name}: $text");
            }
            if ($from !== null) {
                $block = $this->availability->block($order, $vehicle->id, $pool['blocks']);
                if ($block !== null) {
                    $text = $this->availability->describeAbsence($block);
                    // Schon gefahren: Umplanen geht nicht mehr, dann stimmt der Zeitraum der Sperre nicht
                    $add('vehicle_blocked', 'vehicle', $order->status === TripOrderStatus::Erledigt
                        ? "Der Bus {$vehicle->display_name} war in dieser Zeit gesperrt ($text), ist aber gefahren. Bitte die Sperre beim Fahrzeug berichtigen."
                        : "Das Fahrzeug {$vehicle->display_name} ist gesperrt ($text).", ['state' => 'blocked', 'day' => $from->max($block->start_date)->toDateString(), 'other' => $text]);
                }
                $this->addConflict($add, $from, 'vehicle', 'vehicle', "Das Fahrzeug {$vehicle->display_name}", $this->availability->vehicle($order, $vehicle->id, $pool['trips']));
            }
        }

        if ($order->journey_id !== null && $from !== null) {
            $others = $this->sameBus->stay($order, $pool['journeys'][$order->journey_id] ?? $this->journeyTrips([$order->journey_id])->first() ?? collect())->where('id', '!=', $order->id);
            $this->addOtherCrew($add, $order, $others);
            $this->addTimeClash($add, $order, $others);
        }

        // Nur bei Fahrten nach Strecke: Im Festpreis ist die Besatzung enthalten, beim Ausflug zählt die Hin- und Rückfahrt
        $section = $order->instruction_only || $order->driver_id === null ? null : $order->loadMissing('legs.section')->legs->first()?->section;
        if ($section?->isByRoute() && $order->driver2_id !== null && $section->drivers < 2) {
            $add('drivers', 'driver2', 'Im Auftrag ist nur ein Fahrer berechnet. Soll der Kunde den zweiten bezahlen, fügen Sie ihn in der Rechnung als eigene Position hinzu.');
        } elseif ($section?->isByRoute() && $order->driver2_id === null && $section->drivers > 1) {
            $add('drivers', 'driver2', 'Im Auftrag sind zwei Fahrer berechnet, Fahrer 2 ist noch nicht eingeteilt.');
        }

        foreach (['driver' => $order->driver, 'driver2' => $order->driver2] as $field => $driver) {
            if ($driver === null) {
                continue;
            }
            foreach ($this->deadlineProblems($driver, Driver::DEADLINES, $to) as $text) {
                $add('driver_deadline', $field, "{$driver->display_name}: $text");
            }
            if ($vehicle !== null && ! $this->mayDrive($driver, $vehicle)) {
                $add('license', $field, "{$driver->display_name} hat keine passende Führerscheinklasse für {$vehicle->display_name} (nötig: ".($this->needsD($vehicle) ? 'D oder DE' : 'D1, D1E, D oder DE').').');
            }
            if ($from !== null) {
                $absence = $this->availability->absence($order, $driver->id, $pool['absences']);
                if ($absence !== null) {
                    $add('absence', $field, "{$driver->display_name} ist abwesend ({$this->availability->describeAbsence($absence)}).", ['state' => 'absent', 'day' => $from->max($absence->start_date)->toDateString(), 'other' => $this->availability->describeAbsence($absence)]);
                }
                $this->addConflict($add, $from, 'driver', $field, $driver->display_name, $this->availability->driver($order, $driver->id, $pool['trips']));
            }
        }

        return $out;
    }

    /** Alle Fahrten dieser Reisen, die stattfinden. @param iterable<?string> $journeyIds @return Collection<string, Collection<int, TripOrder>> */
    public function journeyTrips(iterable $journeyIds): Collection
    {
        return TripOrder::whereIn('journey_id', collect($journeyIds)->filter()->unique()->values())->whereNull('cancelled_at')->with(['legs', 'vehicle', 'driver', 'driver2'])->get()->toBase()->groupBy('journey_id');
    }

    /**
     * Bleibt der Bus am Ziel, haben alle Fahrten denselben Bus und dieselben Fahrer. Verschieden eingeteilt sein können nur ältere Fahrten
     * oder solche, von denen eine schon rückerfasst war. Der Hinweis nennt die erste, die abweicht.
     *
     * @param  Collection<int, TripOrder>  $others  die anderen Fahrten des Einsatzes
     */
    private function addOtherCrew(callable $add, TripOrder $order, Collection $others): void
    {
        $bus = fn (TripOrder $t) => $t->vehicle_id ?? $t->external_company;
        $drivers = fn (TripOrder $t) => collect([$t->driver_id, $t->driver2_id])->filter()->sort()->values()->all();
        $names = fn (TripOrder $t) => collect([$t->driver, $t->driver2])->filter()->map(fn (Driver $d) => $d->display_name)->implode(' und ');

        $other = $bus($order) === null ? null : $others->first(fn (TripOrder $t) => $bus($t) !== null && $bus($t) !== $bus($order));
        if ($other !== null) {
            $add('other_bus', 'vehicle', "„{$other->title}“ ist mit einem anderen Bus eingeteilt: ".($other->vehicle?->display_name ?? $other->external_company).'. Der Bus bleibt am Reiseziel, deshalb muss es für alle Fahrten derselbe sein.');
        }
        $other = $drivers($order) === [] ? null : $others->first(fn (TripOrder $t) => $drivers($t) !== [] && $drivers($t) !== $drivers($order));
        if ($other !== null) {
            $add('other_driver', 'driver', "„{$other->title}“ ist mit anderen Fahrern eingeteilt: {$names($other)}. Der Bus bleibt am Reiseziel, deshalb müssen es für alle Fahrten dieselben sein.");
        }
    }

    /** Ausflug vor der Ankunft, nach der Abfahrt zur Rückfahrt oder zwei zugleich: Hier hilft kein anderer Bus, nur eine andere Uhrzeit. @param Collection<int, TripOrder> $others */
    private function addTimeClash(callable $add, TripOrder $order, Collection $others): void
    {
        foreach ($order->status === TripOrderStatus::Erledigt ? [] : $others as $other) {
            $text = $this->sameBus->timeClash($order->loadMissing('legs'), $other);
            if ($text !== null) {
                // Rot auf der Plantafel wird nur ein Balken in der Zeile eines Busses
                $add('trip_times', 'vehicle', "$text Bitte die Uhrzeiten berichtigen.", $order->vehicle_id === null ? [] : [
                    'state' => 'busy', 'day' => $order->date_from->max($other->date_from)->toDateString(), 'other' => $this->availability->describe($other),
                ]);
            }
        }
    }

    /** @param array{state: string, trip: TripOrder, minutes: ?int}|null $hit */
    private function addConflict(callable $add, Carbon $from, string $code, string $field, string $who, ?array $hit): void
    {
        if ($hit === null) {
            return;
        }
        // Der Tag, an dem beide Fahrten zusammentreffen: der Beginn der späteren
        $conflict = ['state' => $hit['state'], 'day' => $from->max($hit['trip']->date_from)->toDateString(), 'other' => $this->availability->describe($hit['trip'])];
        if ($hit['state'] === 'tight') {
            $add("{$code}_tight", $field, "$who hat {$this->availability->describeGap($hit)}.", $conflict);
        } elseif ($hit['state'] === 'same_day') {
            $add("{$code}_same_day", $field, "$who fährt am selben Tag auch um {$this->availability->time($hit['trip'])}: {$hit['trip']->title}. Bitte prüfen, ob die Zeit dazwischen reicht.", $conflict);
        } else {
            $add("{$code}_busy", $field, "$who ist schon eingesetzt: {$this->availability->describe($hit['trip'])}.", $conflict);
        }
    }

    /**
     * Fristen, die bis zum Ende der Fahrt abgelaufen sind. Ohne Datum der Fahrt zählt der heutige Tag.
     *
     * @param  array<string, string>  $deadlines  Spalte => Bezeichnung
     * @return list<string>
     */
    private function deadlineProblems(Vehicle|Driver $model, array $deadlines, ?Carbon $end): array
    {
        $end = ($end ?? now())->copy()->startOfDay();
        $out = [];
        foreach ($deadlines as $column => $label) {
            $date = $model->{$column};
            if ($date !== null && $date->copy()->startOfDay()->lt($end)) {
                $out[] = $date->copy()->startOfDay()->lt(now()->startOfDay())
                    ? "$label ist seit {$date->format('d.m.Y')} abgelaufen."
                    : "$label läuft am {$date->format('d.m.Y')} ab, vor dem Ende der Fahrt.";
            }
        }

        return $out;
    }

    /**
     * Für die Auswahl vor dem Einteilen: Busse und Fahrer, bei denen bis zum Ende der Fahrt eine Frist abläuft. Karte und Fahrzeugeinheit
     * werden ohnehin alle paar Wochen ausgelesen: Hier zählt nur, was heute schon überfällig ist, sonst stünde der Hinweis bei jedem.
     *
     * @return array{vehicles: array<string, string>, drivers: array<string, string>} Hinweis nach ID
     */
    public function deadlineNotes(Carbon $end): array
    {
        $notes = fn (Collection $all, array $deadlines, array $routine) => $all->mapWithKeys(fn (Vehicle|Driver $m) => [$m->id => implode(' ', [
            ...$this->deadlineProblems($m, array_diff_key($deadlines, $routine), $end),
            ...$this->deadlineProblems($m, array_intersect_key($deadlines, $routine), now()),
        ])])->filter()->all();

        return [
            'vehicles' => $notes(Vehicle::all()->toBase(), Vehicle::DEADLINES, Vehicle::WARN_DAYS_OVERRIDE),
            'drivers' => $notes(Driver::all()->toBase(), Driver::DEADLINES, Driver::WARN_DAYS_OVERRIDE),
        ];
    }

    /**
     * Der Auftrag ist neu gedruckt: Der Fahrer bekommt den jetzigen Stand, der Hinweis „geändert“ entfällt. Hat ihn inzwischen jemand
     * noch einmal geändert, bleibt er stehen.
     */
    public function printed(TripOrder $order): void
    {
        if ($order->status === TripOrderStatus::Ausgegeben && $order->changed_at !== null) {
            TripOrder::whereKey($order->id)->where('changed_at', $order->changed_at)->update(['changed_at' => null]);
        }
    }

    /** Große Busse brauchen D oder DE, kleine (bis 16 Fahrgäste) genügt auch D1 oder D1E. */
    private function needsD(Vehicle $vehicle): bool
    {
        return $vehicle->seats === null || $vehicle->seats > self::D1_MAX_SEATS;
    }

    private function mayDrive(Driver $driver, Vehicle $vehicle): bool
    {
        $classes = (array) $driver->license_classes;
        $allowed = $this->needsD($vehicle) ? ['D', 'DE'] : ['D1', 'D1E', 'D', 'DE'];

        return array_intersect($allowed, $classes) !== [];
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['assignment' => [$message]]);
    }
}
