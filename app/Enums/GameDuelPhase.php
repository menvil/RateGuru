<?php

namespace App\Enums;

/**
 * Which screen of a Duel a player stands on, as their fights say: the ladder
 * before its first rival, a fight under way, the fight just won or lost, or
 * the ladder beaten. A guest meets the gate on the way on from a win, when
 * the next rival stands behind it (DuelLadderState::$gated).
 */
enum GameDuelPhase: string
{
    case Ladder = 'ladder';
    case Round = 'round';
    case Won = 'won';
    case Lost = 'lost';
    case Champion = 'champion';
}
