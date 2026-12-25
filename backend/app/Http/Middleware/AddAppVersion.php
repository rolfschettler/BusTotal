<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Nennt in jeder Antwort der API den Stand des Servers. Offene Fenster merken daran, dass sie noch das Programm von vor
 * dem Update benutzen, und laden beim nächsten Seitenwechsel neu (Frontend: core/app-update.service.ts).
 */
class AddAppVersion
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($version = config('app.version')) {
            $response->headers->set('X-App-Version', $version);
        }

        return $response;
    }
}
