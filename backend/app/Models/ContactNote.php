<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ein Kontakt zu einem Angebot (Telefon, E-Mail, persönlich) mit dem Ergebnis und der Wiedervorlage. Wird nie geändert oder gelöscht;
 * eine Korrektur ist ein neuer Eintrag. Das Angebot selbst bleibt unverändert (GoBD).
 */
class ContactNote extends Model
{
    use Auditable, HasUuids;

    public const CHANNELS = ['telefon' => 'Telefon', 'email' => 'E-Mail', 'persoenlich' => 'Persönlich'];

    public const RESULTS = ['offen' => 'Noch offen', 'zugesagt' => 'Kunde sagt zu', 'abgesagt' => 'Kunde sagt ab'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['contacted_on' => 'date:Y-m-d', 'follow_up_on' => 'date:Y-m-d'];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
