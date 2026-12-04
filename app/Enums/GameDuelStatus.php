<?php

namespace App\Enums;

/** Where a fight of a Duel stands: under way, won — a tie counts for the player — or lost. */
enum GameDuelStatus: string
{
    case Started = 'started';
    case Won = 'won';
    case Lost = 'lost';
}
