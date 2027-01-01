<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\TripKind;
use App\Enums\TripOrderStatus;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\PricingSetting;
use App\Models\TripOrder;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Regelmäßige Fahrten ohne Reise (Werksverkehr, Etappe 4d, docs/PLAN-ETAPPE-4d.md): als Serie anlegen, eine Fahrt streichen
 * und am Monatsende in einer Rechnung mit Fahrtenliste abrechnen. Erkennbar sind sie am Preis je Fahrt (`unit_price`).
 */
class RegularTripService
{
    /** Sichtbarer Verweis auf die Anlage, auf dem PDF und in der E-Rechnung (§ 31 Abs. 1 UStDV). */
    public const ANNEX_NOTE = 'Die einzelnen Fahrten stehen in der Anlage „Fahrtenliste“ zu dieser Rechnung.';

    private const TIMEZONE = 'Europe/Berlin';

    public function __construct(private readonly TripOrderBuilder $builder, private readonly TripBillingService $billing) {}

    /**
     * Je Termin ein Fahrtauftrag. Einen Termin, den es für diesen Kunden mit gleicher Bezeichnung und Abfahrt schon gibt, legt
     * ein zweiter Klick nicht noch einmal an.
     *
     * @param  array{customer_id: string, title: string, pickup_place?: ?string, destination: string, unit_price: string, trip_kind: string, dates: list<string>, depot_time: string, staging_time: ?string, time: ?string, return_time: string, vehicle_id: ?string, driver_id: ?string}  $data
     * @return array{created: int, skipped: int}
     */
    public function createSeries(array $data): array
    {
        return DB::transaction(function () use ($data) {
            $vehicle = empty($data['vehicle_id']) ? null : Vehicle::findOrFail($data['vehicle_id']);
            $created = 0;
            $dates = collect($data['dates'])->unique()->sort()->values();

            foreach ($dates as $date) {
                // Der Termin ist der Tag der Abfahrt am Betriebshof. Eine frühere Uhrzeit danach liegt am nächsten Tag (Nachtschicht).
                $start = Carbon::parse("{$date} {$data['depot_time']}", self::TIMEZONE);
                $moment = function (?string $time) use ($date, $start): ?Carbon {
                    if (blank($time)) {
                        return null;
                    }
                    $m = Carbon::parse("$date $time", self::TIMEZONE);

                    return ($m->lt($start) ? $m->addDay() : $m)->utc();
                };
                [$staging, $departure, $arrival, $back, $backArrival, $return] = [$moment($data['staging_time'] ?? null), $moment($data['time'] ?? null), $moment($data['arrival_time'] ?? null), $moment($data['back_time'] ?? null), $moment($data['back_arrival_time'] ?? null), $moment($data['return_time'])];
                $times = array_map(fn (Carbon $m) => $m->timestamp, array_values(array_filter([$staging, $departure, $arrival, $back, $backArrival, $return])));
                $sorted = $times;
                sort($sorted);
                if ($times !== $sorted) {
                    $this->fail('Die Uhrzeiten passen nicht zusammen. Reihenfolge: Abfahrt Betriebshof, Bereitstellung, Abfahrt beim Kunden, Ankunft am Ziel, Abfahrt zur Rückfahrt, Ankunft nach der Rückfahrt, Rückkehr zum Betriebshof.');
                }
                $depot = $start->copy()->utc();
                $exists = TripOrder::where('customer_id', $data['customer_id'])->whereNotNull('unit_price')
                    ->whereNull('cancelled_at')->where('title', $data['title'])->where('starts_at', $depot)
                    ->lockForUpdate()->exists();
                if ($exists) {
                    continue;
                }

                $order = new TripOrder;
                $order->forceFill([
                    'customer_id' => $data['customer_id'], 'title' => $data['title'], 'unit_price' => $data['unit_price'],
                    'trip_kind' => $data['trip_kind'], 'vehicle_type' => $vehicle?->type, 'vehicle_id' => $vehicle?->id,
                    'driver_id' => $data['driver_id'] ?? null, 'bus_no' => 1, 'collective_only' => true,
                    'status' => TripOrderStatus::Entwurf,
                    'created_by' => auth()->id(),
                ])->save();
                $order->legs()->make()->forceFill([
                    'position' => 1, 'title' => $data['title'], 'pickup_place' => trim($data['pickup_place'] ?? '') ?: null, 'destination' => trim($data['destination']), 'vehicle_type' => $vehicle?->type?->value,
                    'date_from' => $date, 'date_to' => $return->copy()->setTimezone(self::TIMEZONE)->toDateString(),
                    'starts_at' => $depot, 'staging_at' => $staging, 'departure_at' => $departure, 'arrival_at' => $arrival, 'return_at' => $back, 'return_arrival_at' => $backArrival, 'return_place' => trim($data['return_place'] ?? '') ?: null, 'ends_at' => $return,
                ])->save();
                $this->builder->refreshStatus($order->syncSpan())->save();
                $created++;
            }

            return ['created' => $created, 'skipped' => $dates->count() - $created];
        });
    }

