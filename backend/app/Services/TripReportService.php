<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\TripOrderStatus;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\TripOrder;
use App\Models\TripOrderLeg;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Rückerfassung: Das Büro tippt das Erfassungsblatt des Fahrers ein und setzt den Fahrtauftrag auf „erledigt“.
 *
 * Erfasst wird ab dem ersten Fahrttag, je Strecke ein Abschnitt. Pflicht ist, was Rechnung und Auslandsanteil brauchen
 * (`missingFields()`): Kilometerstände am Anfang und Ende jeder Strecke (nicht bei Fremdunternehmern), beide Kilometerstände je
 * Grenze, der Betrag bei Leistungen und Kosten. Zwischenspeichern geht auch ohne sie, abschließen nicht. Alles andere sind
 * Hinweise; abgelehnt wird nur Unmögliches. Solange nicht abgerechnet ist, lässt sich „erledigt“ zurücknehmen.
 */
class TripReportService
{
    /** Ab dieser Abweichung der gefahrenen von den geplanten Kilometern gibt es einen Hinweis (Anteil). */
    private const KM_TOLERANCE = 0.15;

    public function __construct(
        private readonly TripOrderPdf $sheet,
        private readonly NumberRangeService $numbers,
        private readonly TripOrderService $orders,
    ) {}

    /**
     * Die gespeicherten Angaben; solange noch nichts gespeichert ist, die Zeilen wie auf dem Erfassungsblatt vorbelegt.
     *
     * @return array<string, mixed>
     */
    public function report(TripOrder $order): array
    {
        $order->load(['legs.times', 'times', 'borders', 'extras', 'costs']);
        $saved = $order->times->isNotEmpty();

        return [
            'saved' => $saved,
            'legs' => $order->legs->map(fn (TripOrderLeg $leg) => [
                'id' => $leg->id, 'title' => $leg->title,
                'date_from' => $leg->date_from?->toDateString(), 'date_to' => $leg->date_to?->toDateString(),
                'times' => $saved ? $leg->times->toArray() : $this->prefilledTimes($leg),
                // Geplante Zeit je Ereignis („Ende am Betriebshof“ => „10.05.2027 18:30“), steht neben der tatsächlichen
                'planned_times' => (object) array_filter(array_column($this->sheet->eventRows($leg), 'planned', 'event')),
                'planned_km' => $this->plannedKm($leg),
            ])->all(),
            'abroad' => $this->goesAbroad($order),
            // Fahrt ins Ausland: Die Grenze ist Pflicht, die leere Zeile steht deshalb schon da
            'borders' => $order->borders->isEmpty() && $this->goesAbroad($order) ? [['country' => '', 'km_in' => null, 'km_out' => null, 'source' => 'fahrer']] : $order->borders->toArray(),
            'extras' => $order->extras->toArray(),
            'costs' => $order->costs->toArray(),
            'actual_passengers' => $order->actual_passengers,
            'driven_km' => $order->driven_km,
            // Fremdunternehmer nach Strecke: Ohne km-Stände braucht die Rechnung wenigstens die gefahrenen Kilometer
            'asks_driven_km' => $this->asksDrivenKm($order),
            'report_notes' => $order->report_notes,
            'editable' => $this->editable($order),
            'missing' => $this->missing($order),
            'missing_fields' => (object) array_column($this->missingFields($order), 'error', 'field'),
            // Ab dem letzten Fahrttag muss alles da sein: Was fehlt, ist dann ein Fehler und nicht mehr „kommt noch“
            'due' => $order->date_to === null || $order->date_to->toDateString() <= Carbon::today('Europe/Berlin')->toDateString(),
            'warnings' => $this->warnings($order),
            // Ausflug mit demselben Bus: Erfasst wird im Auftrag der Hin- und Rückfahrt
            'main_order' => $order->mainOrder()?->only(['id', 'number', 'title']),
        ];
    }

