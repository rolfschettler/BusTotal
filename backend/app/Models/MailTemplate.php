<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Eigener Text der Firma für eine Art von Mail. Ohne Eintrag gilt die Vorgabe aus MailTexts. */
class MailTemplate extends Model
{
    use Auditable, HasUuids;

    protected $fillable = ['kind', 'subject', 'body'];
}
