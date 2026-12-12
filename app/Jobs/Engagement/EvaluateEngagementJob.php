<?php

namespace App\Jobs\Engagement;

use App\Actions\Engagement\EvaluateEngagementAction;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * A member's facts looked at for XP and their level (EvaluateEngagementAction),
 * queued as a fact is written: one waiting per member however many facts come
 * meanwhile, and run again while facts are left.
 */
final class EvaluateEngagementJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public bool $failOnTimeout = true;

    /** How long a member's place in the queue is held: a job lost before it ran frees it within the hour. */
    public int $uniqueFor = 3600;

    public function __construct(public readonly int $userId) {}

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function handle(EvaluateEngagementAction $evaluate): void
    {
        if ($evaluate->handle($this->userId)) {
            self::dispatch($this->userId);
        }
    }
}
