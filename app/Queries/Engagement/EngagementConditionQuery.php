<?php

namespace App\Queries\Engagement;

use App\Enums\EngagementCount;
use App\Models\EngagementFact;
use App\Models\User;
use App\Support\Engagement\Conditions\ConditionRow;
use App\Support\Engagement\Conditions\EngagementCondition;
use App\Support\Engagement\EngagementDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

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
     * Each row with what it counts now and whether it is met: null where it cannot be judged yet — accuracy on too
     * few facts.
     *
     * @return list<array{row: ConditionRow, counted: int|null, met: bool}>
     */
    public function progress(User $user, EngagementCondition $condition, CarbonImmutable $now): array
    {
        $today = EngagementDay::forUser($user, $now);
        $signedUp = $user->created_at === null ? null : EngagementDay::forUser($user, CarbonImmutable::instance($user->created_at));

        return array_map(function (ConditionRow $row) use ($user, $today, $signedUp): array {
            $counted = $this->count((int) $user->id, $row, $today, $signedUp);

            return ['row' => $row, 'counted' => $counted, 'met' => $counted !== null && $row->meets($counted)];
        }, $condition->rows);
    }

    public function met(User $user, EngagementCondition $condition, CarbonImmutable $now): bool
    {
        $progress = $this->progress($user, $condition, $now);
        $positive = array_values(array_filter($progress, fn (array $row): bool => ! $row['row']->not));
        $negative = array_values(array_filter($progress, fn (array $row): bool => $row['row']->not));
        $met = fn (array $row): bool => $row['met'];

        $positiveMet = $condition->match === EngagementCondition::ALL
            ? count(array_filter($positive, $met)) === count($positive)
            : array_filter($positive, $met) !== [];

        return $positiveMet && array_filter($negative, $met) === [];
    }

    /** What a row counts for a member now; null where it cannot be judged yet. */
    public function count(int $userId, ConditionRow $row, string $today, ?string $signedUp): ?int
    {
        [$from, $to] = $row->period->days($today, $signedUp);
        $query = EngagementFact::query()
            ->where('user_id', $userId)
            ->where('signal', $row->signal->value)
            ->when($from !== null, fn ($query) => $query->where('local_day', '>=', $from))
            ->when($to !== null, fn ($query) => $query->where('local_day', '<=', $to));

        foreach ($row->filters as $key => $value) {
            $query->where('filters->'.$key, $value);
        }

        $facts = $query->get(['local_day', 'subject', 'value', 'filters']);

        if (! $row->perPlay) {
            return self::counted($row, $facts);
        }

        // Within one play at a time: the best play counts.
        $plays = $facts->groupBy(fn (EngagementFact $fact): string => preg_match('/\A((?:attempt|duel):\d+)/', $fact->subject, $match) === 1 ? $match[1] : $fact->subject);
        $counts = $plays->map(fn (Collection $play): ?int => self::counted($row, $play))->filter(fn (?int $count): bool => $count !== null);

        return $counts->isEmpty() ? ($row->count === EngagementCount::Accuracy ? null : 0) : (int) $counts->max();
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

        return $judged->isEmpty() ? null : (int) floor($right * 100 / $judged->count());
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
