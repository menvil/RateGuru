<?php

namespace App\Enums;

/**
 * Which screen of a Duel a player stands on, as their fights say: the ladder
 * before the next rival, the gate before it for a guest, a fight under way,
 * the fight just won or lost, or the ladder beaten.
 */
enum GameDuelPhase: string
{
    case Ladder = 'ladder';
    case Gate = 'gate';
    case Round = 'round';
    case Won = 'won';
    case Lost = 'lost';
    case Champion = 'champion';
}
