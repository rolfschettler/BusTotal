<?php

namespace App\Exceptions;

use App\Services\PlaceMatch;
use Exception;
use Illuminate\Http\JsonResponse;

/**
 * Zu einer Adresse passen mehrere Orte, oder keiner sicher. Die Antwort (422) sieht aus wie ein Eingabefehler am Feld und nennt dazu
 * unter `place_match` die Treffer zur Wahl. Der gewählte Treffer kommt beim nächsten Speichern als `place_choice` zurück.
 */
class AmbiguousPlaceException extends Exception
{
    public function __construct(public readonly PlaceMatch $match, public readonly string $field)
    {
        parent::__construct($match->message());
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'errors' => [$this->field => [$this->getMessage()]],
            'reason' => 'ambiguous_place',
            'place_match' => $this->match->toArray(),
        ], 422);
    }

    /** Eine Rückfrage an den Benutzer ist kein Fehler fürs Protokoll. */
    public function report(): bool
    {
        return true;
    }
}
