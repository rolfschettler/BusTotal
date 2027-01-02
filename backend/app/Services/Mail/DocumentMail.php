<?php

namespace App\Services\Mail;

use App\Enums\DocumentType;
use App\Http\Controllers\Api\ContactNoteController;
use App\Models\CompanySetting;
use App\Models\Document;
use App\Models\SentMail;
use App\Services\DocumentArchive;
use App\Services\EInvoiceService;
use App\Services\PaymentService;

/** Ein festgeschriebener Beleg als Mail an den Kunden: Empfänger, Text, Anhang und was danach im Programm gilt. */
class DocumentMail
{
    public function __construct(
        private readonly MailSender $sender,
        private readonly MailTexts $texts,
        private readonly DocumentArchive $archive,
        private readonly EInvoiceService $einvoice,
        private readonly PaymentService $payments,
    ) {}

    /** Warum dieser Beleg nicht verschickt werden kann; null: er kann */
    public function problem(Document $document): ?string
    {
        return match (true) {
            $document->isDraft() => 'Ein Entwurf lässt sich nicht verschicken. Schreiben Sie den Beleg zuerst fest.',
            $document->isVoid() => 'Dieser Beleg gilt nicht mehr. Verschicken Sie den Beleg, der an seine Stelle getreten ist.',
            default => null,
        };
    }

    /** Vorschlag für das Versandfenster. @return array<string, mixed> */
    public function compose(Document $document): array
    {
        $recipients = $this->recipients($document);
        $first = $recipients[0] ?? null;
        $payment = $this->payments->summary($document);

        return $this->texts->fill($document->type->value, [
            'anrede' => $first['greeting'] ?? $this->customerGreeting($document),
            'nummer' => $document->number,
            'betreff' => $document->subject,
            'reisetag' => $document->service_date_from === null ? null : $document->service_date_from->format('d.m.Y')
                .($document->service_date_to !== null && ! $document->service_date_to->equalTo($document->service_date_from) ? ' bis '.$document->service_date_to->format('d.m.Y') : ''),
            'betrag' => number_format((float) ($document->type->isInvoice() ? $document->payable_total : $document->gross_total), 2, ',', '.').' €',
            'faellig' => (float) ($payment['open'] ?? 0) > 0 ? $document->due_date?->format('d.m.Y') : null,
            'firma' => CompanySetting::current()->name,
        ]) + [
            'recipients' => $recipients,
            'to' => $first['email'] ?? '',
            'greeting' => $first['greeting'] ?? $this->customerGreeting($document),
            'attachments' => array_map(fn (string $kind) => ['name' => $this->fileName($document, $kind), 'kind' => $kind], $this->files($document)),
            'format' => $this->format($document),
            'save_to' => $recipients === [] && $document->customer && ! $document->customer->trashed() ? 'Beim Kunden speichern' : null,
            'note' => null,
        ];
    }

    /**
     * @param  list<string>  $to
     *
     * @throws MailException
     */
    public function send(Document $document, string $requestId, array $to, string $subject, string $body, bool $saveAddress): SentMail
    {
        // Erst lesen: Stimmt die Prüfsumme nicht, geht nichts hinaus
        $attachments = array_map(fn (string $kind) => [
            'name' => $this->fileName($document, $kind),
            'kind' => $kind,
            'mime' => $kind === 'xml' ? 'application/xml' : 'application/pdf',
            'content' => match ($kind) {
                'pdf' => $this->archive->read($document),
                'zugferd' => $this->einvoice->hybridPdf($document, $this->archive),
                'xml' => $this->einvoice->read($document),
            },
        ], $this->files($document));

        return $this->sender->send($document, $requestId, $to, $subject, $body, $attachments, function () use ($document, $to, $saveAddress) {
            $row = Document::lockForUpdate()->findOrFail($document->id);
            // Noch einmal verschickt: Das erste Datum bleibt
            if ($row->sent_at === null) {
                $row->forceFill(['sent_at' => now(), 'sent_by' => auth()->id()])->save();
            }
            if ($row->type === DocumentType::Angebot) {
                $this->followUp($row, $to);
            }
            $customer = $row->customer;
            if ($saveAddress && $customer && ! $customer->trashed() && blank($customer->email)) {
                $customer->update(['email' => $to[0]]);
            }
        });
    }

    /** Angebot verschickt: als Kontakt eintragen und in einer Woche nachfassen. Hat der Kunde schon geantwortet, bleibt das so stehen. */
    private function followUp(Document $offer, array $to): void
    {
        $last = $offer->contactNotes()->orderByDesc('contacted_on')->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($last !== null && $last->result !== 'offen') {
            return;
        }
        $today = now('Europe/Berlin');
        $offer->contactNotes()->create([
            'contacted_on' => $today->toDateString(), 'channel' => 'email', 'result' => 'offen',
            'note' => mb_substr('Angebot per E-Mail verschickt an '.implode(', ', $to), 0, 500),
            'follow_up_on' => $today->addDays(ContactNoteController::FOLLOW_UP_DAYS)->toDateString(), 'created_by' => auth()->id(),
        ]);
    }

    /** Was der Kunde per E-Mail bekommt. @return array{label: string, note: string|null}|null */
    public function format(Document $document): ?array
    {
        return MailFormat::of($this->files($document), $document->type->isInvoice());
    }

    /** E-Rechnung: das PDF mit eingebetteten Daten. Behörden (Leitweg-ID) verlangen die reine Datendatei, dazu das PDF zum Lesen. @return list<string> */
    private function files(Document $document): array
    {
        return match (true) {
            ! $document->type->isInvoice() || $document->einvoice_path === null => ['pdf'],
            $this->einvoice->isForAuthority($document) => ['pdf', 'xml'],
            default => ['zugferd'],
        };
    }

    private function fileName(Document $document, string $kind): string
    {
        return preg_replace('/[^\w.-]+/u', '-', $document->type->label().'-'.$document->number).($kind === 'xml' ? '.xml' : '.pdf');
    }

    /** Die erste Adresse ist vorgewählt. @return list<array{email: string, label: string, greeting: string}> */
    private function recipients(Document $document): array
    {
        $c = $document->customer;
        if ($c === null || $c->trashed()) {
            return [];
        }
        $own = $this->customerGreeting($document);
        $list = collect([['email' => $c->email, 'label' => $c->display_name, 'greeting' => $own]]);
        foreach ($c->contacts as $p) {
            $list->push(['email' => $p->email, 'label' => trim("$p->first_name $p->last_name").($p->position ? " ($p->position)" : ''), 'greeting' => MailTexts::greeting($p->salutation, $p->first_name, $p->last_name)]);
        }
        $invoice = ['email' => $c->invoice_email, 'label' => 'E-Mail für Rechnungen', 'greeting' => $own];
        $document->type->isInvoice() ? $list->prepend($invoice) : $list->push($invoice);

        return $list->filter(fn (array $r) => filled($r['email']))->unique(fn (array $r) => mb_strtolower($r['email']))->values()->all();
    }

    private function customerGreeting(Document $document): string
    {
        $c = $document->customer;

        return $c === null || filled($c->company_name) ? 'Guten Tag,' : MailTexts::greeting($c->salutation, $c->first_name, $c->last_name);
    }
}