    /**
     * Speichern ersetzt alle Zeilen. Der Stand des Fahrtauftrags bleibt.
     *
     * @param  array<string, mixed>  $data  geprüfte Eingabe (TripReportController)
     */
    public function save(TripOrder $order, array $data): TripOrder
    {
        return DB::transaction(function () use ($order, $data) {
            $order = $this->lockEditable($order);
            $times = $this->timeRows($order, array_values($data['legs'] ?? []));
            $borders = array_values($data['borders'] ?? []);
            $this->assertPossible($order, array_values($data['legs'] ?? []), $times, $borders);

            $before = $this->snapshot($order);
            foreach (['times' => $times, 'borders' => $borders, 'extras' => array_values($data['extras'] ?? []), 'costs' => array_values($data['costs'] ?? [])] as $relation => $rows) {
                $order->{$relation}()->delete();
                foreach ($rows as $i => $row) {
                    $order->{$relation}()->create($row + ['position' => $i + 1]);
                }
            }
            $order->forceFill([
                'actual_passengers' => $data['actual_passengers'] ?? null,
                'driven_km' => $this->asksDrivenKm($order) ? ($data['driven_km'] ?? null) : null,
                'report_notes' => $data['report_notes'] ?? null,
            ])->save();

            $after = $this->snapshot($order);
            if ($before !== $after) {
                AuditLog::record('report_saved', $order, $before, $after);
            }

            return $order->fresh();
        });
    }

    /**
     * Die Zeilen aller Strecken in Fahrtreihenfolge, durchgehend nummeriert.
     *
     * @param  list<array{id: string, times: list<array<string, mixed>>}>  $legs
     * @return list<array<string, mixed>>
     */
    private function timeRows(TripOrder $order, array $legs): array
    {
        $given = array_column($legs, 'times', 'id');
        if (array_diff(array_keys($given), $order->legs()->pluck('id')->all()) !== []) {
            $this->fail('Die Strecken dieses Fahrtauftrags haben sich geändert. Bitte die Seite neu laden.');
        }

        return $order->legs()->get()->flatMap(fn (TripOrderLeg $leg) => array_map(
            fn (array $row) => $row + ['trip_order_leg_id' => $leg->id], array_values($given[$leg->id] ?? []),
        ))->all();
    }

    /** Fahrt abschließen. Fehlt die Nummer (nie ausgegeben), wird sie jetzt vergeben. */
    public function complete(TripOrder $order): TripOrder
    {
        return DB::transaction(function () use ($order) {
            $order = $this->lockEditable($order);

            if (($missing = $this->missing($order)) !== []) {
                $this->fail('Für die Rückerfassung fehlt noch: '.implode(', ', $missing).'.', array_column($this->missingFields($order), 'error', 'field'));
            }

            $number = $order->number ?? $this->numbers->next('fahrtauftrag');
            $order->forceFill([
                'number' => $number, 'status' => TripOrderStatus::Erledigt,
                'issued_at' => $order->issued_at ?? now(), 'issued_by' => $order->issued_by ?? auth()->id(),
                'completed_at' => now(), 'completed_by' => auth()->id(),
            ])->save();
            AuditLog::record('completed', $order, null, ['number' => $number]);
            // Der km-Stand läuft über die Ausflüge durch: Mit der Hin- und Rückfahrt sind auch sie erledigt
            $order->excursions()->each(fn (TripOrder $o) => $o->forceFill(['status' => TripOrderStatus::Erledigt, 'completed_at' => now(), 'completed_by' => auth()->id()])->save());
            // Erst hier geholt: Die Belege brauchen ihrerseits die Fahrtaufträge
            app(DocumentService::class)->takeReport($order);

            return $order->fresh();
        });
    }

