<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\Concerns\Auditable;
use App\Support\JourneySearchTerms;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Reisevorhaben: schlanker, optionaler Container (Kunde, Titel, Zeitraum) mit Abschnitten. Er wird von Hand geplant („Neue Reise
 * planen“, `manual`) oder entsteht mit dem Kurzweg „Angebot erstellen“ aus der Streckenplanung. Summen, Marge und Stand werden aus
 * den Belegen abgeleitet, nie hier gespeichert.
 *
 * Abgesagt wird eine Reise von Hand (JourneyCancellationService). Abgeschlossen ist sie von selbst; die Regel steht nur hier
 * (completionRule).
 */
class Journey extends Model
{
    use Auditable, HasUuids;

    /** Bezahlt zum Beleg `d`, wie in PaymentService::paidTotals */
    private const PAID = "ROUND(COALESCE((SELECT SUM(CASE WHEN p.kind = 'eingang' THEN p.amount ELSE -p.amount END)
        FROM document_payments p WHERE p.document_id = d.id AND p.cancelled_at IS NULL), 0), 2)";

    protected $fillable = ['title', 'customer_id', 'manual', 'date_from', 'date_to'];

    protected function casts(): array
    {
        return ['date_from' => 'date:Y-m-d', 'date_to' => 'date:Y-m-d', 'cancelled_on' => 'date:Y-m-d', 'manual' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saved(function (Journey $journey) {
            if ($journey->wasRecentlyCreated || $journey->wasChanged('title')) {
                JourneySearchTerms::refresh($journey->id);
            }
        });
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_on !== null;
    }

    public function scopeCancelled(Builder $query): void
    {
        $query->whereNotNull('journeys.cancelled_on');
    }

    /**
     * Abgesagt, aber auf einer Anzahlung oder einem stornierten Beleg liegt noch Geld des Kunden. Eine Anzahlung, die eine gültige
     * Rechnung abgezogen hat, sortiert erst ProcessAttention::refunds aus.
     */
    public function scopeRefundable(Builder $query): void
    {
        $query->whereNotNull('journeys.cancelled_on')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('documents as d')->whereColumn('d.journey_id', 'journeys.id')
                ->where(fn ($w) => $w->where('d.type', DocumentType::Anzahlung->value)
                    ->orWhere(fn ($r) => $r->where('d.type', DocumentType::Rechnung->value)->whereNotNull('d.cancelled_by_id')))
                ->whereRaw(self::PAID.' > 0'));
    }

    /** Alles, was weder abgesagt noch abgeschlossen ist. */
    public function scopeRunning(Builder $query): void
    {
        $query->whereNull('journeys.cancelled_on')->whereNot(fn (Builder $w) => self::completionRule($w));
    }

    public function scopeCompleted(Builder $query): void
    {
        $query->whereNull('journeys.cancelled_on')->where(fn (Builder $w) => self::completionRule($w));
    }

    /**
     * Abgeschlossen: Der Kunde hat abgelehnt (rejectedRule), oder die Reise liegt vor heute (ohne Reisedatum nie), es gibt eine gültige festgeschriebene Rechnung, und keine
     * Rechnung der Reise ist noch offen (Entwurf oder nicht voll bezahlt). Anzahlungen zählen nicht, außer auf einem stornierten Beleg liegt noch Geld des Kunden. Alle Bedingungen sind auch bei
     * leeren Feldern eindeutig wahr oder falsch, damit die Umkehrung (scopeRunning) keine Reise verliert.
     */
    private static function completionRule(Builder $query): void
    {
        $query->where(fn (Builder $w) => self::rejectedRule($w))->orWhere(fn (Builder $w) => self::billedRule($w));
    }

    /**
     * Der Kunde hat das geltende Angebot abgelehnt und es gibt keinen anderen gültigen Beleg. Meldet er sich wieder (neuer Kontakt,
     * neues Angebot), läuft der Vorgang weiter.
     */
    private static function rejectedRule(Builder $query): void
    {
        $answer = "COALESCE((SELECT n.result FROM contact_notes n WHERE n.document_id = d.id
            ORDER BY n.contacted_on DESC, n.created_at DESC, n.id DESC LIMIT 1), '')";
        $valid = fn ($q) => $q->selectRaw('1')->from('documents as d')->whereColumn('d.journey_id', 'journeys.id')
            ->where('d.type', '!=', DocumentType::Gutschrift->value)->whereNull('d.cancelled_by_id')->whereNull('d.replaced_by_id');

        $query->whereExists(fn ($q) => $valid($q)->whereRaw("$answer = 'abgesagt'"))
            ->whereNotExists(fn ($q) => $valid($q)->whereRaw("$answer <> 'abgesagt'"));
    }

    private static function billedRule(Builder $query): void
    {
        $today = Carbon::today('Europe/Berlin')->toDateString();
        $invoices = fn ($q) => $q->selectRaw('1')->from('documents as d')->whereColumn('d.journey_id', 'journeys.id')
            ->where('d.type', DocumentType::Rechnung->value)->whereNull('d.cancelled_by_id');

        $query->where(fn ($date) => $date
            ->where(fn ($a) => $a->whereNotNull('journeys.date_to')->where('journeys.date_to', '<', $today))
            ->orWhere(fn ($b) => $b->whereNull('journeys.date_to')->whereNotNull('journeys.date_from')->where('journeys.date_from', '<', $today)))
            ->whereExists(fn ($q) => $invoices($q)->where('d.status', DocumentStatus::Festgeschrieben->value))
            // Bezahlt wie in PaymentService::paidTotals: Eingänge minus Rückzahlungen, ohne stornierte Buchungen
            ->whereNotExists(fn ($q) => $invoices($q)->where(fn ($open) => $open
                ->where('d.status', DocumentStatus::Entwurf->value)
                ->orWhereRaw("ROUND(d.payable_total - COALESCE((SELECT SUM(CASE WHEN p.kind = 'eingang' THEN p.amount ELSE -p.amount END)
                    FROM document_payments p WHERE p.document_id = d.id AND p.cancelled_at IS NULL), 0), 2) <> 0")))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('documents as d')->whereColumn('d.journey_id', 'journeys.id')
                ->whereIn('d.type', [DocumentType::Rechnung->value, DocumentType::Anzahlung->value])->whereNotNull('d.cancelled_by_id')
                ->whereRaw(self::PAID.' > 0'));
    }

    /** Reise aus einzelnen Fahrten (RideService), im Unterschied zu einer einzelnen Fahrt */
    public function isCollection(): bool
    {
        return JourneySection::withTrashed()->where('journey_id', $this->id)->whereNotNull('ride_id')->exists();
    }

    public function sections(): HasMany
    {
        return $this->hasMany(JourneySection::class)->orderBy('position');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