    /** Eine Fahrt findet nicht statt (oder doch wieder): sie wird nicht disponiert und nicht abgerechnet. */
    public function drop(TripOrder $order, bool $dropped): TripOrder
    {
        return DB::transaction(function () use ($order, $dropped) {
            $order = TripOrder::lockForUpdate()->findOrFail($order->id);
            if ($order->unit_price === null) {
                $this->fail('Nur eine regelmäßige Fahrt lässt sich einzeln streichen. Fahrten einer Reise sagen Sie auf der Reise ab.');
            }
            if ($order->billing_document_id !== null) {
                $this->fail('Diese Fahrt steht schon in einer Rechnung. Ist die Rechnung noch ein Entwurf, löschen Sie ihn zuerst.');
            }
            if ($order->status === TripOrderStatus::Erledigt) {
                $this->fail('Diese Fahrt ist schon rückerfasst.');
            }
            $order->forceFill(['cancelled_at' => $dropped ? now() : null])->save();
            AuditLog::record($dropped ? 'trip_dropped' : 'trip_restored', $order, null, ['date' => $order->date_from?->toDateString()]);

            return $order->fresh();
        });
    }

    /** Regelmäßige Fahrten bis heute, die noch in keiner Rechnung stehen. */
    private function open(): Builder
    {
        return TripOrder::query()->whereNotNull('unit_price')->whereNotNull('customer_id')
            ->whereNull('cancelled_at')->whereNull('billing_document_id')
            ->whereDate('date_from', '<=', Carbon::today(self::TIMEZONE)->toDateString());
    }

    /**
     * Was abzurechnen ist, je Kunde und Monat.
     *
     * @return list<array<string, mixed>>
     */
    public function groups(): array
    {
        $pricing = PricingSetting::current();

        return $this->open()->with(['customer', 'vehicle', 'legs', 'extras', 'costs'])->orderBy('date_from')->orderBy('starts_at')->get()
            ->groupBy(fn (TripOrder $o) => $o->customer_id.'|'.$o->date_from->format('Y-m'))
            ->map(fn (Collection $orders) => [
                'customer' => $orders->first()->customer->only([
                    'id', 'customer_number', 'display_name', 'company_name', 'first_name', 'last_name', 'postal_code', 'city',
                ]),
                'month' => $orders->first()->date_from->format('Y-m'),
                'trips' => $orders->map(fn (TripOrder $o) => ['id' => $o->id] + $this->row($o) + [
                    // Kommt mit in die Rechnung; `net` null: Der Betrag fehlt noch
                    'extras' => array_map(fn (array $i) => ['title' => $i['title'], 'net' => $i['net']], $this->billing->underway($o, $pricing)[0]),
                ])->values()->all(),
            ])
            ->map(fn (array $g) => $g + ['net' => $this->money(collect($g['trips'])
                ->sum(fn (array $t) => $this->cents($t['net']) + collect($t['extras'])->sum(fn (array $e) => $this->cents($e['net']))))])
            ->sortBy(fn (array $g) => $g['month'].'|'.$g['customer']['display_name'])->values()->all();
    }

