<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Enums\TripOrderStatus;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Driver;
use App\Models\JourneySection;
use App\Models\TripOrder;
use App\Models\Vehicle;
use App\Support\TripFrame;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Der eine Weg, Fahrtaufträge anzulegen und zu disponieren. Das Ausgeben (Nummer, Fahrer-PDF) kommt in einem späteren Schritt.
 */
class TripOrderService
{
    public function __construct(private readonly NumberRangeService $numbers, private readonly TripAvailability $availability, private readonly TripDeployments $deployments) {}

    /** Fahrzeuge bis zu so vielen Sitzplätzen dürfen mit Klasse D1 gefahren werden (höchstens 16 Fahrgäste, Klasse D1 nach FeV). */
    private const D1_MAX_SEATS = 17;

    /** Daran erkennt assign(), ob inzwischen jemand anders eingeteilt hat */
    public const BASE = ['vehicle_id', 'external_company', 'driver_id', 'driver2_id', 'date_from', 'date_to', ...self::BASE_TIMES];

    public const BASE_TIMES = ['depot_departure_at', 'depot_return_at'];

    /**
     * Fahrzeug (eigenes oder Fremdunternehmer), Fahrer 1 und 2 und die Eckdaten zuweisen. Prüfungen sind **Warnungen** (siehe
     * warnings()), nie eine Sperre: Der Disponent entscheidet. Hart abgelehnt werden nur unmögliche Angaben.
     *
     * Nach dem Ausgeben (Nummer vergeben) ist jede Änderung an Fahrzeug, Fahrern und Terminen nur mit Begründung möglich und wird
     * protokolliert. Erledigte und abgerechnete Aufträge sind gesperrt.
     *
     * @param  array<string, mixed>  $data  Schlüssel aus TripOrder::$fillable; fehlende Schlüssel bleiben unverändert
     * @param  array<string, ?string>|null  $base  Einteilung, die der Benutzer beim Ändern vor sich hatte (Schlüssel aus self::BASE). Hat
     *                                             inzwischen jemand anders eingeteilt, wird nichts überschrieben.
     * @param  string  $scope  Für wen eine geänderte Einteilung (TripDeployments::ASSIGNMENT) gilt: `leg` nur dieser Auftrag, `unit` der Eintrag der
     *                         Plantafel, `chain` alle Strecken, zwischen denen der Bus am Ziel bleibt. Zeiten gelten immer nur für diesen Auftrag.
     */
    public function assign(TripOrder $order, array $data, ?string $reason = null, ?array $base = null, string $scope = 'leg'): TripOrder
    {
        // Die Zustiegsstellen kommen als Liste unter „boardings“ und ersetzen die vorhandenen; fehlt der Schlüssel, bleiben sie.
        $boardings = array_key_exists('boardings', $data) ? $this->normalizeBoardings((array) $data['boardings']) : null;
        unset($data['boardings']);

        return DB::transaction(function () use ($order, $data, $boardings, $reason, $base, $scope) {
            $order = TripOrder::lockForUpdate()->findOrFail($order->id);

            $this->assertNotCancelled($order);
            if ($order->status === TripOrderStatus::Erledigt || $order->billing_status === 'abgerechnet') {
                $this->fail('Dieser Fahrtauftrag ist rückerfasst und kann nicht mehr geändert werden.');
            }

            $this->assertUnchangedSince($order, $base ?? []);

            // Vor dem Ändern: Danach unterscheidet sich dieser Auftrag von den anderen seines Eintrags
            $mates = $scope === 'leg' ? collect() : $this->deployments->{$scope}($order)->reject(fn (TripOrder $t) => $t->id === $order->id || $this->deployments->isLocked($t));

            $order->fill($data);
            $assignment = array_intersect_key($order->getDirty(), array_flip(TripDeployments::ASSIGNMENT));
            $this->syncDates($order);
            $this->validateAssignment($order);

            $issued = $order->isIssued();
            $changes = array_diff_key($order->getDirty(), array_flip(['driver_note', 'notes', 'collective_only']));
            $boardingsChanged = $boardings !== null && $boardings !== $this->currentBoardings($order);
            if ($boardingsChanged) {
                $changes['boardings'] = true;
            }
            if ($issued && $changes !== [] && blank($reason)) {
                $this->fail('Der Fahrtauftrag ist schon ausgegeben. Bitte eine Begründung für die Änderung angeben.');
            }

            // Vor dem Ausgeben folgt der Stand der Zuweisung; danach bleibt er „ausgegeben“.
            if (! $issued) {
                $order->status = $this->isComplete($order) ? TripOrderStatus::Disponiert : TripOrderStatus::Entwurf;
            }
            $order->save();

            if ($boardingsChanged) {
                $order->boardings()->delete();
                foreach ($boardings as $i => $row) {
                    $order->boardings()->create($row + ['position' => $i + 1]);
                }
            }

            if ($issued && $changes !== []) {
                AuditLog::record('reassigned', $order, null, ['reason' => $reason, 'fields' => array_keys($changes)]);
            }
            foreach ($assignment === [] ? [] : $mates as $mate) {
                $this->assignMate(TripOrder::lockForUpdate()->findOrFail($mate->id), $assignment, $reason);
            }

            return $order->fresh(['vehicle', 'driver', 'driver2', 'boardings']);
        });
    }

