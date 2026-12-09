<?php

namespace App\Enums;

/**
 * How often a Persona turns up to write: a regular, or now and then. A
 * closed set: the column accepts nothing else, whatever a request carries.
 */
enum PersonaActivity: string
{
    case Regular = 'regular';
    case Occasional = 'occasional';

    public function label(): string
    {
        return match ($this) {
            self::Regular => 'Regular',
            self::Occasional => 'Occasional',
        };
    }
}