    /**
     * Die Monatsrechnung als Entwurf: je Bezeichnung, Preis und Fahrtart eine Position, danach Zusatzleistungen und
     * weiterberechnete Kosten aus der Rückerfassung. Die gewählten Fahrten gehören ab jetzt zu diesem Entwurf.
     *
     * @param  list<string>  $ids
     */
    public function invoice(array $ids): Document
    {
        return DB::transaction(function () use ($ids) {
            $orders = $this->open()->whereIn('id', $ids)->orderBy('date_from')->orderBy('starts_at')->lockForUpdate()->get();
            if ($orders->isEmpty() || $orders->count() !== count(array_unique($ids))) {
                $this->fail('Die Auswahl hat sich geändert. Bitte die Seite neu laden.');
            }
            if ($orders->pluck('customer_id')->unique()->count() !== 1 || $orders->map(fn (TripOrder $o) => $o->date_from->format('Y-m'))->unique()->count() !== 1) {
                $this->fail('Eine Rechnung gilt für einen Kunden und einen Monat.');
            }

            $pricing = PricingSetting::current();
            // Gleiche Bezeichnung steht untereinander, auch wenn sich der Preis im Monat geändert hat
            $lines = $orders->groupBy('title')
                ->flatMap(fn (Collection $same) => $same->groupBy(fn (TripOrder $o) => $o->unit_price.'|'.$o->trip_kind?->value)->values())
                ->map(function (Collection $group) use ($pricing) {
                    $first = $group->first();

                    return [
                        'title' => $first->title, 'description' => null, 'quantity' => (string) $group->count(),
                        'unit' => $group->count() === 1 ? 'Fahrt' : 'Fahrten', 'unit_price' => (string) $first->unit_price,
                        'tax_rate' => $pricing->taxRateFor($first->trip_kind), 'tax_note' => null,
                        'trip_kind' => ($first->trip_kind ?? TripKind::Gelegenheit)->value,
                    ];
                })->values()->all();

            $month = $orders->first()->date_from;
            $document = app(DocumentService::class)->createDraft(DocumentType::Rechnung, [
                'customer_id' => $orders->first()->customer_id,
                'subject' => 'Fahrten '.$month->locale('de')->isoFormat('MMMM YYYY'),
                'service_date_from' => $month->copy()->startOfMonth()->toDateString(),
                'service_date_to' => $month->copy()->endOfMonth()->toDateString(),
            ], $lines);

            foreach ($orders as $order) {
                $order->forceFill(['billing_document_id' => $document->id])->save();
            }

            return app(DocumentService::class)->takeMonthValues($document);
        });
    }

    /** @return Collection<int, TripOrder> die Fahrten dieser Monatsrechnung */
    private function ordersOf(Document $document): Collection
    {
        if ($document->type !== DocumentType::Rechnung || $document->id === null) {
            return collect();
        }

        return TripOrder::with(['vehicle', 'legs'])->where('billing_document_id', $document->id)->whereNotNull('unit_price')
            ->orderBy('date_from')->orderBy('starts_at')->orderBy('id')->get();
    }

    public function count(Document $document): int
    {
        return $this->ordersOf($document)->count();
    }

    /**
     * Die Fahrtenliste der Anlage: bei einem festgeschriebenen Beleg der damals gespeicherte Stand, bei einem Entwurf der heutige.
     *
     * @return list<array<string, mixed>>
     */
    public function list(Document $document): array
    {
        if ($document->trip_list !== null || $document->status === DocumentStatus::Festgeschrieben) {
            return $document->trip_list ?? [];
        }

        return $this->ordersOf($document)->map(fn (TripOrder $o) => $this->row($o))->values()->all();
    }

    /** @return list<string> */
    public function problems(Document $document): array
    {
        return $this->ordersOf($document)->contains(fn (TripOrder $o) => $o->customer_id !== $document->customer_id)
            ? ['Der Kunde passt nicht zu den Fahrten dieser Rechnung. Bitte den Entwurf löschen und die Monatsrechnung neu erstellen.']
            : [];
    }

    /** Nach dem Festschreiben sind die Fahrten abgerechnet und gesperrt. Der Storno gibt sie frei (TripBillingService::release). */
    public function bill(Document $document): void
    {
        foreach ($this->ordersOf($document) as $order) {
            $order->forceFill(['billing_status' => 'abgerechnet'])->save();
        }
    }

    /** Vor dem Löschen eines Entwurfs: Die Fahrten sind wieder offen. */
    public function releaseDraft(Document $document): void
    {
        foreach ($this->ordersOf($document) as $order) {
            $order->forceFill(['billing_document_id' => null])->save();
        }
    }

    /**
     * `date` und `time`: Abfahrt beim Kunden. `shift`: Tag der Abfahrt am Betriebshof, wenn er ein anderer ist (Nachtschicht);
     * nach ihm richtet sich der Monat der Abrechnung.
     *
     * @return array{date: string, shift: ?string, time: ?string, title: string, number: ?string, vehicle: ?string, net: string}
     */
    private function row(TripOrder $order): array
    {
        $date = $order->serviceDate()->toDateString();
        $shift = $order->date_from->toDateString();

        return [
            'date' => $date,
            'shift' => $date === $shift ? null : $shift,
            'time' => ($order->legs->first()?->departure_at ?? $order->starts_at)?->copy()->timezone(self::TIMEZONE)->format('H:i'),
            'title' => $order->title,
            'number' => $order->number,
            'vehicle' => $order->vehicle?->display_name ?? (trim($order->external_company.' '.$order->external_plate) ?: null),
            'net' => (string) $order->unit_price,
        ];
    }

    private function cents(?string $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['trips' => [$message]]);
    }
}
