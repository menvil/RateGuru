<?php

namespace App\Enums;

/**
 * How many typos a Persona leaves in what it writes. A closed set: the
 * column accepts nothing else, whatever a request carries.
 */
enum PersonaTypos: string
{
    case None = 'none';
    case Some = 'some';
    case Many = 'many';

    public function label(): string
    {
        return match ($this) {
            self::None => 'None',
            self::Some => 'Some',
            self::Many => 'Many',
        };
    }
}
