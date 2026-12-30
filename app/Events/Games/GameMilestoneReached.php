<?php

namespace App\Events\Games;

use App\Contracts\Games\FlowGoal;
use App\Enums\GameMilestone;
use App\Support\Games\Play\GameVisitor;
use Carbon\CarbonImmutable;

/**
 * A play reached a moment the traffic tracker counts — or its flow's goal,
 * when `goal` is set, with when it was reached (`doneAt`) where it is found
 * after that. Raised synchronously inside the transaction of the
 * action that recorded the moment, so what the tracker writes for it is
 * committed or rolled back with the game's own record.
 */
final readonly class GameMilestoneReached
{
    public function __construct(
        public GameMilestone|string $milestone,
        public int $gameId,
        public int $versionId,
        public int $attemptId,
        public ?int $visitId,
        public GameVisitor $visitor,
        public int $roundCount,
        public ?FlowGoal $goal = null,
        public ?CarbonImmutable $doneAt = null,
    ) {}

    public function isGoal(): bool
    {
        return $this->goal !== null;
    }
}
