<?php

namespace App\Enums;

/**
 * What a content set is in a published version: its main game, a rival's set
 * on its Duel's ladder, or a set its rematches are played on.
 */
enum GameSetRole: string
{
    case Main = 'main';
    case Rung = 'rung';
    case Rematch = 'rematch';
}