    /** „Erledigt“ zurücknehmen: wieder „ausgegeben“, die Eingaben bleiben. Nur solange nicht abgerechnet. */
    public function reopen(TripOrder $order): TripOrder
    {
        return DB::transaction(function () use ($order) {
            $order = TripOrder::lockForUpdate()->findOrFail($order->id);
            $this->assertOwnReport($order);
            if ($order->status !== TripOrderStatus::Erledigt || $order->billing_status === 'abgerechnet') {
                $this->fail('Zurücknehmen lässt sich nur ein rückerfasster, noch nicht abgerechneter Fahrtauftrag.');
            }

            // Kilometer und Auslandsanteil stecken schon in den Beträgen, eine Korrektur käme dort nicht mehr an
            if (Document::where('journey_id', $order->journey_id)->where('type', DocumentType::Rechnung)->where('status', DocumentStatus::Entwurf)
                ->whereHas('lines', fn ($q) => $q->where('source_ref', 'like', 'km:%')->orWhere('source_ref', 'like', 'abroad:%'))->exists()) {
                $this->fail('Zu dieser Fahrt gibt es schon einen Rechnungsentwurf, der mit diesen Kilometern rechnet. Bitte zuerst den Entwurf löschen, danach die Rückerfassung zurücknehmen.');
            }

            $completedAt = $order->completed_at?->toIso8601String();
            $order->forceFill(['status' => TripOrderStatus::Ausgegeben, 'completed_at' => null, 'completed_by' => null])->save();
            $order->excursions()->each(function (TripOrder $o) {
                $o->forceFill(['status' => $o->issued_at !== null ? TripOrderStatus::Ausgegeben : TripOrderStatus::Entwurf, 'completed_at' => null, 'completed_by' => null]);
                app(TripOrderBuilder::class)->refreshStatus($o)->save();
            });
            AuditLog::record('report_reopened', $order, null, ['completed_at' => $completedAt]);

            return $order->fresh();
        });
    }

    /**
     * Ab dem ersten Fahrttag, sobald Bus und Fahrer feststehen. Wurde das Ausgeben oder eine Uhrzeit vergessen, hält das nach der Fahrt
     * niemanden mehr auf.
     */
    public function editable(TripOrder $order): bool
    {
        $m = $order->missing();

        return ! $order->isCancelled() && ! $order->instruction_only && $order->billing_status !== 'abgerechnet' && $order->status !== TripOrderStatus::Erledigt
            && ! $m['vehicle'] && ! $m['driver'] && $this->hasBegun($order);
    }

    private function hasBegun(TripOrder $order): bool
    {
        return $order->date_from !== null && $order->date_from->toDateString() <= Carbon::today('Europe/Berlin')->toDateString();
    }

    /**
     * Was für „erledigt“ noch fehlt, in Worten. Grundlage sind die gespeicherten Zeilen.
     *
     * @return list<string>
     */
    public function missing(TripOrder $order): array
    {
        return array_values(array_unique(array_column($this->missingFields($order), 'label')));
    }

    /**
     * Die leeren Pflichtfelder: Name des Felds im Formular, Bezeichnung für die Meldung oben und Text am Feld. Einzige Stelle für
     * diese Regel; die Oberfläche setzt danach nur die Sterne.
     *
     * @return list<array{field: string, label: string, error: string}>
     */
    private function missingFields(TripOrder $order): array
    {
        $order->load(['legs.times', 'times', 'borders', 'extras', 'costs']);
        $out = [];
        $add = function (string $field, string $label, string $error) use (&$out) {
            $out[] = compact('field', 'label', 'error');
        };

        if (blank($order->external_company)) {
            $many = $order->legs->count() > 1;
            foreach ($order->legs->values() as $i => $leg) {
                $of = $many ? " bei „{$leg->title}“" : '';
                // Vor dem ersten Speichern zeigt das Formular die vorbelegten Zeilen
                $rows = $order->times->isNotEmpty() ? $leg->times->toArray() : $this->prefilledTimes($leg);
                $last = max(1, count($rows) - 1);
                if (($rows[0]['km'] ?? null) === null) {
                    $add("legs.$i.times.0.km", "km-Stand am Anfang$of (erste Zeile)", 'Bitte den km-Stand am Anfang eintragen.');
                }
                if (($rows[$last]['km'] ?? null) === null) {
                    $add("legs.$i.times.$last.km", "km-Stand am Ende$of (letzte Zeile)", 'Bitte den km-Stand am Ende eintragen.');
                }
                // Fahrt ins Ausland: Nur die Kilometer mit Fahrgästen zählen, also braucht es den Stand beim Ein- und Ausstieg
                for ($n = 1; $this->goesAbroad($order) && $n < $last; $n++) {
                    $home = fn (int $row) => ($rows[$row]['leg'] ?? null) === 'betriebshof';
                    if ($home($n) !== $home($n + 1) && ($rows[$n]['km'] ?? null) === null) {
                        $add("legs.$i.times.$n.km", "km-Stand bei „{$rows[$n]['event']}“$of", 'Bitte den km-Stand eintragen. Nur die Kilometer mit Fahrgästen zählen für den Auslandsanteil.');
                    }
                }
            }
        }
        if ($this->asksDrivenKm($order) && $order->driven_km === null) {
            $measured = $order->legs->every(fn (TripOrderLeg $l) => $l->times->count() > 1 && $l->times->first()->km !== null && $l->times->last()->km !== null);
            if (! $measured) {
                $add('driven_km', 'Gefahrene Kilometer', 'Bitte die gefahrenen Kilometer eintragen. Danach wird abgerechnet.');
            }
        }
        if ($order->borders->isEmpty() && $this->goesAbroad($order)) {
            $add('borders.0.country', 'Grenzübertritt (Fahrt ins Ausland)', 'Bitte das Land eintragen.');
            $add('borders.0.km_in', 'Grenzübertritt (Fahrt ins Ausland)', 'Bitte den km-Stand bei der Einfahrt eintragen.');
            $add('borders.0.km_out', 'Grenzübertritt (Fahrt ins Ausland)', 'Bitte den km-Stand bei der Ausfahrt eintragen.');
        }
        foreach ($order->borders->values() as $i => $b) {
            foreach (['km_in' => 'Einfahrt', 'km_out' => 'Ausfahrt'] as $field => $name) {
                if ($b->{$field} === null) {
                    $add("borders.$i.$field", "Kilometerstände an der Grenze für {$b->country}", "Bitte den km-Stand bei der $name eintragen.");
                }
            }
        }
        foreach ($order->extras->values() as $i => $e) {
            if ($e->amount === null) {
                $add("extras.$i.amount", "Betrag für „{$e->title}“", 'Bitte den Betrag eintragen. Er steht danach in der Rechnung.');
            }
        }
        foreach ($order->costs->values() as $i => $c) {
            if ($c->amount === null) {
                $add("costs.$i.amount", "Betrag für die Kosten „{$c->category->label()}“", 'Bitte den Betrag eintragen.');
            }
        }

        return $out;
    }

