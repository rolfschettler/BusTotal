<?php

namespace App\Console\Commands;

use App\Models\Superadmin;
use App\Models\SuperadminAuditLog;
use App\Support\TemporaryPassword;
use App\Tenancy\TenantManager;
use Illuminate\Console\Command;

/**
 * Notweg, wenn ein Betreiber sein Passwort nicht mehr weiß: setzt ein vorläufiges. Bewusst nur auf der Kommandozeile,
 * wie das Anlegen; wer dort hinkommt, hat ohnehin Zugriff auf den Server.
 */
class SuperadminPassword extends Command
{
    protected $signature = 'superadmin:passwort {email : E-Mail-Adresse des Betreiber-Kontos}';

    protected $description = 'Setzt für ein Betreiber-Konto ein neues vorläufiges Passwort (zentrale Datenbank)';

    public function handle(TenantManager $manager): int
    {
        $manager->useCentral();
        $email = mb_strtolower((string) $this->argument('email'));
        $admin = Superadmin::where('email', $email)->first();

        if (! $admin) {
            $this->error("Es gibt kein Betreiber-Konto mit der Adresse {$email}.");
            $this->line('Vorhandene Konten: '.(Superadmin::orderBy('email')->pluck('email')->join(', ') ?: 'keine'));

            return self::FAILURE;
        }

        $temporary = TemporaryPassword::generate(14);
        $admin->forceFill(['password' => $temporary, 'must_change_password' => true])->save();
        $admin->tokens()->delete();
        SuperadminAuditLog::record('password_reset', $admin->id);

        $this->info("Neues Passwort für {$email} gesetzt. Alle Anmeldungen dieses Kontos sind beendet.");
        $this->line("Vorläufiges Passwort (wird nur jetzt angezeigt): {$temporary}");
        $this->line('Es muss beim nächsten Anmelden geändert werden.');
        if (! $admin->active) {
            $this->warn('Dieses Konto ist gesperrt und kann sich weiterhin nicht anmelden.');
        }

        return self::SUCCESS;
    }
}
