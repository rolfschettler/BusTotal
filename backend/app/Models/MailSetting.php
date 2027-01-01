<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Postfach der Firma. Bewusst OHNE `Auditable`: Das Protokoll würde das Passwort speichern. Änderungen protokolliert der Controller. */
class MailSetting extends Model
{
    use HasUuids;

    protected $fillable = ['from_address', 'from_name', 'host', 'port', 'username', 'password', 'copy_to', 'signature'];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return ['password' => 'encrypted', 'port' => 'integer'];
    }

    /** Ist das Postfach vollständig? Nach dem Zurückspielen in eine andere Firma fehlt das Passwort. */
    public function isComplete(): bool
    {
        return filled($this->getRawOriginal('password'));
    }
}