    private function asksDrivenKm(TripOrder $order): bool
    {
        return filled($order->external_company) && $order->legs->contains(fn (TripOrderLeg $l) => $l->isByRoute());
    }

    private function goesAbroad(TripOrder $order): bool
    {
        return $order->legs->contains(fn (TripOrderLeg $l) => ! empty($l->route['abroad']));
    }

    /**
     * Hinweise, nie eine Sperre.
     *
     * @return list<string>
     */
    public function warnings(TripOrder $order): array
    {
        $order->load(['legs.times', 'times', 'borders', 'extras']);
        $out = [];
        $km = $order->times->pluck('km')->filter(fn ($v) => $v !== null)->values();
        if ($km->all() !== $km->sort()->values()->all()) {
            $out[] = 'Die Kilometerstände steigen nicht von Zeile zu Zeile.';
        }

        if (blank($order->external_company)) {
            foreach ($order->legs as $leg) {
                $of = $order->legs->count() > 1 ? " bei „{$leg->title}“" : '';
                $ends = $leg->times->count() > 1 ? ['Anfang' => $leg->times->first(), 'Ende' => $leg->times->last()] : [];
                foreach ($ends as $name => $t) {
                    if ($t->date === null || $t->time === null) {
                        $out[] = "Am $name der Fahrt$of fehlt ".($t->date !== null ? 'die Uhrzeit.' : ($t->time !== null ? 'das Datum.' : 'Datum und Uhrzeit.'));
                    }
                }
            }
        }

        $count = $this->orders->passengerCount($order->actual_passengers);
        $seats = $order->vehicle?->seats;
        if ($count !== null && $seats !== null && $count > $seats) {
            $out[] = "Eingetragen sind {$count} Personen, {$order->vehicle->display_name} hat {$seats} Sitzplätze. Bitte die Zahl oder den Bus prüfen.";
        }

        $previous = null;
        foreach ($order->times as $t) {
            if ($t->date === null || $t->time === null) {
                continue;
            }
            $moment = $t->date->toDateString().' '.$t->time;
            if ($previous !== null && $moment < $previous) {
                $out[] = "Die Zeit bei „{$t->event}“ liegt vor der Zeit darüber.";
            }
            $previous = $moment;
        }

        $start = $order->times->first()?->km;
        $end = $order->times->count() > 1 ? $order->times->last()->km : null;
        if ($start !== null && $end !== null) {
            foreach ($order->legs as $leg) {
                [$first, $last] = [$leg->times->first()?->km, $leg->times->last()?->km];
                $planned = $this->plannedKm($leg);
                if ($planned !== null && $first !== null && $last !== null && $leg->times->count() > 1 && abs($last - $first - $planned) > $planned * self::KM_TOLERANCE) {
                    $out[] = ($order->legs->count() > 1 ? "{$leg->title}: " : '').'Gefahren sind '.($last - $first)." km, geplant waren {$planned} km.";
                }
            }
            foreach ($order->borders as $b) {
                if (($b->km_in !== null && ($b->km_in < $start || $b->km_in > $end)) || ($b->km_out !== null && ($b->km_out < $start || $b->km_out > $end))) {
                    $out[] = "Die Grenzstände für {$b->country} liegen nicht zwischen Anfang und Ende der Fahrt.";
                }
            }
        }

        if ($start !== null && $order->vehicle_id !== null && $order->date_from !== null) {
            // Der letzte frühere Auftrag desselben Busses: Sein höchster km-Stand darf nicht über dem Anfang liegen.
            $earlier = TripOrder::where('vehicle_id', $order->vehicle_id)->where('id', '!=', $order->id)->whereNull('cancelled_at')
                ->whereNotNull('date_from')->where('date_from', '<', $order->date_from->toDateString())
                ->whereHas('times', fn ($q) => $q->whereNotNull('km'))->orderByDesc('date_from')->first();
            $last = $earlier?->times()->max('km');
            if ($last !== null && $start < $last) {
                $out[] = "Der km-Stand am Anfang liegt unter dem letzten Stand dieses Busses ({$last} km, {$earlier->title}).";
            }
        }

        if ($order->borders->isNotEmpty()) {
            $out[] = 'Fahrt ins Ausland: Bitte prüfen, ob ausländische Umsatzsteuer anfällt.';
        }

        return $out;
    }

