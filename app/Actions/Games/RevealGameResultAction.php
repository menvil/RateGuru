<?php

namespace App\Actions\Games;

use App\Enums\GameEventType;
use App\Enums\GameFlowStepType;
use App\Models\GameAttempt;
use App\Support\Games\Flow\GameFlowRunner;
use App\Support\Games\Play\GameVisitor;
use Illuminate\Support\Facades\DB;

/**
 * A guest's "Not now — show my result" on a Full Result that hid it until
 * they signed up: the result is theirs on this attempt from now on, and the
 * choice is counted. Only from the step the attempt stands on, only while
 * that step offers it, and only once.
 */
final class RevealGameResultAction
{
    public function __construct(
        private readonly GameEventRecorder $events,
    ) {}

    /** @return bool whether the result is the guest's to see now */
    public function handle(GameAttempt $attempt, GameVisitor $visitor): bool
    {
        if (! $visitor->isAnonymous()) {
            return true;
        }

        return DB::transaction(function () use ($attempt, $visitor): bool {
            $locked = GameAttempt::query()->whereKey($attempt->id)->lockForUpdate()->first();

            if ($locked === null || ! $locked->isCompleted() || $locked->current_step_key === null) {
                return false;
            }

            if ($locked->result_revealed_at !== null) {
                $attempt->setRawAttributes($locked->getAttributes(), true);

                return true;
            }

            $step = GameFlowRunner::find($locked->version->read()->flowSteps(), $locked->current_step_key);

            if ($step?->type !== GameFlowStepType::FullResult || ! $step->offersResult()) {
                return false;
            }

            $locked->forceFill(['result_revealed_at' => now(), 'last_activity_at' => now()])->save();
            $this->events->record(GameEventType::ResultRevealed, (int) $locked->game_id, $visitor, attempt: $locked);
            $attempt->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
    }
}
