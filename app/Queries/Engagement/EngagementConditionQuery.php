<?php

namespace App\Queries\Engagement;

use App\Enums\EngagementCount;
use App\Enums\EngagementFilter;
use App\Models\EngagementFact;
use App\Models\User;
use App\Support\Engagement\Conditions\ConditionPeriod;
use App\Support\Engagement\Conditions\ConditionRow;
use App\Support\Engagement\Conditions\EngagementCondition;
use App\Support\Engagement\EngagementDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use LogicException;

/**
 * Checks a member's facts against a condition (docs/architecture/engagement.md,
 * "Conditions"): each row's signal read from the member's facts over the row's
 * days — their own days — narrowed by its details in the database, and counted
 * the row's way. A condition is met when all its rows are, or any one, as it
 * says, and none of its rows of what must not be true is. Each row's count is
 * also its progress towards its threshold.
 */
final class EngagementConditionQuery
{
    /**
     * What a row of one play counts where the member has no play of its kind: no count, but judged — nothing of it
     * happened, so no comparison meets it and a row of what must not be true is not met either.
     */
    public const int NO_PLAY = -1;

    /**
     * Each row with what it counts now and whether it is met: null where it cannot be judged yet — accuracy on too
     * few facts — and none for a row of one play with no play. A challenge's tasks are given the moments the member
     * joined it and is due.
     *
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}|null  $joined
     * @return list<array{row: ConditionRow, counted: int|null, met: bool}>
     */
    public function progress(User $user, EngagementCondition $condition, CarbonImmutable $now, ?array $joined = null): array
    {
        $today = EngagementDay::forUser($user, $now);
        $signedUp = $user->created_at === null ? null : EngagementDay::forUser($user, CarbonImmutable::instance($user->created_at));

        return array_map(function (ConditionRow $row) use ($user, $today, $signedUp, $joined): array {
            $counted = $this->count((int) $user->id, $row, $today, $signedUp, $joined);

            return ['row' => $row, 'counted' => $counted === self::NO_PLAY ? 0 : $counted, 'met' => self::meets($row, $counted)];
        }, $condition->rows);
    }

    /** Whether what a row counted meets it: never where it cannot be judged yet, nor where there was no play. */
    public static function meets(ConditionRow $row, ?int $counted): bool
    {
        return $counted !== null && $counted !== self::NO_PLAY && $row->meets($counted);
    }

