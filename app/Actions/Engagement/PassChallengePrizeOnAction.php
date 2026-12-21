<?php

namespace App\Actions\Engagement;

use App\Models\EngagementChallengeEntry;
use App\Models\User;
use App\Notifications\ChallengeCompletedNotification;
use App\Support\Engagement\EngagementOnSite;
use Illuminate\Support\Facades\DB;

/**
 * A challenge's prize back in it — refused, or its member's account deleted —
 * passed on (docs/architecture/engagement.md, "Challenges"): to the first
 * member who did it once the prizes had run out, if one did, their prize
 * waiting for a check now and told so; otherwise to whoever does it next.
 * Called inside the caller's transaction, the challenge held, as it is while
 * its prizes are counted (CompleteChallengesAction).
 */
final class PassChallengePrizeOnAction
{
    /** @return bool whether a member who did it was waiting for one */
    public function handle(int $challengeId): bool
    {
        $next = EngagementChallengeEntry::query()->where('challenge_id', $challengeId)->where('prize', EngagementChallengeEntry::MISSED)
            ->orderBy('completed_at')->orderBy('id')->lockForUpdate()->first();

        if ($next === null) {
            return false;
        }

        $next->forceFill(['prize' => EngagementChallengeEntry::IN_REVIEW])->save();
        $member = User::query()->find($next->user_id);

        if ($member !== null && app(EngagementOnSite::class)->isOn()) {
            DB::afterCommit(fn () => $member->notify(new ChallengeCompletedNotification($challengeId, EngagementChallengeEntry::IN_REVIEW)));
        }

        return true;
    }
}
