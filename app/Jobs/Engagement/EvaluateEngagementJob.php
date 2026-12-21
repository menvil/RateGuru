<?php

namespace App\Jobs\Engagement;

use App\Actions\Engagement\AwardMedalsAction;
use App\Actions\Engagement\CompleteChallengesAction;
use App\Actions\Engagement\CompleteQuestsAction;
use App\Actions\Engagement\EvaluateEngagementAction;
use App\Actions\Engagement\GiveTitlesAction;
use App\Actions\Engagement\UpdateBoardScoresAction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * A member's facts looked at for XP and their level (EvaluateEngagementAction),
 * then their medals (AwardMedalsAction), quests (CompleteQuestsAction), challenges (CompleteChallengesAction), titles
 * (GiveTitlesAction) and leaderboard scores (UpdateBoardScoresAction), queued as a fact is written: one waiting per member however many facts come
 * meanwhile, and run again while facts are left.
 */
final class EvaluateEngagementJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Inside the default connection's retry window (90 s) with a margin: a run is one batch of a member's facts. */
    public int $timeout = 60;

    public bool $failOnTimeout = true;

    /** How long a member's place in the queue is held: a job lost before it ran frees it within the hour. */
    public int $uniqueFor = 3600;

    public function __construct(public readonly int $userId) {}

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function handle(EvaluateEngagementAction $evaluate, AwardMedalsAction $medals, CompleteQuestsAction $quests, CompleteChallengesAction $challenges, GiveTitlesAction $titles, UpdateBoardScoresAction $boards): void
    {
        if ($evaluate->handle($this->userId)) {
            self::dispatch($this->userId);

            return;
        }

        // The member's facts all looked at: the medals they earn now.
        $user = User::query()->find($this->userId);

        if ($user !== null) {
            $medals->handle($user, CarbonImmutable::now());
            // Then their quests: a medal just earned may be a task of one. Then their scores on the leaderboards.
            $quests->handle($user, CarbonImmutable::now());
            // Then their challenges: a medal just earned — by its rule or as a quest's reward — may be a task of one. A
            // failure reported, never keeping the titles and scores below from their facts.
            try {
                $challenges->handle($user, CarbonImmutable::now());
            } catch (Throwable $exception) {
                report($exception);
            }
            // The titles a medal or a level unlocks — a failure reported, never keeping the scores below from their facts.
            try {
                $titles->handle($user, CarbonImmutable::now());
            } catch (Throwable $exception) {
                report($exception);
            }
            $boards->handle($user, CarbonImmutable::now());
        }
    }
}
