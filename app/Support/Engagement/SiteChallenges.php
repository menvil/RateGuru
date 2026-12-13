<?php

namespace App\Support\Engagement;

use App\Actions\Engagement\OfferChallengesAction;
use App\Models\EngagementChallenge;
use App\Models\EngagementChallengeEntry;
use App\Models\User;
use App\Queries\Engagement\EngagementConditionQuery;
use App\Support\Translations\TranslatableField;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * A member's challenges on their journey (docs/architecture/engagement.md,
 * "Challenges"): those taking entries they are shown (OfferChallengesAction) —
 * to join, its rules to accept — and those they joined, still doing or done
 * lately: each with its name, description, prize and the prizes left, its
 * reward, its rules, its tasks with their progress in the member's days in it,
 * how long is left, and where their prize stands. All in the member's
 * language, the administrator's texts through Translation Center.
 */
final readonly class SiteChallenges
{
    /** How long a challenge a member did or ran out of time on stays on their journey. */
    public const int SHOWN_AFTER_DAYS = 14;

    public function __construct(
        private OfferChallengesAction $offers,
        private EngagementConditionQuery $conditions,
    ) {}

    /**
     * @return list<array{key: string, name: string, description: string|null, prize: string|null, prizesLeft: int|null, reward: string, rules: string|null, state: string, prizeState: string, days: int, timeLeft: string|null, tasks: list<array{text: string, counted: int, needed: int, done: bool}>}>
     */
    public function for(User $member, CarbonImmutable $now): array
    {
        $since = $now->subDays(self::SHOWN_AFTER_DAYS);
        // Those taking entries the member is shown, and those joined and no longer taking entries besides.
        $shown = collect($this->offers->handle($member, $now))->keyBy('challenge_id');
        $joined = EngagementChallengeEntry::query()->with('challenge')->where('user_id', $member->id)->whereNotNull('joined_at')
            ->whereNotIn('challenge_id', $shown->keys()->all())->orderByDesc('joined_at')->get();
        // A challenge done or out of time stays a while, whichever it is: then it leaves the journey.
        $entries = $shown->values()->concat($joined)->filter(fn (EngagementChallengeEntry $entry): bool => ! self::settledBefore($entry, $since))->values();
        // Each challenge's seats taken and prizes given out, in one read for all of them.
        $counts = $entries->isEmpty() ? collect() : EngagementChallenge::query()->whereKey($entries->pluck('challenge_id')->unique()->all())
            ->withCount(['entries as seated' => fn ($query) => $query->seated(), 'entries as claimed' => fn ($query) => $query->whereIn('prize', EngagementChallengeEntry::CLAIMED)])
            ->get()->keyBy('id');

        return $entries->map(fn (EngagementChallengeEntry $entry): ?array => $this->card(
            $member,
            $entry,
            $now,
            (int) $counts->get($entry->challenge_id)?->getAttribute('seated'),
            (int) $counts->get($entry->challenge_id)?->getAttribute('claimed'),
        ))->filter()->values()->all();
    }

    /** Whether an entry was done or ran out of time before a moment. */
    private static function settledBefore(EngagementChallengeEntry $entry, CarbonImmutable $since): bool
    {
        $settled = $entry->completed_at ?? $entry->expired_at;

        return $settled !== null && $settled->lt($since);
    }

    /** @return array<string, mixed>|null */
    private function card(User $member, EngagementChallengeEntry $entry, CarbonImmutable $now, int $seated, int $claimed): ?array
    {
        $challenge = $entry->challenge;

        try {
            $tasks = $challenge->parsedTasks();
        } catch (InvalidArgumentException) {
            return null;
        }

        $seats = $challenge->seats();
        $state = match (true) {
            $entry->completed_at !== null => 'done',
            // Out of time as soon as they are due, or once it is finished — before the settling run marks it.
            $entry->expired_at !== null, $entry->joined_at !== null && ($entry->due_at === null || $entry->due_at->lte($now) || ! $challenge->counts()) => 'out',
            $entry->joined_at !== null => 'doing',
            $seats === null || ($seated < $seats && $claimed < $challenge->prizes) => 'open',
            default => 'full',
        };
        $progress = $entry->joined_at !== null && $entry->due_at !== null
            ? $this->conditions->progress($member, $tasks, $now, [$entry->joined_at, $entry->due_at])
            : array_map(fn ($row): array => ['row' => $row, 'counted' => 0, 'met' => false], $tasks->rows);

        return [
            'key' => $challenge->key,
            'name' => TranslatableField::resolve($challenge->name_translations, $challenge->name),
            'description' => filled($challenge->description) ? TranslatableField::resolve($challenge->description_translations, (string) $challenge->description) : null,
            'prize' => $challenge->prizes > 0 && filled($challenge->prize) ? TranslatableField::resolve($challenge->prize_translations, (string) $challenge->prize) : null,
            // How many are left, while it matters to them: before they join, and while they are doing it.
            'prizesLeft' => $challenge->prizes > 0 && in_array($state, ['open', 'full', 'doing'], true) ? max(0, $challenge->prizes - $claimed) : null,
            'reward' => SiteQuests::reward($challenge->rewards),
            'rules' => filled($challenge->rules) ? TranslatableField::resolve($challenge->rules_translations, (string) $challenge->rules) : null,
            'state' => $state,
            'prizeState' => $entry->prize,
            'days' => $challenge->days,
            'timeLeft' => match ($state) {
                'doing' => EngagementDuration::until($entry->due_at, $now),
                'open' => $challenge->closes_at === null ? null : EngagementDuration::until($challenge->closes_at, $now),
                default => null,
            },
            'tasks' => QuestTasks::progress($progress, $state === 'done'),
        ];
    }
}