    /** Geplante Kilometer der Strecke (mit Leerfahrten), gerundet; null ohne Angaben. */
    public function plannedKm(TripOrderLeg $leg): ?int
    {
        // Mit den Ausflügen desselben Busses: Der km-Stand läuft durch
        $km = $this->routeKm($leg) + ($leg->order?->excursions()->sum(fn (TripOrder $o) => $o->legs->sum(fn (TripOrderLeg $l) => $this->routeKm($l))) ?? 0);

        return $this->routeKm($leg) > 0 ? (int) round($km) : null;
    }

    private function routeKm(TripOrderLeg $leg): float
    {
        $route = $leg->route ?? [];
        $trip = $route['trip'] ?? null;

        return $trip ? ((float) ($trip['loaded_km'] ?? 0) + (float) ($trip['empty_km'] ?? 0)) : (float) ($route['own']['loaded_km'] ?? 0);
    }

    /**
     * Die Zeilen wie auf dem Erfassungsblatt: Datum und Ort vorbelegt, der Betriebshof bei einer Leerfahrt dorthin oder geplanten
     * Zeiten. Die erste Zeile ist der Anfang, die letzte das Ende der Fahrt.
     *
     * @return list<array<string, mixed>>
     */
    private function prefilledTimes(TripOrderLeg $leg): array
    {
        $rows = [];
        // Bis zur Abfahrt am ersten Halt fährt der Bus leer vom Betriebshof an, danach mit Gästen
        $boarded = false;
        $lastDate = null;
        foreach ($this->sheet->eventRows($leg) as $r) {
            $known = $r['place'] !== '' || $r['date'] !== null;
            if ($r['event'] === 'Abfahrt Betriebshof' && ! $known) {
                continue;
            }
            $home = $r['event'] === 'Ende am Betriebshof';
            $rows[] = [
                'event' => $home && ! $known ? 'Ende der Fahrt' : $r['event'],
                'date' => $r['date'] ?? ($home ? $lastDate : null),
                'place' => $r['place'] ?: null, 'time' => null, 'km' => null,
                'leg' => $rows === [] ? null : (! $boarded || ($home && $known) ? 'betriebshof' : 'befoerderung'),
            ];
            $boarded = $boarded || in_array($r['event'], ['Abfahrt erster Halt', 'Abfahrt vor Ort'], true);
            $lastDate = $r['date'] ?? $lastDate;
        }
        // Eine Abfahrt am Betriebshof ohne eigenes Datum ist am Tag der Abfahrt beim Kunden
        if ($rows[0]['date'] === null) {
            $rows[0]['date'] = collect($rows)->firstWhere('event', 'Abfahrt erster Halt')['date'] ?? null;
        }

        return array_map(fn (array $r) => ['date' => $r['date'] ? Carbon::createFromFormat('d.m.Y', $r['date'])->toDateString() : null] + $r, $rows);
    }

