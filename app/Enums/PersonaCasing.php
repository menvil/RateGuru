<?php

namespace App\Enums;

/**
 * How a Persona capitalises what it writes: as anyone would, all in
 * lowercase, or in capitals. A closed set: the column accepts nothing else,
 * whatever a request carries.
 */
enum PersonaCasing: string
{
    case Normal = 'normal';
    case Lower = 'lower';
    case Caps = 'caps';

    public function label(): string
    {
        return match ($this) {
            self::Normal => 'Normal',
            self::Lower => 'Lowercase',
            self::Caps => 'Caps',
        };
    }
}
