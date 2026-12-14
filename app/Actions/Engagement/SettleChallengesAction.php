<?php

namespace App\Actions\Engagement;

use App\Models\EngagementChallenge;
use App\Models\EngagementChallengeEntry;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Challenges kept as time passes (docs/architecture/engagement.md,
 * "Challenges"): a member still doing one's tasks once they are due — a
 * little after, for a fact of their last moments looked at late — is looked
 * at once more, and completed where they did them in their days after all,
 * the look at their facts having waited; one who did not, or one still doing
 * the tasks of a challenge finished, is out of time, their seat free for
 * someone else; and a live challenge past its closing, with nobody left doing
 * its tasks, is finished.
 */
final class SettleChallengesAction
{
    /** How many entries due are looked at in one read. */
    private const int BATCH = 200;

    public function __construct(private readonly CompleteChallengesAction $complete) {}

    /** @return array{expired: int, completed: int, finished: int} */
    public function handle(CarbonImmutable $now): array
    {
        $stamp = ['expired_at' => $now->utc(), 'updated_at' => $now->utc()];
        $expired = 0;
        $completed = 0;

        EngagementChallengeEntry::query()->inPlay()->where('due_at', '<', $now->subMinutes(CompleteChallengesAction::LATE_MINUTES)->utc())
            ->with('challenge')->chunkById(self::BATCH, function ($entries) use ($now, $stamp, &$expired, &$completed): void {
                $members = User::query()->whereKey($entries->pluck('user_id')->all())->get()->keyBy('id');

                foreach ($entries as $entry) {
                    $member = $members->get($entry->user_id);

                    if ($member !== null && $this->complete->settle($member, $entry, $now)) {
                        $completed++;

                        continue;
                    }

                    // Out of time once: a look at their facts alongside this one finds it settled.
                    $expired += EngagementChallengeEntry::query()->whereKey($entry->id)->inPlay()->update($stamp);
                }
            });

        $expired += EngagementChallengeEntry::query()->inPlay()
            ->whereIn('challenge_id', EngagementChallenge::query()->where('status', EngagementChallenge::FINISHED)->select('id'))->update($stamp);

        $finished = EngagementChallenge::query()->where('status', EngagementChallenge::LIVE)
            ->whereNotNull('closes_at')->where('closes_at', '<=', $now->utc())
            ->whereDoesntHave('entries', fn ($entries) => $entries->inPlay())
            ->update(['status' => EngagementChallenge::FINISHED, 'updated_at' => $now->utc()]);

        return ['expired' => $expired, 'completed' => $completed, 'finished' => $finished];
    }
}