    /**
     * Whether the condition is met: all its rows of what must be true, or any one, as it says — read no further than
     * that decides — and none of its rows of what must not be. A row of what must not be true that cannot be judged
     * yet holds the condition back: it may still turn out true. One of one play with no play is judged: not met. A
     * challenge's tasks are given the moments the member joined it and is due.
     *
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}|null  $joined
     */
    public function met(User $user, EngagementCondition $condition, CarbonImmutable $now, ?array $joined = null): bool
    {
        $today = EngagementDay::forUser($user, $now);
        $signedUp = $user->created_at === null ? null : EngagementDay::forUser($user, CarbonImmutable::instance($user->created_at));
        $judge = fn (ConditionRow $row): ?int => $this->count((int) $user->id, $row, $today, $signedUp, $joined);
        $any = false;

        foreach ($condition->rows as $row) {
            if ($row->not) {
                continue;
            }

            $counted = $judge($row);
            $met = self::meets($row, $counted);

            if ($condition->match === EngagementCondition::ALL && ! $met) {
                return false;
            }

            if ($condition->match === EngagementCondition::ANY && $met) {
                $any = true;

                break;
            }
        }

        if ($condition->match === EngagementCondition::ANY && ! $any) {
            return false;
        }

        foreach ($condition->rows as $row) {
            if ($row->not) {
                $counted = $judge($row);

                if ($counted === null || self::meets($row, $counted)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * What a row counts for a member now; null where it cannot be judged yet. A row of the member's days in a
     * challenge counts what they did from the moment they joined it to the moment they are due — never earlier the
     * day they joined — and nothing where those moments are not given.
     *
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}|null  $joined
     */
    public function count(int $userId, ConditionRow $row, string $today, ?string $signedUp, ?array $joined = null): ?int
    {
        $inChallenge = $row->period->type === ConditionPeriod::JOINED;
        [$from, $to] = $inChallenge ? [null, null] : $row->period->days($today, $signedUp);
        $query = EngagementFact::query()
            ->where('user_id', $userId)
            ->where('signal', $row->signal->value)
            ->when($from !== null, fn ($query) => $query->where('local_day', '>=', $from))
            ->when($to !== null, fn ($query) => $query->where('local_day', '<=', $to))
            ->when($inChallenge, fn ($query) => $joined === null ? $query->whereIn('id', []) : $query->whereBetween('occurred_at', [$joined[0]->utc(), $joined[1]->utc()]));

        foreach (self::filtersInDatabase($row) as $key => $value) {
            $query->where('filters->'.$key, $value);
        }

        if (! self::countedInDatabase($row)) {
            return self::fromFacts($row, $query->get(['local_day', 'subject', 'value', 'filters']));
        }

        return match ($row->count) {
            EngagementCount::Count => $query->count(),
            EngagementCount::First => $query->exists() ? 1 : 0,
            EngagementCount::DistinctDays => $query->distinct()->count('local_day'),
            EngagementCount::Sum => (int) $query->sum('value'),
            EngagementCount::Best => (int) ($query->max('value') ?? 0),
            default => throw new LogicException("[{$row->count->value}] is not counted in the database."),
        };
    }

    /**
     * Whether a row is counted in the database, one figure all that is wanted — how many, whether any, on how many
     * days, the sum or the best of the values — rather than from the facts themselves. The preview, counting every
     * member at once (EngagementConditionPreviewQuery), goes by the same.
     */
    public static function countedInDatabase(ConditionRow $row): bool
    {
        return ! $row->perPlay && in_array($row->count, [EngagementCount::Count, EngagementCount::First, EngagementCount::DistinctDays, EngagementCount::Sum, EngagementCount::Best], true);
    }

    /**
     * The details a row is narrowed by in the database: all of them — or, counted within one play at a time, only its
     * game, so a play of the row's kind whose facts none came out as the row asks is still a play, counting none ("a
     * game with no wrong answer"). The preview narrows by the same.
     *
     * @return array<string, string>
     */
    public static function filtersInDatabase(ConditionRow $row): array
    {
        return $row->perPlay ? array_intersect_key($row->filters, [EngagementFilter::Game->value => true]) : $row->filters;
    }

    /**
     * What a row counts from one member's facts of its signal over its days, narrowed by its details: null where it
     * cannot be judged yet — accuracy on too few facts — and NO_PLAY within one play where there is no play of its
     * kind.
     *
     * @param  Collection<int, EngagementFact>  $facts  narrowed as filtersInDatabase() says
     */
    public static function fromFacts(ConditionRow $row, Collection $facts): ?int
    {
        if (! $row->perPlay) {
            return self::counted($row, $facts);
        }

        // Within one play at a time: the play that decides the row counts — the most for "at least", the fewest for
        // "at most", one that matches for "exactly" — each counting its facts of the row's details. A play with facts of
        // all of them but the outcome — crowd rounds, for "no wrong crowd round" — counts none where none came out so.
        $plays = $facts
            ->groupBy(fn (EngagementFact $fact): string => preg_match('/\A((?:attempt|duel):\d+)/', $fact->subject, $match) === 1 ? $match[1] : $fact->subject)
            ->filter(fn (Collection $play): bool => $play->contains(fn (EngagementFact $fact): bool => self::narrowed($row, $fact, except: EngagementFilter::Outcome->value)));

        if ($plays->isEmpty()) {
            return self::NO_PLAY;
        }

        $counts = $plays
            ->map(fn (Collection $play): ?int => self::counted($row, $play->filter(fn (EngagementFact $fact): bool => self::narrowed($row, $fact))->values()))
            ->filter(fn (?int $count): bool => $count !== null)
            ->values();

        // Plays, every one's share on too few facts yet: it cannot be judged.
        if ($counts->isEmpty()) {
            return null;
        }

        return match ($row->op) {
            'lte' => (int) $counts->min(),
            'eq' => $counts->contains($row->value) ? $row->value : (int) $counts->max(),
            default => (int) $counts->max(),
        };
    }

    /** Whether a fact carries every detail the row is narrowed by, but the one left out. */
    private static function narrowed(ConditionRow $row, EngagementFact $fact, ?string $except = null): bool
    {
        foreach ($row->filters as $key => $value) {
            if ($key !== $except && (string) ($fact->filters[$key] ?? '') !== $value) {
                return false;
            }
        }

        return true;
    }

    /** @param  Collection<int, EngagementFact>  $facts */
    private static function counted(ConditionRow $row, Collection $facts): ?int
    {
        return match ($row->count) {
            EngagementCount::Count => $facts->count(),
            EngagementCount::First => $facts->isNotEmpty() ? 1 : 0,
            EngagementCount::DistinctDays => $facts->pluck('local_day')->unique()->count(),
            EngagementCount::DistinctPosts => self::distinct($facts->map(fn (EngagementFact $fact): ?string => preg_match('/\Apost:(\d+)/', $fact->subject, $match) === 1 ? $match[1] : null)),
            EngagementCount::DistinctGames => self::distinct($facts->map(fn (EngagementFact $fact): ?string => $fact->filters['game'] ?? null)),
            EngagementCount::DistinctCategories => self::distinct($facts->map(fn (EngagementFact $fact): ?string => $fact->filters['category'] ?? null)),
            EngagementCount::Streak => self::longestRun($facts->pluck('local_day')->unique()->sort()->values()->all()),
            EngagementCount::Sum => (int) $facts->sum(fn (EngagementFact $fact): int => (int) $fact->value),
            EngagementCount::Best => (int) ($facts->max(fn (EngagementFact $fact): int => (int) $fact->value) ?? 0),
            EngagementCount::Accuracy => self::accuracy($row, $facts),
        };
    }

    /**
     * The share of the facts with an outcome that came out right, as a whole percentage; null on fewer facts than
     * the row judges by.
     *
     * @param  Collection<int, EngagementFact>  $facts
     */
    private static function accuracy(ConditionRow $row, Collection $facts): ?int
    {
        $judged = $facts->filter(fn (EngagementFact $fact): bool => isset($fact->filters['outcome']));

        if ($judged->count() < (int) $row->sample) {
            return null;
        }

        $right = $judged->filter(fn (EngagementFact $fact): bool => $fact->filters['outcome'] === 'right')->count();

        // At least one fact judged: the sample is one at least.
        return (int) floor($right * 100 / $judged->count());
    }

    /**
     * How many different values there are, none counted for a fact without one — "0" a value like any other.
     *
     * @param  Collection<int, mixed>  $values
     */
    private static function distinct(Collection $values): int
    {
        return $values->filter(fn (mixed $value): bool => $value !== null && $value !== '')->unique()->count();
    }

    /** @param  list<string>  $days  sorted Y-m-d days, each once */
    private static function longestRun(array $days): int
    {
        $longest = 0;
        $run = 0;
        $previous = null;

        foreach ($days as $day) {
            $date = CarbonImmutable::parse($day, 'UTC');
            $run = $previous !== null && $previous->addDay()->equalTo($date) ? $run + 1 : 1;
            $longest = max($longest, $run);
            $previous = $date;
        }

        return $longest;
    }
}
