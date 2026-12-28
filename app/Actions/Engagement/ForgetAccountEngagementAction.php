<?php

namespace App\Actions\Engagement;

use App\Actions\Analytics\ForgetMemberMomentsAction;
use App\Models\EngagementBoardOvertake;
use App\Models\EngagementBoardPlace;
use App\Models\EngagementBoardScore;
use App\Models\EngagementChallenge;
use App\Models\EngagementChallengeEntry;
use App\Models\EngagementFact;
use App\Models\EngagementMedalAward;
use App\Models\EngagementProfile;
use App\Models\EngagementQuestOffer;
use App\Models\EngagementStreak;
use App\Models\EngagementTitleHolder;
use App\Models\User;

/**
 * What an account gathered for Engagement, gone (docs/architecture/engagement.md):
 * its facts — and with them their XP — its XP and level, the medals it was
 * given, its streak — and the moments Analytics keeps of both —, its quests, its challenges, its places on the
 * leaderboards, and its titles. For an account deleted, never confirmed, or
 * taken back by the owner of its address from whoever created it. Called
 * inside the caller's transaction, with the account locked: what gives a
 * member anything holds the account while it does and reads it again, so it
 * waits for this and then finds the account gone.
 */
final class ForgetAccountEngagementAction
{
    public function handle(int $userId): void
    {
        EngagementFact::query()->where('user_id', $userId)->delete();
        app(ForgetMemberMomentsAction::class)->forgetEngagement($userId);
        EngagementProfile::query()->where('user_id', $userId)->delete();
        EngagementMedalAward::query()->where('user_id', $userId)->delete();
        EngagementStreak::query()->where('user_id', $userId)->delete();
        EngagementQuestOffer::query()->where('user_id', $userId)->delete();
        $this->forgetChallenges($userId);
        EngagementBoardScore::query()->where('user_id', $userId)->delete();
        EngagementBoardPlace::query()->where('user_id', $userId)->delete();
        EngagementBoardOvertake::query()->where('user_id', $userId)->orWhere('by_user_id', $userId)->delete();
        EngagementTitleHolder::query()->where('user_id', $userId)->delete();
        User::query()->whereKey($userId)->update(['shown_title_id' => null]);
    }

    /**
     * Its challenges, gone — and a prize of theirs waiting for a check back in its challenge, passed on as a prize
     * refused is (PassChallengePrizeOnAction), each challenge held while it is, in one order.
     */
    private function forgetChallenges(int $userId): void
    {
        // Every challenge they are in held first, in one order, and only then what of theirs waits for a check: a prize
        // decided or passed on meanwhile is read as it was left. No entry of theirs comes meanwhile — joining and
        // completing hold the account.
        $challenges = EngagementChallengeEntry::query()->where('user_id', $userId)->distinct()->pluck('challenge_id')
            ->map(fn (mixed $id): int => (int) $id)->sort()->values()->all();
        EngagementChallenge::query()->whereKey($challenges)->orderBy('id')->lockForUpdate()->pluck('id');

        $waiting = EngagementChallengeEntry::query()->where('user_id', $userId)->where('prize', EngagementChallengeEntry::IN_REVIEW)
            ->orderBy('challenge_id')->pluck('challenge_id')->map(fn (mixed $id): int => (int) $id)->all();

        EngagementChallengeEntry::query()->where('user_id', $userId)->delete();

        foreach ($waiting as $challengeId) {
            app(PassChallengePrizeOnAction::class)->handle($challengeId);
        }
    }
}
