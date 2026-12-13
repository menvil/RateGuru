<?php

namespace App\Actions\Engagement;

use App\Enums\EngagementSignal;
use App\Enums\UserRole;
use App\Models\EngagementChallenge;
use App\Models\EngagementChallengeEntry;
use App\Models\EngagementMedalAward;
use App\Models\User;
use App\Notifications\ChallengeCompletedNotification;
use App\Queries\Engagement\EngagementConditionQuery;
use App\Support\Engagement\EngagementDay;
use App\Support\Engagement\EngagementOnSite;
use App\Support\Engagement\EngagementSubject;
use App\Support\Engagement\QuestRewards;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A member's challenges as their facts stand (docs/architecture/engagement.md,
 * "Challenges"), after their quests: each they joined and are still doing —
 * live or paused, not out of time — whose tasks they did in their days in it
 * is completed, once, and its reward given: its XP on the fact of it, a medal,
 * streak freezes. Its prize goes to them while one is left — waiting for an
 * administrator to give it — and otherwise they did it once the prizes ran
 * out.
 */
final class CompleteChallengesAction
{
    /** How long after a member is due a fact of their last moments, looked at late, still counts. */
    public const int LATE_MINUTES = 30;

    public function __construct(
        private readonly EngagementConditionQuery $conditions,
        private readonly RecordEngagementFactAction $facts,
        private readonly GiveEngagementRewardsAction $rewards,
    ) {}

    /** @return int the challenges completed now */
    public function handle(User $member, CarbonImmutable $now): int
    {
        if ($member->role !== UserRole::User || $member->anonymized_at !== null) {
            return 0;
        }

        $entries = EngagementChallengeEntry::query()->where('user_id', $member->id)->inPlay()
            ->where('due_at', '>=', $now->subMinutes(self::LATE_MINUTES)->utc())->with('challenge')->get();
        $completed = 0;

        foreach ($entries as $entry) {
            $completed += $this->did($member, $entry, $now) && $this->complete($member, $entry, $now) ? 1 : 0;
        }

        return $completed;
    }

    /**
     * A member's entry due a while ago, looked at once more before they are out of time: completed now where they did
     * its tasks in their days in it after all — the look at their last fact waiting longer than a fact of their last
     * moments is waited for.
     *
     * @return bool whether it was completed now
     */
    public function settle(User $member, EngagementChallengeEntry $entry, CarbonImmutable $now): bool
    {
        return $member->role === UserRole::User && $member->anonymized_at === null
            && $this->did($member, $entry, $now) && $this->complete($member, $entry, $now);
    }

    /** Whether a member did an entry's tasks in their days in it, the challenge counting them still. */
    private function did(User $member, EngagementChallengeEntry $entry, CarbonImmutable $now): bool
    {
        if (! $entry->challenge->counts() || $entry->joined_at === null || $entry->due_at === null) {
            return false;
        }

        try {
            $tasks = $entry->challenge->parsedTasks();
        } catch (InvalidArgumentException $exception) {
            // A challenge whose tasks cannot be read is reported and passed over.
            report($exception);

            return false;
        }

        return $this->conditions->met($member, $tasks, $now, [$entry->joined_at, $entry->due_at]);
    }

    private function complete(User $member, EngagementChallengeEntry $entry, CarbonImmutable $now): bool
    {
        return DB::transaction(function () use ($member, $entry, $now): bool {
            // The member as they are now, held while the challenge is completed: an account deleted meanwhile gets nothing.
            $holder = User::query()->whereKey($member->id)->sharedLock()->first();

            if ($holder === null || $holder->role !== UserRole::User || $holder->anonymized_at !== null) {
                return false;
            }

            // The challenge held while its prizes are counted: two members done at once never both get its last prize.
            $challenge = EngagementChallenge::query()->whereKey($entry->challenge_id)->lockForUpdate()->first();

            if ($challenge === null || ! $challenge->counts()) {
                return false;
            }

            $prize = EngagementChallengeEntry::NO_PRIZE;

            if ($challenge->prizes > 0) {
                $claimed = EngagementChallengeEntry::query()->where('challenge_id', $challenge->id)->whereIn('prize', EngagementChallengeEntry::CLAIMED)->count();
                $prize = $claimed < $challenge->prizes ? EngagementChallengeEntry::IN_REVIEW : EngagementChallengeEntry::MISSED;
            }

            // Completed once: a run alongside this one, or one that found them out of time, finds it settled.
            $done = EngagementChallengeEntry::query()->whereKey($entry->id)->whereNull('completed_at')->whereNull('expired_at')
                ->update(['completed_at' => $now->utc(), 'prize' => $prize, 'updated_at' => $now->utc()]) === 1;

            if (! $done) {
                return false;
            }

            $today = EngagementDay::forUser($holder, $now);
            // In the completion's transaction: a fact that cannot be written takes the completion back with it, so a
            // later look completes it and gives its XP.
            $this->facts->forMember($holder, EngagementSignal::ChallengeCompleted, EngagementSubject::of('challenge', (int) $challenge->id), $now, QuestRewards::xp($challenge->rewards));

            $this->rewards->handle($holder, $challenge->rewards, $now, $today, EngagementMedalAward::FROM_CHALLENGE);

            // Told in the bell once it commits, while members see Engagement.
            if (app(EngagementOnSite::class)->isOn()) {
                DB::afterCommit(fn () => $holder->notify(new ChallengeCompletedNotification((int) $challenge->id, $prize)));
            }

            return true;
        });
    }
}
