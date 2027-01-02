<?php

namespace App\Support\Engagement;

use App\Actions\Engagement\CompleteQuestsAction;
use App\Enums\UserRole;
use App\Models\EngagementQuest;
use App\Models\User;
use App\Queries\Engagement\EngagementConditionQuery;
use App\Support\Translations\TranslatableField;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * A member's quests as they see them on their journey (docs/architecture/
 * engagement.md, "Quests"): today's, this week's, the season's and their own,
 * each with its name in their language, its reward, and each task with how far
 * they are — and how long until a new day's or week's. A personal quest a
 * member is shown is offered to them from then on (CompleteQuestsAction::offer()).
 */
final readonly class SiteQuests
{
    public function __construct(
        private EngagementConditionQuery $conditions,
        private CompleteQuestsAction $quests,
    ) {}

    /**
     * @return list<array{kind: string, refreshesIn: string|null, quests: list<array{name: string, done: bool, reward: string, endsIn: string|null, tasks: list<array{text: string, counted: int, needed: int, done: bool}>}>}>
     */
    public function for(User $user, CarbonImmutable $now): array
    {
        // A member's alone: staff and deleted accounts are offered none.
        if ($user->role !== UserRole::User || $user->anonymized_at !== null) {
            return [];
        }

        $today = EngagementDay::forUser($user, $now);
        $quests = EngagementQuest::query()->active()->orderBy('position')->orderBy('id')->get();
        $offers = $this->quests->offersOf($user, array_values($quests->all()), $today);
        $groups = [];
        $next = [];
        // The names of the medals their rewards give, in one read for every quest.
        $medalNames = QuestRewards::medalNamesFor($quests->map(fn (EngagementQuest $quest): array => $quest->rewards ?? [])->all());

        foreach ($quests as $quest) {
            $period = $quest->periodOn($today);

            if ($period === null) {
                continue;
            }

            try {
                $offer = $offers[$quest->id.'|'.$period] ?? null;

                if ($offer === null && ! $this->quests->offer($user, $quest, $now)) {
                    continue;
                }

                $progress = $this->conditions->progress($user, $quest->parsedTasks(), $now);
            } catch (InvalidArgumentException) {
                continue;
            }

            $done = $offer?->completed_at !== null;
            // When the kind's new ones come: the member's next day, or Monday — the quest's own reckoning.
            $next[$quest->kind] ??= in_array($quest->kind, [EngagementQuest::DAILY, EngagementQuest::WEEKLY], true) ? $quest->nextPeriodOn($today) : null;
            $groups[$quest->kind][] = [
                'name' => TranslatableField::resolve($quest->name_translations, $quest->name),
                'done' => $done,
                'reward' => QuestRewards::forMember($quest->rewards, $medalNames),
                'endsIn' => $quest->kind === EngagementQuest::SEASONAL ? $this->until($user, (string) $quest->nextPeriodOn($today), $now) : null,
                'tasks' => QuestTasks::progress($progress, $done),
            ];
        }

        return array_values(collect(EngagementQuest::KINDS)->keys()
            ->filter(fn (string $kind): bool => isset($groups[$kind]))
            ->map(fn (string $kind): array => [
                'kind' => $kind,
                'refreshesIn' => isset($next[$kind]) ? $this->until($user, $next[$kind], $now) : null,
                'quests' => $groups[$kind],
            ])->all());
    }

    /** How long until the member's own midnight of a day, in their language: "5 hours 12 minutes". */
    private function until(User $user, string $day, CarbonImmutable $now): string
    {
        return EngagementDuration::until(CarbonImmutable::parse($day, EngagementDay::zoneOf($user)), $now);
    }
}
