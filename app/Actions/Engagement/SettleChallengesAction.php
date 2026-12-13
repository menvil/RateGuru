<?php

namespace App\Actions\Engagement;

use App\Models\EngagementChallenge;
use App\Models\EngagementChallengeEntry;
use Carbon\CarbonImmutable;

/**
 * Challenges kept as time passes (docs/architecture/engagement.md,
 * "Challenges"): a member still doing one's tasks once they are due — a
 * little after, for a fact of their last moments looked at late — or once it
 * is finished, is out of time, their seat free for someone else; and a live
 * challenge past its closing, with nobody left doing its tasks, is finished.
 */
final class SettleChallengesAction
{
    /** @return array{expired: int, finished: int} */
    public function handle(CarbonImmutable $now): array
    {
        $stamp = ['expired_at' => $now->utc(), 'updated_at' => $now->utc()];
        $expired = EngagementChallengeEntry::query()->inPlay()->where('due_at', '<', $now->subMinutes(CompleteChallengesAction::LATE_MINUTES)->utc())->update($stamp);
        $expired += EngagementChallengeEntry::query()->inPlay()
            ->whereIn('challenge_id', EngagementChallenge::query()->where('status', EngagementChallenge::FINISHED)->select('id'))->update($stamp);

        $finished = EngagementChallenge::query()->where('status', EngagementChallenge::LIVE)
            ->whereNotNull('closes_at')->where('closes_at', '<=', $now->utc())
            ->whereDoesntHave('entries', fn ($entries) => $entries->inPlay())
            ->update(['status' => EngagementChallenge::FINISHED, 'updated_at' => $now->utc()]);

        return ['expired' => $expired, 'finished' => $finished];
    }
}
