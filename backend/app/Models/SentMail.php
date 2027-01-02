<?php

namespace App\Models;

use App\Services\Mail\MailFormat;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Eine verschickte (oder gescheiterte) Mail zu einem Beleg oder Fahrtauftrag. */
class SentMail extends Model
{
    use HasUuids;

    public const SENDING = 'sendet';

    public const SENT = 'gesendet';

    public const FAILED = 'fehler';

    public const UNKNOWN = 'unklar';

    /** So lange kann ein Versand höchstens dauern. Steht er danach noch auf „sendet“, ist der Server dabei abgebrochen. */
    public const MAX_SECONDS = 180;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['recipients' => 'array', 'attachments' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function state(): string
    {
        return $this->status === self::SENDING && $this->created_at->lt(now()->subSeconds(self::MAX_SECONDS)) ? self::UNKNOWN : $this->status;
    }

    /** Der Verlauf für Beleg und Fahrtauftrag, neueste zuerst. @return list<array<string, mixed>> */
    public static function history(Document|TripOrder $subject): array
    {
        return self::where($subject instanceof Document ? 'document_id' : 'trip_order_id', $subject->id)
            ->with('user:id,name')->orderByDesc('created_at')->orderByDesc('id')->get()
            ->map(fn (self $m) => [
                'id' => $m->id, 'at' => $m->created_at->toIso8601String(), 'to' => $m->recipients, 'subject' => $m->subject,
                'state' => $m->state(), 'mode' => $m->mode, 'error' => $m->error, 'by' => $m->user?->name,
                'format' => MailFormat::of(array_column($m->attachments ?? [], 'kind'))['label'] ?? null,
            ])->all();
    }
}
