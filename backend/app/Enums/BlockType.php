<?php

namespace App\Enums;

/** Warum ein Bus gesperrt ist */
enum BlockType: string
{
    case Werkstatt = 'werkstatt';
    case Pruefung = 'pruefung';
    case Sonstige = 'sonstige';

    public function label(): string
    {
        return match ($this) {
            self::Werkstatt => 'Werkstatt',
            self::Pruefung => 'Prüfung (HU, SP)',
            self::Sonstige => 'Gesperrt',
        };
    }
}
