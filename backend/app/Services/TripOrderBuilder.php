<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Enums\TripOrderStatus;
use App\Models\Document;
use App\Models\Journey;
use App\Models\JourneySection;
use App\Models\TripOrder;
use App\Models\TripOrderLeg;
use App\Support\TripFrame;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Der eine Weg von der Auftragsbestätigung zu den Fahrtaufträgen: je Fahrt und Bus genau ein Auftrag, bei einer einzelnen Fahrt wie in
 * einer Reise. Nach der Zusage ändern sich die Fahrten nicht mehr („Stornieren und neu“ storniert auch die Aufträge).
 */
class TripOrderBuilder
{
    /** @return list<TripOrder> die neu angelegten Aufträge; vorhandene bleiben, wie sie sind */
    public function apply(Document $confirmation): array
    {
        if ($confirmation->type !== DocumentType::Auftragsbestaetigung || $confirmation->isDraft() || $confirmation->journey_id === null) {
            return [];
        }

        return DB::transaction(function () use ($confirmation) {
            $journey = Journey::lockForUpdate()->findOrFail($confirmation->journey_id);
            $sections = JourneySection::where('journey_id', $journey->id)->get()->keyBy('id');
            $existing = TripOrderLeg::whereHas('order', fn ($q) => $q->where('journey_id', $journey->id)->whereNull('cancelled_at'))->get()
                ->keyBy(fn (TripOrderLeg $l) => $l->journey_section_id.'|'.$l->bus_no);
            $created = [];
            foreach ($confirmation->tour_snapshot['sections'] ?? [] as $s) {
                $section = $sections->get($s['section_id'] ?? null);
                foreach ($section?->busTypes() ?? [] as $bus => $type) {
                    if (! $existing->has($section->id.'|'.$bus)) {
                        $created[] = $this->create($confirmation, $journey, $section, $s, $bus, $type);
                    }
                }
            }

            return $created;
        });
    }

    /** Weitere Aufträge desselben Busses in derselben Reise. @return Collection<int, TripOrder> */
    public function siblings(TripOrder $order): Collection
    {
        return $order->journey_id === null ? collect() : TripOrder::where('journey_id', $order->journey_id)->where('id', '!=', $order->id)
            ->where('vehicle_type', $order->vehicle_type?->value)->where('bus_no', $order->bus_no)->whereNull('cancelled_at')->orderBy('date_from')->get();
    }

    /** Stand vor dem Ausgeben: „Geplant“ heißt vollständig. Ein ausgegebener Auftrag bleibt ausgegeben. */
    public function refreshStatus(TripOrder $order): TripOrder
    {
        if (! $order->isIssued()) {
            $m = $order->load('legs')->missing();
            $order->status = $m['vehicle'] || $m['driver'] || $m['destination'] !== [] || $m['times'] !== [] ? TripOrderStatus::Entwurf : TripOrderStatus::Disponiert;
        }

        return $order;
    }

    // ---------- intern ----------

    /** @param  array<string, mixed>  $s  die Fahrt, wie sie in der Auftragsbestätigung steht */
    private function create(Document $document, Journey $journey, JourneySection $section, array $s, int $bus, ?string $type): TripOrder
    {
        // Eine einzelne Fahrt mit Festpreis dauert, so lange es im Beleg steht
        [$first, $last] = $section->isCollected() || $section->isByRoute()
            ? [$section->start_on, $section->endsOn()]
            : [$document->service_date_from ?? $section->start_on, $document->service_date_to ?? $document->service_date_from ?? $section->start_on];
        $days = ['date_from' => $first?->toDateString(), 'date_to' => $last?->toDateString()];
        $start = $section->plan['start_at'] ?? null;
        [$from, $to] = $section->depots($bus);

        $order = new TripOrder;
        $order->forceFill([
            'status' => TripOrderStatus::Entwurf, 'journey_id' => $journey->id, 'document_id' => $document->id, 'customer_id' => $document->customer_id,
            'title' => mb_substr($journey->title.($section->isCollected() ? ": {$section->title}" : ''), 0, 150),
            'trip_kind' => $s['trip']['trip_kind'] ?? 'gelegenheit', 'vehicle_type' => $type, 'bus_no' => $bus,
            // Ausflug mit dem Bus der Hin- und Rückfahrt: Zeiten und Kilometer stehen dort
            'instruction_only' => ! empty($s['included']), 'created_by' => auth()->id(),
        ])->save();
        (new TripOrderLeg)->forceFill([
            'trip_order_id' => $order->id, 'position' => 1, 'journey_section_id' => $section->id, 'vehicle_type' => $type, 'bus_no' => $bus, 'title' => $section->title,
            // Die Strecke ohne Preise: die Grundlage des Fahrerblatts. Beide Tage sind mit dem Kunden vereinbart (TripOrderService::assertAgreed)
            'route' => array_diff_key($s, ['vehicles' => true]) + ['start_at' => $start, 'day' => $days['date_from'], 'day_to' => $days['date_to']],
            'from_depot' => $from, 'to_depot' => $to,
        ] + $days + TripFrame::times($s['trip'] ?? null, $start, $days['date_from'], $from, $to))->save();
        $this->refreshStatus($order->unsetRelation('legs')->syncSpan())->save();

        return $order;
    }
}