    /**
     * @param  list<array{id: string, times: list<array<string, mixed>>}>  $legs  Strecken in der Reihenfolge der Eingabe
     * @param  list<array<string, mixed>>  $times  alle Zeilen in Fahrtreihenfolge
     * @param  list<array<string, mixed>>  $borders
     */
    private function assertPossible(TripOrder $order, array $legs, array $times, array $borders): void
    {
        $start = $times[0]['km'] ?? null;
        $end = count($times) > 1 ? ($times[count($times) - 1]['km'] ?? null) : null;
        if ($start !== null && $end !== null && $end < $start) {
            $text = 'Der km-Stand am Ende ist kleiner als am Anfang. Bitte prüfen.';
            $i = array_search($order->legs()->get()->last()?->id, array_column($legs, 'id'), true);
            $this->fail($text, $i === false ? [] : ["legs.$i.times.".(count($legs[$i]['times']) - 1).'.km' => $text]);
        }
        foreach ($borders as $i => $b) {
            if (($b['km_in'] ?? null) !== null && ($b['km_out'] ?? null) !== null && $b['km_out'] < $b['km_in']) {
                $this->fail("Grenze {$b['country']}: Der km-Stand bei der Ausfahrt ist kleiner als bei der Einfahrt.",
                    ["borders.$i.km_out" => 'Der km-Stand bei der Ausfahrt ist kleiner als bei der Einfahrt.']);
            }
        }
    }

    private function lockEditable(TripOrder $order): TripOrder
    {
        $order = TripOrder::lockForUpdate()->findOrFail($order->id);
        $this->assertOwnReport($order);
        if (! $this->editable($order)) {
            $this->fail(match (true) {
                $order->isCancelled() => $order->isRegular() ? 'Diese Fahrt ist gestrichen.' : ($order->isVoided() ? 'Dieser Fahrtauftrag ist storniert.' : 'Dieser Fahrtauftrag ist mit der Reise abgesagt.'),
                $order->status === TripOrderStatus::Erledigt || $order->billing_status === 'abgerechnet' => 'Dieser Fahrtauftrag ist rückerfasst. Nehmen Sie zuerst die Rückerfassung zurück.',
                ! $this->hasBegun($order) => 'Die Fahrt hat noch nicht begonnen und lässt sich noch nicht rückerfassen.',
                default => 'Bitte zuerst Bus und Fahrer einteilen.',
            });
        }

        return $order;
    }

    private function assertOwnReport(TripOrder $order): void
    {
        if ($order->instruction_only) {
            $this->fail('Dieser Ausflug gehört zur Hin- und Rückfahrt desselben Busses. Zeiten, Kilometer und Kosten erfassen Sie dort.');
        }
    }

    /** Alle Angaben der Rückerfassung für das Änderungsprotokoll. */
    private function snapshot(TripOrder $order): array
    {
        $order->load(['times', 'borders', 'extras', 'costs']);

        return [
            'actual_passengers' => $order->actual_passengers, 'driven_km' => $order->driven_km, 'report_notes' => $order->report_notes,
            'times' => $order->times->toArray(), 'borders' => $order->borders->toArray(),
            'extras' => $order->extras->toArray(), 'costs' => $order->costs->toArray(),
        ];
    }

    /** @param  array<string, string>  $fields  dazu der Grund je betroffenem Feld, das im Formular rot wird */
    private function fail(string $message, array $fields = []): never
    {
        throw ValidationException::withMessages(['report' => [$message]] + array_map(fn (string $text) => [$text], $fields));
    }
}
