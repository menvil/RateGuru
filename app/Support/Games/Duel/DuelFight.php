<?php

namespace App\Support\Games\Duel;

use App\Enums\GameDuelStatus;

/**
 * A fight of an attempt's Duel as the ladder's rules read it: the rival's
 * place, its Persona, the frozen set it plays, its target, whether it is a
 * rematch, where it stands, the player's matches and the rounds answered.
 */
final readonly class DuelFight
{
    public function __construct(
        public int $id,
        public int $rung,
        public int $persona,
        public string $set,
        public int $target,
        public bool $rematch,
        public GameDuelStatus $status,
        public int $matches,
        public int $answered,
    ) {}
}
