<?php

namespace App\Support\Engagement;

use App\Actions\Engagement\CompleteQuestsAction;
use App\Enums\UserRole;
use App\Models\EngagementMedal;
use App\Models\EngagementQuest;
use App\Models\User;
use App\Queries\Engagement\EngagementConditionQuery;
use App\Support\Translations\TranslatableField;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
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
        $offers = $this->quests->offersOf($user, $quests->all(), $today);
        $groups = [];
        $next = [];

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
                'reward' => self::reward($quest->rewards),
                'endsIn' => $quest->kind === EngagementQuest::SEASONAL ? $this->until($user, (string) $quest->nextPeriodOn($today), $now) : null,
                'tasks' => array_map(fn (array $task): array => [
                    'text' => QuestTasks::phrase($task['row']),
                    'counted' => $done ? max($task['row']->value, 1) : min((int) ($task['counted'] ?? 0), max($task['row']->value, 1)),
                    'needed' => max($task['row']->value, 1),
                    'done' => $done || $task['met'],
                ], $progress),
            ];
        }

        return collect(EngagementQuest::KINDS)->keys()
            ->filter(fn (string $kind): bool => isset($groups[$kind]))
            ->map(fn (string $kind): array => [
                'kind' => $kind,
                'refreshesIn' => isset($next[$kind]) ? $this->until($user, $next[$kind], $now) : null,
                'quests' => $groups[$kind],
            ])->values()->all();
    }

    /** A reward in the reader's words: "+50 XP · Streak freezes: 1 · Medal: Voter". */
    private static function reward(array $rewards): string
    {
        return collect($rewards)->map(fn (array $reward): string => match ($reward['type'] ?? null) {
            QuestRewards::XP => __('engagement.journey.quest_reward_xp', ['xp' => number_format((int) ($reward['xp'] ?? 0))]),
            QuestRewards::FREEZES => __('engagement.journey.quest_reward_freezes', ['count' => (int) ($reward['count'] ?? 0)]),
            QuestRewards::MEDAL => ($name = self::medalName((string) ($reward['medal'] ?? ''))) === '' ? '' : __('engagement.journey.quest_reward_medal', ['name' => $name]),
            default => '',
        })->filter()->implode(' · ');
    }

    private static function medalName(string $key): string
    {
        // A medal switched off or hidden since is not said: it is not given either.
        $medal = EngagementMedal::query()->where('key', $key)->active()->where('hidden', false)->first();

        return $medal === null ? '' : TranslatableField::resolve($medal->name_translations, $medal->name);
    }

    /** How long until the member's own midnight of a day, in their language: "5 hours 12 minutes". */
    private function until(User $user, string $day, CarbonImmutable $now): string
    {
        $midnight = CarbonImmutable::parse($day, EngagementDay::zoneOf($user));

        // Montenegrin as Carbon knows it: Serbian Latin as written in Montenegro.
        $locale = app()->getLocale() === 'cnr' ? 'sr_Latn_ME' : app()->getLocale();

        return CarbonInterval::seconds(max(60, $midnight->getTimestamp() - $now->getTimestamp()))->cascade()
            ->locale($locale)->forHumans(['parts' => 2, 'join' => true]);
    }
}
