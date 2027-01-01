<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\Document;
use Illuminate\Support\Collection;

/**
 * Anzahlungen einer Rechnung: Was wird abgezogen, was ist noch zu klären?
 *
 * Abgezogen wird nur, was tatsächlich eingegangen ist (Zahlungen minus Rückzahlungen), aus festgeschriebenen, nicht stornierten
 * Anzahlungsrechnungen derselben Reise (auch wenn der Auftrag danach geändert wurde), die noch keine andere gültige Rechnung abzieht. Netto und Steuer werden je
 * Steuersatz ausgewiesen; bei Teilzahlung verteilt sich der Eingang im Verhältnis der Bruttobeträge je Satz. Gerechnet wird in Cent.
 */
class AdvanceService
{
    public function __construct(private readonly PaymentService $payments) {}

    /**
     * Die Abzüge einer Rechnung nach dem heutigen Zahlungsstand.
     *
     * @return list<array{document_id: string, number: string, document_date: ?string, net: string, tax: string, gross: string, billed: string, rates: list<array{rate: string, net: string, tax: string, gross: string}>}>
     */
    public function deductions(Document $invoice): array
    {
        $advances = $this->candidates($invoice);
        $paid = $this->payments->paidTotals($advances->pluck('id')->all());

        return $advances
            ->filter(fn (Document $a) => ($paid[$a->id] ?? 0) > 0)
            ->map(fn (Document $a) => $this->entry($a, $paid[$a->id]))
            ->values()->all();
    }

    /**
     * Anzahlungen des Auftrags, die vor dem Festschreiben der Rechnung zu klären sind: noch Entwurf, nicht oder nur teilweise bezahlt.
     *
     * @return list<array{document_id: string, number: ?string, state: string, billed: string, paid: string}>
     */
    public function open(Document $invoice): array
    {
        if ($invoice->type !== DocumentType::Rechnung || $invoice->journey_id === null) {
            return [];
        }

        $drafts = Document::where('journey_id', $invoice->journey_id)->where('type', DocumentType::Anzahlung)
            ->where('status', DocumentStatus::Entwurf)->orderBy('created_at')->get();
        $finalized = $this->candidates($invoice);
        $paid = $this->payments->paidTotals($finalized->pluck('id')->all());

        return $drafts->concat($finalized)->map(function (Document $a) use ($paid) {
            $billed = $this->cents($a->payable_total);
            $got = $paid[$a->id] ?? 0;
            $state = match (true) {
                $a->isDraft() => 'entwurf',
                $got >= $billed => null,
                $got > 0 => 'teilweise',
                default => 'offen',
            };

            return $state === null ? null : [
                'document_id' => $a->id, 'number' => $a->number, 'state' => $state,
                'billed' => $this->money($billed), 'paid' => $this->money($got),
            ];
        })->filter()->values()->all();
    }

    /**
     * Stornierte Anzahlungen und Rechnungen des Auftrags, auf die noch Geld eingegangen und nicht zurückgezahlt ist. Sie zählen beim Abzug nie;
     * der Hinweis erinnert nur daran, das Geld zurückzuzahlen (blockiert nichts).
     *
     * @return list<array{document_id: string, type: string, number: ?string, amount: string}>
     */
    public function refundsOpen(Document $invoice): array
    {
        if ($invoice->type !== DocumentType::Rechnung || $invoice->journey_id === null) {
            return [];
        }

        $cancelled = Document::where('journey_id', $invoice->journey_id)->whereIn('type', [DocumentType::Anzahlung, DocumentType::Rechnung])
            ->where('status', DocumentStatus::Festgeschrieben)->whereNotNull('cancelled_by_id')->orderBy('finalized_at')->get();
        $paid = $this->payments->paidTotals($cancelled->pluck('id')->all());

        return $cancelled->filter(fn (Document $a) => ($paid[$a->id] ?? 0) > 0)
            ->map(fn (Document $a) => ['document_id' => $a->id, 'type' => $a->type->value, 'number' => $a->number, 'amount' => $this->money($paid[$a->id])])
            ->values()->all();
    }

    /** Die Anzahlungen desselben Auftrags, die für diese Rechnung in Frage kommen (festgeschrieben, gültig, noch frei). */
    public function candidates(Document $invoice): Collection
    {
        if ($invoice->type !== DocumentType::Rechnung || $invoice->journey_id === null) {
            return collect();
        }

        $advances = Document::where('journey_id', $invoice->journey_id)
            ->where('type', DocumentType::Anzahlung)
            ->where('status', DocumentStatus::Festgeschrieben)
            ->whereNull('cancelled_by_id')
            ->orderBy('finalized_at')->orderBy('id')
            ->get();
        $used = $this->payments->deductingInvoices($advances);

        return $advances->reject(fn (Document $a) => isset($used[$a->id]) && $used[$a->id]['id'] !== $invoice->id)->values();
    }

    private function entry(Document $advance, int $paid): array
    {
        $rows = collect($advance->tax_summary ?? [])->map(fn (array $r) => [
            'rate' => (string) $r['rate'], 'net' => $this->cents($r['net']), 'tax' => $this->cents($r['tax']),
        ])->values()->all();

        if ($paid < $this->cents($advance->gross_total)) {
            $rows = $this->share($rows, $paid);
        }

        $rates = array_map(fn (array $r) => [
            'rate' => $r['rate'], 'net' => $this->money($r['net']), 'tax' => $this->money($r['tax']),
            'gross' => $this->money($r['net'] + $r['tax']),
        ], $rows);
        $net = array_sum(array_column($rows, 'net'));
        $tax = array_sum(array_column($rows, 'tax'));

        return [
            'document_id' => $advance->id,
            'number' => $advance->number,
            'document_date' => $advance->document_date?->toDateString(),
            'net' => $this->money($net),
            'tax' => $this->money($tax),
            'gross' => $this->money($net + $tax),
            'billed' => (string) $advance->gross_total,
            'rates' => $rates,
        ];
    }

    /**
     * Teilzahlung auf die Steuersätze verteilen: Brutto je Satz im Verhältnis der Anzahlungsrechnung (Restcent an den größten Rest),
     * daraus Steuer und Netto. So ergibt die Summe genau den eingegangenen Betrag.
     */
    private function share(array $rows, int $paid): array
    {
        $gross = array_map(fn (array $r) => $r['net'] + $r['tax'], $rows);
        $total = array_sum($gross);
        $parts = array_map(fn (int $g) => intdiv($paid * $g, $total), $gross);

        $remainders = array_map(fn (int $g) => ($paid * $g) % $total, $gross);
        arsort($remainders);
        foreach (array_slice(array_keys($remainders), 0, $paid - array_sum($parts)) as $i) {
            $parts[$i]++;
        }

        return array_map(function (array $row, int $part) {
            $rate = (int) round(((float) $row['rate']) * 100);
            $tax = intdiv($part * $rate * 2 + 10000 + $rate, 2 * (10000 + $rate));

            return ['rate' => $row['rate'], 'net' => $part - $tax, 'tax' => $tax];
        }, $rows, $parts);
    }

    private function cents(string|int|float|null $amount): int
    {
        $x = (float) $amount * 100;

        return (int) ($x < 0 ? -round(-$x) : round($x));
    }

    private function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
