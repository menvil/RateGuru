<?php

namespace App\Enums;

/**
 * How forward a Persona is in what it writes: reserved, mixed, or openly
 * horny. A closed set: the column accepts nothing else, whatever a request
 * carries. It says nothing about the people in a photo — what may be said
 * about them is the generation rules' to say, whatever the temperament.
 */
enum PersonaTemperament: string
{
    case Reserved = 'reserved';
    case Mixed = 'mixed';
    case Horny = 'horny';

    public function label(): string
    {
        return match ($this) {
            self::Reserved => 'Reserved',
            self::Mixed => 'Mixed',
            self::Horny => 'Horny',
        };
    }
}
