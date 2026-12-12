<?php

namespace App\Jobs\Engagement;

use App\Actions\Engagement\AwardMedalsAction;
use App\Enums\UserRole;
use App\Models\EngagementFact;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * A medal just switched on, given to the members whose history already earns
 * it (docs/architecture/engagement.md, "Medals"): the members with facts of a
 * signal it reads, a batch at a time, each award marked as from history so
 * nobody is told of it alone — a summary tells them later.
 */
final class AwardMedalFromHistoryJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Inside the default connection's retry window (90 s) with a margin; a batch is a few hundred members. */
    public int $timeout = 60;

    public bool $failOnTimeout = true;

    private const int BATCH = 200;

    public function __construct(public readonly int $medalId, public readonly int $afterUserId = 0) {}

    public function handle(AwardMedalsAction $medals): void
    {
        $medal = EngagementMedal::query()->find($this->medalId);

        if ($medal === null || $medal->status !== EngagementMedal::ACTIVE || $medal->byHand()) {
            return;
        }

        $users = EngagementFact::query()
            ->whereIn('signal', $medal->readsSignals())
            ->where('user_id', '>', $this->afterUserId)
            ->distinct()
            ->orderBy('user_id')
            ->limit(self::BATCH)
            ->pluck('user_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $now = CarbonImmutable::now();

        User::query()->whereKey($users)->where('role', UserRole::User->value)->whereNull('anonymized_at')->orderBy('id')->get()
            ->each(fn (User $user) => $medals->handle($user, $now, EngagementMedalAward::FROM_HISTORY, $medal->id));

        if (count($users) === self::BATCH) {
            self::dispatch($this->medalId, (int) end($users));
        }
    }
}