    /** Dieselbe Einteilung für eine weitere Strecke der Reise. Scheitert eine, wird keine geändert. */
    private function assignMate(TripOrder $order, array $assignment, ?string $reason): void
    {
        $order->fill($assignment);
        if (! $order->isDirty()) {
            return;
        }
        $fields = array_keys($order->getDirty());
        try {
            $this->validateAssignment($order);
        } catch (ValidationException $e) {
            $this->fail("{$order->title}: {$e->getMessage()}");
        }
        if ($order->isIssued()) {
            if (blank($reason)) {
                $this->fail("Der Fahrtauftrag „{$order->title}“ derselben Reise ist schon ausgegeben. Bitte eine Begründung für die Änderung angeben.");
            }
            AuditLog::record('reassigned', $order, null, ['reason' => $reason, 'fields' => $fields]);
        } else {
            $order->status = $this->isComplete($order) ? TripOrderStatus::Disponiert : TripOrderStatus::Entwurf;
        }
        $order->save();
    }

    /**
     * Bleibt der Bus nach dieser Strecke am Ziel, oder fährt er bis zur nächsten Strecke der Reise nach Hause? Danach sind die beiden Strecken
     * gemeinsam oder getrennt einzuteilen. Bus und Fahrer bleiben eingetragen; die Zeiten am Betriebshof kennt nur der Disponent.
     */
    public function setStay(TripOrder $order, bool $stays): TripOrder
    {
        return DB::transaction(function () use ($order, $stays) {
            $order = TripOrder::lockForUpdate()->findOrFail($order->id);
            $this->assertNotCancelled($order);
            $line = $this->deployments->line($order)->values();
            $next = $line->get($line->search(fn (TripOrder $t) => $t->id === $order->id) + 1);
            if ($next === null) {
                $this->fail('Nach dieser Strecke fährt der Bus in dieser Reise nicht mehr.');
            }
            $next = TripOrder::lockForUpdate()->findOrFail($next->id);
            foreach ([$order, $next] as $leg) {
                if ($leg->isIssued() || $this->deployments->isLocked($leg)) {
                    $this->fail("Der Fahrtauftrag „{$leg->title}“ ist schon ausgegeben. Nehmen Sie zuerst die Ausgabe zurück.");
                }
            }
            $this->moveDepot($order, $next, $stays);

            return $order->fresh(['vehicle', 'driver', 'driver2', 'boardings']);
        });
    }

    /** Die Zeit, die durch den Wechsel etwas anderes bedeuten würde, wird geleert; die Abfahrt mit den Gästen bleibt erhalten. */
    private function moveDepot(TripOrder $a, TripOrder $b, bool $stays): void
    {
        if ($a->ends_at_depot === $stays) {
            $a->forceFill(['ends_at_depot' => ! $stays, 'depot_return_at' => null])->save();
        }
        if ($b->starts_at_depot === $stays) {
            $b->forceFill(['starts_at_depot' => ! $stays] + ($stays
                ? ['depot_departure_at' => $b->departure_at, 'departure_at' => null]
                : ['departure_at' => $b->departure_at ?? $b->depot_departure_at, 'depot_departure_at' => null]))->save();
        }
    }

