<?php

namespace App\Http\Middleware;

use App\Services\Backup\Maintenance;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sperrt die fachliche API einer Firma, solange dort eine Rücksicherung oder Datenbank-Aktualisierung läuft (oder abgebrochen ist).
 * Anmeldung und Datensicherung sind davon ausgenommen (eigene Routengruppe).
 */
class EnsureNoMaintenance
{
    public function __construct(private Maintenance $maintenance) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($state = $this->maintenance->state()) {
            // `code` unterscheidet die Wartung im Frontend von einem Server, der nicht erreichbar ist (auch 503).
            return response()->json([
                'message' => 'Das Programm ist gerade für kurze Zeit gesperrt. '.$state['reason'].' Bitte in einigen Minuten noch einmal versuchen.',
                'code' => 'maintenance',
            ], 503);
        }

        return $next($request);
    }
}
