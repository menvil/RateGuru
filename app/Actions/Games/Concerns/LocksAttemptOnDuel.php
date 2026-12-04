<?php

namespace App\Actions\Games\Concerns;

use App\Enums\GameFlowStepType;
use App\Exceptions\Games\CannotPlayGameException;
use App\Models\GameAttempt;
use App\Support\Games\Flow\FlowStepDraft;
use App\Support\Games\Flow\GameFlowRunner;
use App\Support\Games\Snapshot\GameVersionSnapshot;
use App\Support\Games\Snapshot\SnapshotDuel;

/**
 * The attempt a fight is started or answered on, locked: done with the game,
 * standing on its version's Duel, its game still letting started attempts
 * finish. Anything else — an older tab, an attempt that went on, a game
 * archived meanwhile — plays no fight.
 */
trait LocksAttemptOnDuel
{
    /**
     * @return array{GameAttempt, GameVersionSnapshot, SnapshotDuel, FlowStepDraft}
     *
     * @throws CannotPlayGameException
     */
    private function lockAttemptOnDuel(GameAttempt $attempt): array
    {
        $locked = GameAttempt::query()->whereKey($attempt->id)->lockForUpdate()->first();
        $snapshot = $locked?->version->read();
        $step = $snapshot !== null ? GameFlowRunner::ofType($snapshot->flowSteps(), GameFlowStepType::Duel) : null;

        if ($locked === null || $snapshot?->duel === null || $step === null || ! $locked->isCompleted()
            || $locked->current_step_key !== $step->key || ! $locked->game->status->letsStartedAttemptsFinish()) {
            throw CannotPlayGameException::becauseAttemptIsOver();
        }

        return [$locked, $snapshot, $snapshot->duel, $step];
    }
}
