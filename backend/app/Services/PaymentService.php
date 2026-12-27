<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Models\Document;
use App\Models\DocumentPayment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Zahlungseingang und Rückzahlung zu Rechnungen und Anzahlungsrechnungen.
 *
 * Der festgeschriebene Beleg bleibt unverändert (GoBD). Sein Zahlstand ergibt sich aus den Buchungen:
 * bezahlt = Summe der Zahlungseingänge minus Rückzahlungen, ohne stornierte Buchungen. Gerechnet wird in ganzen Cent.
 * Grundlage: Die Steuer auf Anzahlungen und ihre Berichtigung hängen am tatsächlichen Zahlungsfluss
 * (§ 13 UStG; UStAE 13.5 und 17.1), siehe docs/fachlich/rechnungen-ergebnisse.md Fragen 16 und 17.
 */
class PaymentService
{
    /** Zu welchen Belegen gibt es Zahlungen: festgeschriebene Rechnungen und Anzahlungsrechnungen (kein Storno-Beleg, kein Angebot). */
    public function applies(Document $document): bool
    {
        return ! $document->isDraft() && in_array($document->type, [DocumentType::Rechnung, DocumentType::Anzahlung], true);
    }

    /**
     * Zahlstand eines Belegs, oder null, wenn es dazu keine Zahlungen gibt.
     * `$paidCents` und `$settlements` (aus deductingInvoices) sparen die Abfragen, wenn sie für eine ganze Liste schon vorliegen.
     *
     * `open`: was noch eingehen soll. `credit`: Guthaben des Kunden, das noch zurückzuzahlen ist (Rechnung mit negativem Betrag).
     * Zustand `erledigt`: Anzahlung, die eine Rechnung mit dem bezahlten Teil abgezogen hat; der Rest wird nicht mehr gefordert.
     *
     * @param  array<string, array{id: string, number: string}>|null  $settlements
     * @return array{payable: string, paid: string, open: string, credit: string, state: string, overdue: bool, settled_by: ?array{id: string, number: string}}|null
     */
    public function summary(Document $document, ?int $paidCents = null, ?array $settlements = null): ?array
    {
        if (! $this->applies($document)) {
            return null;
        }

        $payable = $this->cents($document->payable_total);
        $paid = $paidCents ?? $this->paidCents($document);
        $cancelled = $document->cancelled_by_id !== null;
        $settledBy = ($settlements ?? $this->deductingInvoices(collect([$document])))[$document->id] ?? null;
        $open = max(0, $payable - $paid);
        // Guthaben: Rechnung mit negativem Betrag, oder unterwegs mehr bar gezahlt als noch offen war
        $credit = $payable < 0 || (float) $document->cash_paid > 0 ? max(0, $paid - $payable) : 0;
        $settled = $settledBy !== null && $open > 0;
        if ($cancelled || $settled) {
            $open = 0;
            $credit = 0;
        }

        $state = match (true) {
            $cancelled => 'storniert',
            $settled => 'erledigt',
            $credit > 0 => 'guthaben',
            $open === 0 => 'bezahlt',
            $paid > 0 => 'teilweise',
            default => 'offen',
        };

        return [
            'payable' => $this->money($payable),
            'paid' => $this->money($paid),
            'open' => $this->money($open),
            'credit' => $this->money($credit),
            'state' => $state,
            // überfällig: noch etwas offen und die Fälligkeit liegt vor heute
            'overdue' => $open > 0 && $document->due_date !== null && $document->due_date->lt(Carbon::today()),
            'settled_by' => $settledBy,
        ];
    }

    /** Bezahlter Betrag in Cent: Zahlungseingänge minus Rückzahlungen, ohne stornierte Buchungen. */
    public function paidCents(Document $document): int
    {
        return $this->paidTotals([$document->id])[$document->id] ?? 0;
    }

