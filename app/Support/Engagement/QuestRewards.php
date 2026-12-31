<?php

namespace App\Support\Engagement;

use App\Models\EngagementMedal;
use App\Support\Locale\LocalNumber;
use App\Support\Translations\TranslatableField;
use InvalidArgumentException;

/**
 * A quest's reward (docs/architecture/engagement.md, "Quests"): XP, a medal,
 * streak freezes — each kind once, one at least — as stored, checked, and in
 * words.
 */
final class QuestRewards
{
    public const string XP = 'xp';

    public const string MEDAL = 'medal';

    public const string FREEZES = 'freezes';

    /** Each kind, as the quest editor names it. */
    public const array KINDS = [self::XP => 'XP', self::MEDAL => 'A medal', self::FREEZES => 'Streak freezes'];

    public const int MOST_XP = 1000;

    public const int MOST_FREEZES = 3;

    /**
     * A reward as stored, checked: each kind once, XP 5 to MOST_XP, a medal by its key — one given once or each week
     * or month, not one in tiers — and 1 to MOST_FREEZES freezes.
     *
     * @param  array<mixed>  $given
     * @param  list<string>  $keptMedals  the keys of the medals the reward gives already: kept as they are, whatever they became since
     * @return list<array{type: string, xp?: int, medal?: string, count?: int}>
     *
     * @throws InvalidArgumentException
     */
    public static function checked(array $given, array $keptMedals = []): array
    {
        $rewards = [];
        $seen = [];

        foreach ($given as $reward) {
            $type = is_array($reward) && is_string($reward['type'] ?? null) ? $reward['type'] : '';

            if (! array_key_exists($type, self::KINDS) || isset($seen[$type])) {
                throw new InvalidArgumentException('A reward is XP, a medal or streak freezes, each kind once.');
            }

            $seen[$type] = true;
            $rewards[] = match ($type) {
                self::XP => ['type' => $type, 'xp' => self::within($reward['xp'] ?? null, 5, self::MOST_XP, 'XP is 5 to '.number_format(self::MOST_XP).'.')],
                self::MEDAL => ['type' => $type, 'medal' => self::medal($reward['medal'] ?? null, $keptMedals)],
                default => ['type' => $type, 'count' => self::within($reward['count'] ?? null, 1, self::MOST_FREEZES, 'Freezes are 1 to '.self::MOST_FREEZES.'.')],
            };
        }

        if ($rewards === []) {
            throw new InvalidArgumentException('A quest gives a reward: add one.');
        }

        return $rewards;
    }

    /**
     * The keys of the medals a reward gives.
     *
     * @param  array<int, mixed>  $rewards
     * @return list<string>
     */
    public static function medalKeys(array $rewards): array
    {
        return array_values(array_map(fn (array $reward): string => (string) ($reward['medal'] ?? ''), array_filter($rewards, fn (mixed $reward): bool => is_array($reward) && ($reward['type'] ?? null) === self::MEDAL)));
    }

    /**
     * A quest's or a challenge's reward as a member reads it, in their language: "+50 XP · Streak freezes: 1 · Medal:
     * Voter". A medal switched off or hidden since is left unsaid.
     *
     * @param  array<int, mixed>  $rewards
     * @param  array<string, string>|null  $medalNames  the medals' names, read for many rewards at once (medalNamesFor()); read for these alone when null
     */
    public static function forMember(array $rewards, ?array $medalNames = null): string
    {
        $medalNames ??= self::medalNamesFor([$rewards]);

        return collect($rewards)->map(fn (mixed $reward): string => ! is_array($reward) ? '' : match ($reward['type'] ?? null) {
            self::XP => __('engagement.journey.quest_reward_xp', ['xp' => LocalNumber::format((int) ($reward['xp'] ?? 0))]),
            self::FREEZES => __('engagement.journey.quest_reward_freezes', ['count' => LocalNumber::format((int) ($reward['count'] ?? 0))]),
            self::MEDAL => isset($medalNames[(string) ($reward['medal'] ?? '')]) ? __('engagement.journey.quest_reward_medal', ['name' => $medalNames[(string) $reward['medal']]]) : '',
            default => '',
        })->filter()->implode(' · ');
    }

    /**
     * The names, in the member's language, of the medals some rewards give that are said: switched on and not hidden.
     *
     * @param  iterable<array<int, mixed>>  $rewardLists
     * @return array<string, string> by key
     */
    public static function medalNamesFor(iterable $rewardLists): array
    {
        // Every key but none — "0" is a key as good as any.
        $keys = collect($rewardLists)->flatMap(fn (array $rewards): array => self::medalKeys($rewards))->reject(fn (string $key): bool => $key === '')->unique()->values()->all();

        return $keys === [] ? [] : EngagementMedal::query()->whereIn('key', $keys)->active()->where('hidden', false)->get()
            ->mapWithKeys(fn (EngagementMedal $medal): array => [$medal->key => TranslatableField::resolve($medal->name_translations, $medal->name)])->all();
    }

    /**
     * The XP a reward gives: none without XP in it.
     *
     * @param  list<array<string, mixed>>  $rewards  as stored (checked())
     */
    public static function xp(array $rewards): int
    {
        foreach ($rewards as $reward) {
            if (($reward['type'] ?? null) === self::XP) {
                return (int) ($reward['xp'] ?? 0);
            }
        }

        return 0;
    }

    /**
     * A reward in the admin's words: "+50 XP · Voter medal · 1 streak freeze".
     *
     * @param  list<array<string, mixed>>  $rewards  as stored (checked())
     */
    public static function describe(array $rewards): string
    {
        $medals = EngagementMedal::query()->whereIn('key', array_column($rewards, 'medal'))->pluck('name', 'key');

        return collect($rewards)->map(fn (array $reward): string => match ($reward['type'] ?? null) {
            self::XP => '+'.number_format((int) ($reward['xp'] ?? 0)).' XP',
            self::MEDAL => ($medals[$reward['medal'] ?? ''] ?? 'A medal no longer there').' medal',
            self::FREEZES => ((int) ($reward['count'] ?? 0)).((int) ($reward['count'] ?? 0) === 1 ? ' streak freeze' : ' streak freezes'),
            default => '',
        })->filter()->implode(' · ');
    }

    private static function within(mixed $value, int $least, int $most, string $message): int
    {
        if (! is_numeric($value) || (int) $value != $value || (int) $value < $least || (int) $value > $most) {
            throw new InvalidArgumentException($message);
        }

        return (int) $value;
    }

    /** @param  list<string>  $kept  the medal the quest gives already: kept as it is, whatever it became since */
    private static function medal(mixed $key, array $kept): string
    {
        if (is_string($key) && in_array($key, $kept, true)) {
            return $key;
        }

        // Held while what names it is saved: its key cannot change under the reward, as its editor changes it only while
        // nothing names it.
        $medal = is_string($key) ? EngagementMedal::query()->where('key', $key)->sharedLock()->first() : null;

        // One members can see and earn: switched on, not hidden — a quest's reward is said on the journey.
        if ($medal === null || $medal->status !== EngagementMedal::ACTIVE || $medal->hidden) {
            throw new InvalidArgumentException('Choose a medal that is switched on and not hidden.');
        }

        if ($medal->type === EngagementMedal::TIERS) {
            throw new InvalidArgumentException('A medal in tiers climbs by its own condition: choose one given once, or each week or month.');
        }

        return $medal->key;
    }
}
