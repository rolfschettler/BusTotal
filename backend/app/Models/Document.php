<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * Beleg (Angebot, Auftragsbestätigung, Rechnung …). Ein festgeschriebener Beleg ist unveränderlich:
 * Das Modell verweigert jede Änderung außer dem Verweis auf den Storno-Beleg, und das Löschen ganz.
 */
class Document extends Model
{
    use Auditable, HasUuids;

    /** Nur diese Felder kommen aus Formularen. Alles andere setzt der DocumentService. */
    protected $fillable = [
        'customer_id', 'subject', 'intro_text', 'footer_text', 'notes',
        'document_date', 'service_date_from', 'service_date_to', 'payment_term_days',
    ];

    /** Felder, die auch nach dem Festschreiben noch gesetzt werden dürfen. */
    private const MUTABLE_AFTER_FINALIZE = [
        'cancelled_by_id', 'replaced_by_id', 'cancel_reason', 'updated_at', 'archive_path', 'archive_sha256', 'archived_at',
        'einvoice_path', 'einvoice_sha256', 'einvoice_format', 'einvoice_at', 'sent_at', 'sent_by',
    ];

    /** Archiv-Angaben: Pfad und Prüfsumme gehören nicht in die Schnittstelle. */
    protected $hidden = ['archive_path', 'archive_sha256', 'einvoice_path', 'einvoice_sha256', 'section_signatures'];

    protected function casts(): array
    {
        return [
            'type' => DocumentType::class,
            'status' => DocumentStatus::class,
            'seller' => 'array',
            'recipient' => 'array',
            'tax_summary' => 'array',
            'tour_snapshot' => 'array',
            'section_signatures' => 'array',
            'trip_list' => 'array',
            'deductions' => 'array',
            'cash_paid' => 'decimal:2',
            'document_date' => 'date:Y-m-d',
            'service_date_from' => 'date:Y-m-d',
            'service_date_to' => 'date:Y-m-d',
            'due_date' => 'date:Y-m-d',
            'finalized_at' => 'datetime',
            'archived_at' => 'datetime',
            'einvoice_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Document $document) {
            if ($document->getRawOriginal('status') !== DocumentStatus::Festgeschrieben->value) {
                return;
            }
            $forbidden = array_diff(array_keys($document->getDirty()), self::MUTABLE_AFTER_FINALIZE);
            // Das Archiv-PDF darf nur einmal gesetzt werden (Nacherzeugung alter Belege), nie überschrieben.
            if ($document->getRawOriginal('archive_path') !== null
                && array_intersect(array_keys($document->getDirty()), ['archive_path', 'archive_sha256', 'archived_at']) !== []) {
                $forbidden[] = 'archive_path';
            }
            // Ebenso die E-Rechnung: einmal gesetzt, nie überschrieben.
            if ($document->getRawOriginal('einvoice_path') !== null
                && array_intersect(array_keys($document->getDirty()), ['einvoice_path', 'einvoice_sha256', 'einvoice_format', 'einvoice_at']) !== []) {
                $forbidden[] = 'einvoice_path';
            }
            if ($forbidden !== []) {
                throw new LogicException('Ein festgeschriebener Beleg ist unveränderlich (GoBD). Bitte stornieren und neu erstellen.');
            }
        });

        static::deleting(function (Document $document) {
            if ($document->status === DocumentStatus::Festgeschrieben) {
                throw new LogicException('Ein festgeschriebener Beleg darf nicht gelöscht werden (GoBD). Bitte stornieren.');
            }
        });
    }

    /** Wer das Häkchen „an den Kunden verschickt“ gesetzt hat */
    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /** Reise mit Festpreis und Strecke: Kein Satz „Festpreis“ oder „nach Kilometern“ passt für den ganzen Beleg. */
    public function mixesPrices(): bool
    {
        return $this->price_mode === 'km' && $this->journey_id !== null
            && JourneySection::withTrashed()->whereNotNull('ride_id')->where('pricing', 'fest')->whereIn('id', $this->lines()->whereNotNull('journey_section_id')->select('journey_section_id'))->exists();
    }

    public function isDraft(): bool
    {
        return $this->status === DocumentStatus::Entwurf;
    }

    /** Storniert oder durch einen neueren Beleg ersetzt: gilt nicht mehr */
    public function isVoid(): bool
    {
        return $this->cancelled_by_id !== null || $this->replaced_by_id !== null;
    }

    /** Der stornierte Auftrag, an dessen Stelle dieser mit „Stornieren und neu“ getreten ist */
    public function restarts(): HasOne
    {
        return $this->hasOne(self::class, 'replaced_by_id')->whereNotNull('cancel_reason');
    }

    /** Ersetzt durch eine neuere Fassung. Ein Auftrag aus „Stornieren und neu“ ist dagegen storniert. */
    public function isReplaced(): bool
    {
        return $this->replaced_by_id !== null && $this->cancel_reason === null;
    }

    public function scopeValid(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('cancelled_by_id'))->whereNull($this->qualifyColumn('replaced_by_id'));
    }

    public function lines(): HasMany
    {
        return $this->hasMany(DocumentLine::class)->orderBy('position');
    }

    /** Zahlungsbuchungen (nur bei Rechnungen und Anzahlungsrechnungen), siehe PaymentService. */
    public function contactNotes(): HasMany
    {
        return $this->hasMany(ContactNote::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(DocumentPayment::class)->orderBy('paid_on')->orderBy('created_at');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    /** Eine Rechnung ohne Reise (Rechnung ohne Fahrt, Monatsrechnung) hat keine Abreise, sondern ein Leistungsdatum. */
    public function missingDateText(): string
    {
        return $this->type === DocumentType::Rechnung && $this->journey_id === null
            ? 'Bitte angeben, wann die Leistung war (Leistungszeitpunkt).'
            : 'Bitte das Abreisedatum (Leistungszeitpunkt) angeben.';
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_id');
    }

    /** Der neuere Beleg, der diesen ersetzt */
    public function replacedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaced_by_id');
    }

    /** Der Storno-Beleg zu diesem Beleg (falls storniert). */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'cancelled_by_id');
    }
}
