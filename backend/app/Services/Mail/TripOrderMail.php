<?php

namespace App\Services\Mail;

use App\Enums\TripOrderStatus;
use App\Models\CompanySetting;
use App\Models\Driver;
use App\Models\SentMail;
use App\Models\TripOrder;
use App\Services\TripOrderPdf;
use App\Services\TripOrderService;
use Illuminate\Support\Collection;

/** Ein ausgegebener Fahrtauftrag als Mail an die Fahrer oder den Fremdunternehmer. */
class TripOrderMail
{
    public function __construct(
        private readonly MailSender $sender,
        private readonly MailTexts $texts,
        private readonly TripOrderPdf $pdf,
        private readonly TripOrderService $orders,
    ) {}

    public function problem(TripOrder $order): ?string
    {
        return match (true) {
            $order->isCancelled() => 'Diese Fahrt findet nicht statt, der Fahrtauftrag lässt sich nicht verschicken.',
            $order->status === TripOrderStatus::Erledigt => 'Die Fahrt ist schon rückerfasst.',
            $order->status !== TripOrderStatus::Ausgegeben => 'Geben Sie den Fahrtauftrag zuerst aus, dann lässt er sich verschicken.',
            default => null,
        };
    }

    /** @return array<string, mixed> */
    public function compose(TripOrder $order): array
    {
        $external = filled($order->external_company);
        $drivers = $external ? new Collection : $this->drivers($order);
        $recipients = $external ? $this->externalAddresses($order)
            : $drivers->filter(fn (Driver $d) => filled($d->email))->map(fn (Driver $d) => ['email' => $d->email, 'label' => $d->display_name, 'greeting' => MailTexts::greeting(null, $d->first_name, $d->last_name)])->values()->all();
        // Zwei Fahrer bekommen dieselbe Mail
        $greeting = ! $external && $drivers->count() === 1 ? MailTexts::greeting(null, $drivers->first()->first_name, $drivers->first()->last_name) : 'Guten Tag,';
        $without = $drivers->filter(fn (Driver $d) => blank($d->email));
        $from = $order->date_from?->format('d.m.Y');
        $to = $order->date_to?->format('d.m.Y');
        $leg = $order->legs->first();

        return $this->texts->fill('fahrtauftrag', [
            'anrede' => $greeting, 'nummer' => $order->number, 'fahrt' => $order->title,
            'termin' => $from === null ? null : $from.($to !== null && $to !== $from ? " bis $to" : ''),
            'abfahrt' => $order->starts_at === null || $leg === null ? null
                : $order->starts_at->copy()->timezone('Europe/Berlin')->format('d.m.Y, H:i').' Uhr ('.$leg->labels()['start'].')',
            'firma' => CompanySetting::current()->name,
        ]) + [
            'recipients' => $recipients,
            'to' => $external ? ($recipients[0]['email'] ?? '') : implode(', ', array_column($recipients, 'email')),
            'greeting' => $greeting,
            'attachments' => [['name' => $this->fileName($order), 'kind' => 'pdf']],
            'format' => MailFormat::of(['pdf']),
            'save_to' => $without->count() === 1 && $drivers->count() === 1 ? 'Beim Fahrer speichern' : null,
            'note' => match (true) {
                $external => "Empfänger ist der Fremdunternehmer „{$order->external_company}“.",
                $without->isNotEmpty() && $drivers->count() > 1 => 'Ohne E-Mail-Adresse: '.$without->pluck('display_name')->implode(' und ').'. Tragen Sie sie unter „An“ dazu ein oder drucken Sie das Blatt.',
                default => null,
            },
        ];
    }

    /**
     * @param  list<string>  $to
     *
     * @throws MailException
     */
    public function send(TripOrder $order, string $requestId, array $to, string $subject, string $body, bool $saveAddress): SentMail
    {
        $attachment = ['name' => $this->fileName($order), 'kind' => 'pdf', 'mime' => 'application/pdf', 'content' => $this->pdf->render($order)];

        return $this->sender->send($order, $requestId, $to, $subject, $body, [$attachment], function () use ($order, $to, $saveAddress) {
            // Der Fahrer hat jetzt diesen Stand, wie nach einem neuen Ausdruck
            $this->orders->printed($order);
            $drivers = $this->drivers($order);
            if ($saveAddress && blank($order->external_company) && $drivers->count() === 1 && blank($drivers->first()->email) && ! $drivers->first()->trashed()) {
                $drivers->first()->update(['email' => $to[0]]);
            }
        });
    }

    /** @return Collection<int, Driver> */
    private function drivers(TripOrder $order): Collection
    {
        return collect([$order->driver, $order->driver2])->filter()->values();
    }

    /** Für Fremdunternehmer gibt es keine Stammdaten: Vorgeschlagen wird, wohin der letzte Auftrag an ihn ging. @return list<array<string, string>> */
    private function externalAddresses(TripOrder $order): array
    {
        $last = SentMail::where('status', SentMail::SENT)->whereIn('trip_order_id', TripOrder::where('external_company', $order->external_company)->select('id'))->latest()->first();

        return array_map(fn (string $email) => ['email' => $email, 'label' => $order->external_company.' (zuletzt verwendet)', 'greeting' => 'Guten Tag,'], $last->recipients ?? []);
    }

    private function fileName(TripOrder $order): string
    {
        return preg_replace('/[^\w.-]+/u', '-', "Fahrtauftrag-{$order->number}").'.pdf';
    }
}