    /**
     * Bezahlte Beträge (Cent) für mehrere Belege mit EINER Abfrage, damit die Liste nicht je Zeile fragt.
     *
     * @param  list<string>  $ids
     * @return array<string, int>
     */
    public function paidTotals(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DocumentPayment::query()
            ->whereIn('document_id', $ids)
            ->whereNull('cancelled_at')
            ->selectRaw("document_id, SUM(CASE WHEN kind = 'eingang' THEN amount ELSE -amount END) as paid")
            ->groupBy('document_id')
            ->pluck('paid', 'document_id')
            ->map(fn ($v) => $this->cents((string) $v))
            ->all();
    }

    /**
     * Welche gültige Rechnung zieht welche Anzahlung ab? Mit EINER Abfrage für beliebig viele Belege.
     *
     * @param  Collection<int, Document>  $documents  nur die Anzahlungsrechnungen darin werden betrachtet
     * @return array<string, array{id: string, number: string}> Schlüssel: ID der Anzahlung
     */
    public function deductingInvoices(Collection $documents): array
    {
        $advances = $documents->filter(fn (Document $d) => $d->type === DocumentType::Anzahlung && $d->journey_id !== null);
        if ($advances->isEmpty()) {
            return [];
        }

        $ids = $advances->pluck('id')->flip();
        $out = [];
        $invoices = Document::whereIn('journey_id', $advances->pluck('journey_id')->unique()->values())
            ->where('type', DocumentType::Rechnung)->where('status', DocumentStatus::Festgeschrieben)->whereNull('cancelled_by_id')
            ->get(['id', 'number', 'deductions']);
        foreach ($invoices as $invoice) {
            foreach ($invoice->deductions ?? [] as $d) {
                if ($ids->has($d['document_id'])) {
                    $out[$d['document_id']] = ['id' => $invoice->id, 'number' => $invoice->number];
                }
            }
        }

        return $out;
    }

    /** @return array{id: string, number: string}|null die gültige Rechnung, die diese Anzahlung abzieht */
    public function deductingInvoice(Document $document): ?array
    {
        return $this->deductingInvoices(collect([$document]))[$document->id] ?? null;
    }

    /**
     * Zahlung buchen.
     *
     * @param  array{kind?: string, paid_on: string, amount: string|float|int, method?: ?string, reference?: ?string, note?: ?string}  $data
     */
    public function record(Document $document, array $data): DocumentPayment
    {
        return DB::transaction(function () use ($document, $data) {
            // Zeilensperre: zwei gleichzeitige Buchungen dürfen den offenen Betrag nicht gemeinsam überschreiten.
            $locked = Document::lockForUpdate()->findOrFail($document->id);

            if (! $this->applies($locked)) {
                $this->fail('amount', 'Zahlungen gibt es nur zu festgeschriebenen Rechnungen und Anzahlungsrechnungen.');
            }

            $kind = PaymentKind::from($data['kind'] ?? PaymentKind::Eingang->value);
            $cents = $this->cents((string) $data['amount']);
            if ($cents <= 0) {
                $this->fail('amount', 'Der Betrag muss größer als 0 sein.');
            }
            if (Carbon::parse($data['paid_on'])->gt(Carbon::today())) {
                $this->fail('paid_on', 'Das Zahlungsdatum darf nicht in der Zukunft liegen.');
            }

            $this->assertNotDeducted($locked, 'amount');

            $paid = $this->paidCents($locked);
            $payable = $this->cents($locked->payable_total);
            $cancelled = $locked->cancelled_by_id !== null;
            if ($kind === PaymentKind::Eingang) {
                // Auf einen stornierten Beleg geht nur ein, was vorher als Guthaben ausgezahlt wurde.
                if ($cancelled && $paid >= 0) {
                    $this->fail('amount', 'Dieser Beleg ist storniert. Ein Zahlungseingang kann nicht mehr gebucht werden, nur eine Rückzahlung.');
                }
                $open = ($cancelled ? 0 : $payable) - $paid;
                if ($open <= 0) {
                    $this->fail('amount', $payable < 0 ? 'Diese Rechnung weist ein Guthaben aus. Hier wird nur die Rückzahlung gebucht.' : 'Dieser Beleg ist bereits vollständig bezahlt.');
                }
                if ($cents > $open) {
                    $this->fail('amount', 'Der Betrag ist höher als der offene Betrag von '.$this->display($open).'.');
                }
            } else {
                // Zurückzahlen lässt sich, was eingegangen ist, und bei einer gültigen Rechnung zusätzlich ihr Guthaben.
                $most = max(0, $paid - ($cancelled ? 0 : min(0, $payable)));
                if ($cents > $most) {
                    $this->fail('amount', $payable < 0
                        ? 'Höchstens '.$this->display($most).' können noch zurückgezahlt werden.'
                        : 'Es wurden erst '.$this->display($most).' bezahlt. Mehr kann nicht zurückgezahlt werden.');
                }
            }

            return DocumentPayment::create([
                'document_id' => $locked->id,
                'kind' => $kind,
                'paid_on' => $data['paid_on'],
                'amount' => $this->money($cents),
                'method' => PaymentMethod::tryFrom((string) ($data['method'] ?? ''))?->value ?? PaymentMethod::Ueberweisung->value,
                'reference' => $data['reference'] ?? null,
                'note' => $data['note'] ?? null,
                'created_by' => auth()->id(),
            ]);
        });
    }

