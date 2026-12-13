<?php

namespace App\Actions\Engagement;

use App\Models\EngagementFact;
use App\Models\EngagementMedalAward;
use App\Models\EngagementProfile;

/**
 * What an account gathered for Engagement, gone (docs/architecture/engagement.md):
 * its facts — and with them their XP — its XP and level, and the medals it was
 * given. For an account deleted, never confirmed, or taken back by the owner
 * of its address from whoever created it. Called inside the caller's
 * transaction, with the account locked.
 */
final class ForgetAccountEngagementAction
{
    public function handle(int $userId): void
    {
        EngagementFact::query()->where('user_id', $userId)->delete();
        EngagementProfile::query()->where('user_id', $userId)->delete();
        EngagementMedalAward::query()->where('user_id', $userId)->delete();
    }
}