    /**
     * Neue Aufträge an die übrigen Strecken desselben Busses anschließen: Beide Seiten müssen sich einig sein, wo der Bus dazwischen ist, und eine nachträglich
     * gebuchte Strecke übernimmt Bus und Fahrer ihrer Nachbarn.
     *
     * @param  list<TripOrder>  $created
     * @param  list<string>  $kinds
     */
    private function connect(array $created, string $journeyId, array $kinds): void
    {
        $new = array_column($created, 'id');
        foreach ($this->deployments->lines([$journeyId]) as $line) {
            $line = $line->values();
            $old = $line->keys()->reject(fn (int $i) => in_array($line[$i]->id, $new, true));
            if ($old->count() === $line->count()) {
                continue;
            }
            foreach ($line->slice(0, -1) as $i => $a) {
                $b = $line[$i + 1];
                if ($a->ends_at_depot === $b->starts_at_depot || ($old->contains($i) && $old->contains($i + 1)) || $a->isIssued() || $b->isIssued()) {
                    continue;
                }
                // War schon vorher eine Strecke auf der anderen Seite, ist bekannt, dass der Bus nach Hause fährt. Sonst zählt die Planung.
                $home = ($old->contains($i) && $old->max() > $i) || ($old->contains($i + 1) && $old->min() <= $i)
                    || TripFrame::depots($a->section->kind->value, $kinds, $a->route['trip'] ?? null)['ends_at_depot']
                    || TripFrame::depots($b->section->kind->value, $kinds, $b->route['trip'] ?? null)['starts_at_depot'];
                $this->moveDepot($a, $b, ! $home);
            }
            foreach ($line as $i => $leg) {
                if ($old->contains($i)) {
                    continue;
                }
                $chain = $this->deployments->chain($leg)->values();
                $at = $chain->search(fn (TripOrder $t) => $t->id === $leg->id);
                $from = $chain->slice(0, $at)->reverse()->concat($chain->slice($at + 1))->first(fn (TripOrder $t) => $t->vehicle_id || $t->driver_id || filled($t->external_company));
                if ($from !== null) {
                    $leg->forceFill($from->only(TripDeployments::ASSIGNMENT));
                    $leg->status = $this->isComplete($leg) ? TripOrderStatus::Disponiert : TripOrderStatus::Entwurf;
                    $leg->save();
                }
            }
        }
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

    /** @return list<array{place: string, time: ?string, passengers: ?string}> */
    private function currentBoardings(TripOrder $order): array
    {
        return $order->boardings()->get()->map(fn ($b) => ['kind' => $b->kind, 'place' => $b->place, 'time' => $b->time, 'passengers' => $b->passengers])->all();
    }

    /** Die erste Zahl aus einer Personenzahl wie „20“ oder „ca. 20 Pers.“; null, wenn keine Zahl darin steht. */
    private function passengerCount(?string $text): ?int
    {
        return $text !== null && preg_match('/\d+/', $text, $m) === 1 ? (int) $m[0] : null;
    }

    /**
     * Ausgeben: Nummer vergeben, Stand „ausgegeben“. Nur ein disponierter Auftrag (Fahrzeug und Fahrer oder Fremdunternehmer) wird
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
            if ($order->status !== TripOrderStatus::Disponiert) {
                $this->fail('Bitte zuerst Fahrzeug und Fahrer zuweisen (oder einen Fremdunternehmer eintragen).');
            }
            if (! $order->hasTimes()) {
                $this->fail("Bitte zuerst {$order->labels()['missing']} mit Datum und Uhrzeit eintragen.");
            }

            // Nach einem Zurücknehmen gilt die alte Nummer weiter: keine Lücke und keine zweite Nummer für denselben Auftrag.
            $number = $order->number ?? $this->numbers->next('fahrtauftrag');
            $order->forceFill([
                'number' => $number, 'status' => TripOrderStatus::Ausgegeben, 'issued_at' => now(), 'issued_by' => auth()->id(),
            ])->save();
            AuditLog::record('issued', $order, null, ['number' => $number]);

            return $order->fresh(['vehicle', 'driver', 'driver2']);
        });
    }

    /**
     * Ausgabe zurücknehmen (zu früh ausgegeben): Der Auftrag ist wieder frei änderbar und behält seine Nummer. Die Begründung steht
     * mit dem Zeitpunkt der bisherigen Ausgabe im Änderungsprotokoll.
     */
    public function revoke(TripOrder $order, string $reason): TripOrder
    {
        return DB::transaction(function () use ($order, $reason) {
            $order = TripOrder::lockForUpdate()->findOrFail($order->id);

            $this->assertNotCancelled($order);
            if ($order->status !== TripOrderStatus::Ausgegeben || $order->billing_status === 'abgerechnet') {
                $this->fail('Zurücknehmen lässt sich nur ein ausgegebener, noch nicht rückerfasster Fahrtauftrag.');
            }

            $issuedAt = $order->issued_at?->toIso8601String();
            $order->forceFill([
                'status' => $this->isComplete($order) ? TripOrderStatus::Disponiert : TripOrderStatus::Entwurf,
                'issued_at' => null, 'issued_by' => null,
            ])->save();
            AuditLog::record('issue_revoked', $order, null, ['number' => $order->number, 'reason' => trim($reason), 'issued_at' => $issuedAt]);

            return $order->fresh(['vehicle', 'driver', 'driver2']);
        });
    }

    private function assertNotCancelled(TripOrder $order): void
    {
        if ($order->isCancelled()) {
            $this->fail($order->journey_section_id === null
                ? 'Diese Fahrt ist gestrichen. Wählen Sie zuerst „Fahrt findet doch statt“.'
                : 'Dieser Fahrtauftrag ist mit der Reise abgesagt. Nehmen Sie zuerst auf der Reise die Absage zurück.');
        }
    }

    /** Disponiert heißt: ein Fahrzeug (eigenes oder fremdes) und ein Fahrer sind zugewiesen, oder ein Fremdunternehmer fährt komplett. */
    private function isComplete(TripOrder $order): bool
    {
        return ($order->vehicle_id !== null && $order->driver_id !== null) || filled($order->external_company);
    }

    /** Beginn und Ende (Tage) folgen den Zeiten des Einsatzes, in deutscher Zeit. Listen, Plantafel und Abrechnung nutzen die Tage. */
    private function syncDates(TripOrder $order): void
    {
        foreach (['date_from' => 'depot_departure_at', 'date_to' => 'depot_return_at'] as $day => $moment) {
            if ($order->{$moment} !== null) {
                $order->{$day} = $order->{$moment}->copy()->setTimezone(TripAvailability::TIMEZONE)->toDateString();
            }
        }
    }

    private function validateTimes(TripOrder $order): void
    {
        [$out, $back] = [$order->depot_departure_at, $order->depot_return_at];
        $labels = $order->labels();
        // Eine Zeit allein bleibt nur stehen, wenn setStay() die andere geleert hat
        if (($out === null) !== ($back === null) && $order->isDirty(self::BASE_TIMES)) {
            $this->fail("Bitte {$labels['missing']} beide angeben.");
        }
        if ($out === null || $back === null) {
            return;
        }
        if ($back->lte($out)) {
            $this->fail($order->starts_at_depot && $order->ends_at_depot
                ? 'Die Rückkehr zum Betriebshof muss nach der Abfahrt am Betriebshof liegen.'
                : "„{$labels['end']}“ muss nach „{$labels['start']}“ liegen.");
        }
        if (! $order->starts_at_depot) {
            // Der Bus steht schon am Ziel: Die Gäste steigen vor der Abfahrt ein
            if ($order->staging_at?->gt($out)) {
                $this->fail('Die Bereitstellung muss vor der Abfahrt liegen.');
            }

            return;
        }
        foreach (['staging_at' => 'Die Bereitstellung beim Kunden', 'departure_at' => 'Die Abfahrt beim Kunden'] as $field => $label) {
            if ($order->{$field} !== null && ! $order->{$field}->betweenIncluded($out, $back)) {
                $this->fail("$label muss zwischen der Abfahrt am Betriebshof und ".($order->ends_at_depot ? 'der Rückkehr' : 'der Ankunft am Ziel').' liegen.');
            }
        }
        if ($order->staging_at !== null && $order->departure_at !== null && $order->staging_at->gt($order->departure_at)) {
            $this->fail('Die Bereitstellung beim Kunden liegt nach der Abfahrt beim Kunden.');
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
        $this->validateTimes($order);
        if ($order->date_from !== null && $order->date_to !== null && $order->date_to->lt($order->date_from)) {
            $this->fail('Das Ende der Fahrt liegt vor dem Beginn.');
        }
    }

    /**
     * Hinweise zur Zuweisung. Nie eine Sperre, jeder Hinweis nennt, was zu prüfen ist.
     *
     * @param  array{trips: Collection, absences: Collection, away: list<array<string, mixed>>}|null  $pool  schon geladene Fahrten und Abwesenheiten (Plantafel), sonst werden sie geladen
     * @return list<array{code: string, field: string, text: string, state?: string, day?: string, other?: string}>  state, day und other nur bei Terminkonflikten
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
            $pool ??= $this->availability->pool($from, $to);
        }
        $out = [];
        $add = function (string $code, string $field, string $text, array $conflict = []) use (&$out) {
            $out[] = ['code' => $code, 'field' => $field, 'text' => $text] + $conflict;
        };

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
                $this->addConflict($add, $from, 'vehicle', 'vehicle', "Das Fahrzeug {$vehicle->display_name}", $this->availability->vehicle($order, $vehicle->id, $pool));
            }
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
                $absence = $this->availability->absence($order, $driver->id, $pool['absences']) ?? $this->availability->absenceDuringStay($order, $driver->id, $pool);
                if ($absence !== null) {
                    $add('absence', $field, "{$driver->display_name} ist abwesend ({$this->availability->describeAbsence($absence)}).", ['state' => 'absent', 'day' => $from->max($absence->start_date)->toDateString(), 'other' => $this->availability->describeAbsence($absence)]);
                }
                $this->addConflict($add, $from, 'driver', $field, $driver->display_name, $this->availability->driver($order, $driver->id, $pool));
            }
        }

        return $out;
    }

    /** @param array<string, mixed>|null $hit siehe TripAvailability::vehicle() */
    private function addConflict(callable $add, Carbon $from, string $code, string $field, string $who, ?array $hit): void
    {
        if ($hit === null) {
            return;
        }
        if ($hit['state'] === 'away') {
            $add("{$code}_away", $field, "$who ist {$this->availability->describeAway($hit)}.", ['state' => 'away', 'day' => $from->toDateString(), 'other' => $hit['away']['title']]);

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

    /**
     * Legt zu einer festgeschriebenen Auftragsbestätigung je Strecke und Bus einen Fahrtauftrag als Entwurf an: Fahrzeugtyp vorbelegt,
     * Fahrzeug und Fahrer offen, Strecke aus der festgehaltenen Fahrtbeschreibung der Auftragsbestätigung.
     *
     * Wiederholbar und nie zerstörend: Ein Bus, zu dem schon ein Fahrtauftrag besteht (auch aus einer früheren Auftragsbestätigung
     * derselben Reise), wird übersprungen; nichts wird gelöscht oder überschrieben. Weniger Busse als zuvor lassen vorhandene Aufträge
     * stehen, das entscheidet der Disponent.
     *
     * @return list<TripOrder> die neu angelegten Fahrtaufträge
     */
    public function createFromConfirmation(Document $document): array
    {
        if ($document->type !== DocumentType::Auftragsbestaetigung || $document->isDraft()) {
            return [];
        }

        return DB::transaction(function () use ($document) {
            $created = [];
            $sections = JourneySection::where('journey_id', $document->journey_id)->get(['id', 'kind', 'title', 'start_on'])->keyBy('id');
            $kinds = $sections->map(fn (JourneySection $s) => $s->kind->value)->values()->all();

            foreach ($document->tour_snapshot['sections'] ?? [] as $section) {
                $sectionId = $section['section_id'] ?? null;
                if ($sectionId === null) {
                    continue;
                }
                $trip = $section['trip'] ?? null;
                $kind = $section['kind'] ?? null;
                $frame = TripFrame::depots($kind, $kinds, $trip) + TripFrame::days(
                    $kind, $kinds, $section, $sections->get($sectionId)?->start_on?->toDateString(),
                    $document->service_date_from?->toDateString(), $document->service_date_to?->toDateString(),
                );

                foreach ($section['vehicles'] ?? [] as $vehicle) {
                    $type = $vehicle['type'] ?? null;
                    for ($bus = 1; $bus <= max(1, (int) ($vehicle['count'] ?? 1)); $bus++) {
                        $exists = TripOrder::where(['journey_section_id' => $sectionId, 'vehicle_type' => $type, 'bus_no' => $bus])->exists();
                        if ($exists) {
                            continue;
                        }

                        $order = new TripOrder;
                        $order->forceFill([
                            'status' => TripOrderStatus::Entwurf,
                            'journey_section_id' => $sectionId,
                            'document_id' => $document->id,
                            'customer_id' => $document->customer_id,
                            // Die Bezeichnung der Strecke, wie sie jetzt in der Reise steht (vielleicht von Hand geändert)
                            'title' => $sections->get($sectionId)?->title ?? $section['title'] ?? $trip['title'] ?? $section['kind_label'] ?? 'Fahrt',
                            'trip_kind' => $trip['trip_kind'] ?? 'gelegenheit',
                            'vehicle_type' => $type,
                            'bus_no' => $bus,
                            // Die Strecke ohne Preise: die Grundlage des Fahrer-PDFs
                            'route' => array_diff_key($section, ['vehicles' => 1]),
                            'created_by' => auth()->id(),
                        ] + $frame)->save();
                        $created[] = $order;
                    }
                }
            }
            if ($created !== []) {
                $this->connect($created, $document->journey_id, $kinds);
                $created = array_map(fn (TripOrder $t) => $t->fresh(), $created);
            }

            return $created;
        });
    }
}