    /** Buchung stornieren (nie löschen). Der Grund ist Pflicht und bleibt am Datensatz. */
    public function cancel(DocumentPayment $payment, string $reason): DocumentPayment
    {
        return DB::transaction(function () use ($payment, $reason) {
            $locked = DocumentPayment::lockForUpdate()->findOrFail($payment->id);
            if ($locked->isCancelled()) {
                $this->fail('reason', 'Diese Buchung ist bereits storniert.');
            }
            if (trim($reason) === '') {
                $this->fail('reason', 'Bitte einen Grund angeben.');
            }

            // Würde die Stornierung einer Rückzahlung den bezahlten Betrag über den Rechnungsbetrag heben, ginge das nicht auf.
            $document = Document::lockForUpdate()->findOrFail($locked->document_id);
            $this->assertNotDeducted($document, 'reason');
            if ($locked->kind === PaymentKind::Rueckzahlung) {
                $after = $this->paidCents($document) + $this->cents((string) $locked->amount);
                if ($after > max(0, $this->cents($document->payable_total))) {
                    $this->fail('reason', 'Diese Rückzahlung lässt sich nicht stornieren: Sonst wäre mehr bezahlt als berechnet.');
                }
            }

            $locked->forceFill([
                'cancelled_at' => now(),
                'cancelled_by' => auth()->id(),
                'cancel_reason' => mb_substr(trim($reason), 0, 255),
            ])->save();

            return $locked;
        });
    }

    // ---------- intern ----------

    /** Eine abgezogene Anzahlung ist gesperrt: Ihr Zahlungsstand steht so auf der Rechnung. */
    private function assertNotDeducted(Document $document, string $field): void
    {
        if ($invoice = $this->deductingInvoice($document)) {
            $this->fail($field, "Diese Anzahlung ist in der Rechnung {$invoice['number']} abgezogen. Buchungen sind erst nach dem Storno der Rechnung wieder möglich.");
        }
    }

    private function cents(string|int|float|null $amount): int
    {
        $x = (float) $amount * 100;

        return (int) ($x < 0 ? -round(-$x) : round($x));
    }

    private function money(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $abs = abs($cents);

        return sprintf('%s%d.%02d', $sign, intdiv($abs, 100), $abs % 100);
    }

    /** „1.190,00 €“ für Meldungen. */
    private function display(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '.').' €';
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
