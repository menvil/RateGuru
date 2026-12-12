<?php

namespace App\Actions\Engagement;

use App\Enums\EngagementSignal;
use App\Enums\UserRole;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\EngagementQuest;
use App\Models\EngagementQuestOffer;
use App\Models\User;
use App\Notifications\QuestCompletedNotification;
use App\Queries\Engagement\EngagementConditionQuery;
use App\Support\Engagement\EngagementDay;
use App\Support\Engagement\EngagementOnSite;
use App\Support\Engagement\EngagementSubject;
use App\Support\Engagement\QuestRewards;
use App\Support\Engagement\StreakTracker;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A member's quests as their facts stand (docs/architecture/engagement.md,
 * "Quests"), after their XP and medals: each active quest of their day, week
 * or season whose every task they did is completed — once a period — and its
 * reward given: its XP on the fact of it, a medal, streak freezes. A personal
 * quest is offered once its audience matches the member (offer()), and stays
 * offered, so doing its tasks — which may well change who matches — still
 * completes it.
 */
final class CompleteQuestsAction
{
    public function __construct(
        private readonly EngagementConditionQuery $conditions,
        private readonly RecordEngagementFactAction $facts,
        private readonly AwardMedalsAction $medals,
        private readonly StreakTracker $streaks,
    ) {}

    /** @return int the quests completed now */
    public function handle(User $user, CarbonImmutable $now): int
    {
        if ($user->role !== UserRole::User || $user->anonymized_at !== null) {
            return 0;
        }

        $today = EngagementDay::forUser($user, $now);
        $quests = EngagementQuest::query()->active()->orderBy('position')->orderBy('id')->get();
        $offers = $this->offersOf($user, $quests->all(), $today);
        $completed = 0;

        foreach ($quests as $quest) {
            $period = $quest->periodOn($today);
            $offer = $period === null ? null : $offers[$quest->id.'|'.$period] ?? null;

            if ($period === null || $offer?->completed_at !== null) {
                continue;
            }

            try {
                $tasks = $quest->parsedTasks();

                if ($offer === null && ! $this->offer($user, $quest, $now)) {
                    continue;
                }
            } catch (InvalidArgumentException $exception) {
                // A quest whose tasks or audience cannot be read is reported and passed over.
                report($exception);

                continue;
            }

            if ($this->conditions->met($user, $tasks, $now)) {
                $completed += $this->complete($user, $quest, $period, $now, $today) ? 1 : 0;
            }
        }

        return $completed;
    }

    /**
     * Offers a member a personal quest once its audience matches them — kept, so it stays offered — and says whether
     * a quest is offered to them: every other kind always is, on its days.
     *
     * @throws InvalidArgumentException when its audience cannot be read
     */
    public function offer(User $user, EngagementQuest $quest, CarbonImmutable $now): bool
    {
        if ($user->role !== UserRole::User || $user->anonymized_at !== null) {
            return false;
        }

        if ($quest->kind !== EngagementQuest::PERSONAL) {
            return true;
        }

        $audience = $quest->parsedAudience();

        if ($audience !== null && ! $this->conditions->met($user, $audience, $now)) {
            return false;
        }

        EngagementQuestOffer::query()->insertOrIgnore([
            'quest_id' => $quest->id,
            'user_id' => $user->id,
            'period' => EngagementQuest::ONCE,
            'offered_at' => $now->utc(),
            'created_at' => $now->utc(),
            'updated_at' => $now->utc(),
        ]);

        return true;
    }

    /**
     * The member's offers of these quests for the periods their day falls in, by quest and period: never the
     * days and weeks gone.
     *
     * @param  list<EngagementQuest>  $quests
     * @return array<string, EngagementQuestOffer>
     */
    public function offersOf(User $user, array $quests, string $today): array
    {
        $periods = array_values(array_unique(array_filter(array_map(fn (EngagementQuest $quest): ?string => $quest->periodOn($today), $quests))));

        return $periods === [] ? [] : EngagementQuestOffer::query()->where('user_id', $user->id)->whereIn('period', $periods)
            ->whereIn('quest_id', array_map(fn (EngagementQuest $quest): int => (int) $quest->id, $quests))->get()
            ->keyBy(fn (EngagementQuestOffer $offer): string => $offer->quest_id.'|'.$offer->period)->all();
    }

    private function complete(User $user, EngagementQuest $quest, string $period, CarbonImmutable $now, string $today): bool
    {
        return DB::transaction(function () use ($user, $quest, $period, $now, $today): bool {
            EngagementQuestOffer::query()->insertOrIgnore([
                'quest_id' => $quest->id,
                'user_id' => $user->id,
                'period' => $period,
                'offered_at' => $now->utc(),
                'created_at' => $now->utc(),
                'updated_at' => $now->utc(),
            ]);

            // Completed once: a run alongside this one finds it done.
            $done = EngagementQuestOffer::query()->where('quest_id', $quest->id)->where('user_id', $user->id)->where('period', $period)
                ->whereNull('completed_at')->update(['completed_at' => $now->utc(), 'updated_at' => $now->utc()]) === 1;

            if (! $done) {
                return false;
            }

            $rewards = $quest->rewards;
            $this->facts->record($user, EngagementSignal::QuestCompleted, EngagementSubject::of('quest', $quest->key, 'period', $period), $now, QuestRewards::xp($rewards));

            foreach ($rewards as $reward) {
                match ($reward['type'] ?? null) {
                    QuestRewards::MEDAL => $this->giveMedal($user, (string) ($reward['medal'] ?? ''), $now, $today),
                    QuestRewards::FREEZES => $this->streaks->giveFreezes((int) $user->id, (int) ($reward['count'] ?? 0), $today),
                    default => null,
                };
            }

            if (app(EngagementOnSite::class)->isOn()) {
                DB::afterCommit(fn () => $user->notify(new QuestCompletedNotification((int) $quest->id)));
            }

            return true;
        });
    }

    /** A medal a quest gives: one given once, or the member's week or month of a repeated one — never one archived or in tiers. */
    private function giveMedal(User $user, string $key, CarbonImmutable $now, string $today): void
    {
        $medal = EngagementMedal::query()->where('key', $key)->first();

        if ($medal === null || $medal->status === EngagementMedal::ARCHIVED || $medal->type === EngagementMedal::TIERS) {
            return;
        }

        $period = $medal->type === EngagementMedal::REPEAT ? AwardMedalsAction::period($medal, $today) : '';
        $this->medals->give($user, $medal, 0, $period, $now, EngagementMedalAward::FROM_QUEST);
    }
}
