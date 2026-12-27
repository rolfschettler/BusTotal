<?php

namespace App\Enums;

/** Stand eines Fahrtauftrags: Zu planen → Geplant (Bus, Fahrer und alle Uhrzeiten stehen fest) → Ausgegeben (Nummer, Fahrerblatt) → Rückerfasst. Ganz erledigt ist eine Fahrt erst mit bezahlter Rechnung, siehe TripAttention. */
enum TripOrderStatus: string
{
    case Entwurf = 'entwurf';
    case Disponiert = 'disponiert';
    case Ausgegeben = 'ausgegeben';
    case Erledigt = 'erledigt';

    public function label(): string
    {
        return match ($this) {
            self::Entwurf => 'Zu planen',
            self::Disponiert => 'Geplant',
            self::Ausgegeben => 'Ausgegeben',
            self::Erledigt => 'Rückerfasst',
        };
    }
}
