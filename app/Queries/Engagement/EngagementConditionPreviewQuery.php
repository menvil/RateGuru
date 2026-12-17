<?php

namespace App\Queries\Engagement;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Enums\EngagementCount;
use App\Enums\UserRole;
use App\Models\EngagementFact;
use App\Models\User;
use App\Support\Engagement\Conditions\ConditionPeriod;
use App\Support\Engagement\Conditions\ConditionRow;
use App\Support\Engagement\Conditions\EngagementCondition;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * What the condition editor shows beside a condition (docs/admin/engagement.md,
 * "Condition editor"): about how many members meet it now, and how a row's
 * values spread among the members who have any, to choose a threshold by.
 *
 * An estimate, as the editor says: every member's days are read as UTC days —
 * one member's "today" or "this week" may be a day off — and the first days
 * after signing up from the UTC day of the sign-up. A row is counted in the
 * database where the engine counts it there (EngagementConditionQuery::
 * countedInDatabase(): a COUNT, SUM or MAX grouped by member, without hydrating
 * a fact); otherwise from the facts, a few hundred members at a time, as the
 * engine counts them for one. What a row counts for each member is held for a
 * minute whatever its threshold, so stepping a threshold compares in memory
 * rather than reading the facts again; the members are read once a request.
 */
final class EngagementConditionPreviewQuery implements RawSqlPersistenceBoundary
{
    /** How long what a row counts is held, in seconds. */
    private const int HELD_FOR = 60;

    /** How many members' facts are read at a time where a row is counted from the facts. */
    private const int MEMBERS_AT_A_TIME = 200;

    /** The lower bound of each step of a histogram of counts: 1, 2–4, 5–9 … 10,000 and more. */
    private const array STEPS = [1, 2, 5, 10, 25, 50, 100, 250, 500, 1000, 2500, 5000, 10000];

    /** @var array<int, string|null>|null each member's UTC day of signing up, by id: read once a request */
    private ?array $members = null;

    /** @var array<string, array<int, int|null>> what each row counted, by its cache key: read once a request */
    private array $counted = [];

    /** The members a preview counts among: members, not deleted. */
    public function members(): int
    {
        return count($this->memberDays());
    }

    /** About how many members meet the condition now. */
    public function matching(EngagementCondition $condition, CarbonImmutable $now): int
    {
        $today = $now->utc()->format('Y-m-d');
        $members = $this->memberDays();
        $met = null;
        $blocked = [];

        foreach ($condition->rows as $row) {
            $values = $this->values($row, $today);

            if ($row->not) {
                // One that cannot be judged yet holds a member back, as it does when a medal is given.
                $blocked += $this->meeting($row, $values, $members, judgedOnly: false);

                continue;
            }

            $meeting = $this->meeting($row, $values, $members, judgedOnly: true);
            $met = match (true) {
                $met === null => $meeting,
                $condition->match === EngagementCondition::ALL => array_intersect_key($met, $meeting),
                default => $met + $meeting,
            };
        }

        return count(array_diff_key($met ?? [], $blocked));
    }

    /**
     * How a row's values spread among the members who have any: a step of values each, with how many members are in
     * it — none for whether there is one at all, steps of ten points for a share.
     *
     * @return list<array{label: string, from: int, to: int|null, members: int}>
     */
    public function histogram(ConditionRow $row, CarbonImmutable $now): array
    {
        if ($row->count === EngagementCount::First) {
            return [];
        }

        $share = $row->count === EngagementCount::Accuracy;
        // The members only, as who matches is counted among.
        $values = array_filter(
            array_intersect_key($this->values($row, $now->utc()->format('Y-m-d')), $this->memberDays()),
            fn (?int $value): bool => $value !== null && $value !== EngagementConditionQuery::NO_PLAY && ($value > 0 || $share),
        );

        if ($values === []) {
            return [];
        }

        $steps = $share ? range(0, 90, 10) : self::STEPS;
        $highest = max($values);
        $histogram = [];

        foreach ($steps as $index => $from) {
            if ($from > $highest) {
                break;
            }

            $next = $steps[$index + 1] ?? null;
            $to = $share ? ($next === null ? 100 : $next - 1) : ($next === null ? null : $next - 1);
            $histogram[] = [
                'label' => self::label($from, $to, $share),
                'from' => $from,
                'to' => $to,
                'members' => count(array_filter($values, fn (int $value): bool => $value >= $from && ($to === null || $value <= $to))),
            ];
        }

        return $histogram;
    }

    /**
     * What the row counts for each member with a fact of its signal over its days: null where it cannot be judged, and
     * NO_PLAY within one play where they have no play of its kind.
     * Held whatever the row's threshold and comparison, which decide nothing here — but within one play, where they
     * choose the play that counts.
     *
     * @return array<int, int|null>
     */
    private function values(ConditionRow $row, string $today): array
    {
        $what = $row->toArray();

        if (! $row->perPlay) {
            unset($what['op'], $what['value'], $what['not']);
        }

        $key = self::key($what, $today);

        return $this->counted[$key] ??= Cache::remember($key, self::HELD_FOR, fn (): array => $this->read($row, $today));
    }

    /** @return array<int, int|null> */
    private function read(ConditionRow $row, string $today): array
    {
        $signup = $row->period->type === 'signup';
        // A challenge's task is counted over all time: whose days in a challenge it reads is not known before they join.
        [$from, $to] = $signup || $row->period->type === ConditionPeriod::JOINED ? [null, null] : $row->period->days($today, null);
        $query = fn (): Builder => EngagementFact::query()
            ->whereNotNull('user_id')
            ->where('signal', $row->signal->value)
            ->when($from !== null, fn (Builder $query) => $query->where('local_day', '>=', $from))
            ->when($to !== null, fn (Builder $query) => $query->where('local_day', '<=', $to))
            ->where(function (Builder $query) use ($row): void {
                foreach (EngagementConditionQuery::filtersInDatabase($row) as $key => $value) {
                    $query->where('filters->'.$key, $value);
                }
            });

        $grouped = ! $signup && EngagementConditionQuery::countedInDatabase($row) ? match ($row->count) {
            EngagementCount::Count, EngagementCount::First => $query()->selectRaw('COUNT(*) AS counted'),
            EngagementCount::DistinctDays => $query()->selectRaw('COUNT(DISTINCT local_day) AS counted'),
            EngagementCount::Sum => $query()->selectRaw('SUM(value) AS counted'),
            EngagementCount::Best => $query()->selectRaw('MAX(value) AS counted'),
            default => null,
        } : null;

        if ($grouped !== null) {
            return $grouped
                ->addSelect('user_id')
                ->groupBy('user_id')
                ->get()
                ->mapWithKeys(fn (EngagementFact $fact): array => [(int) $fact->user_id => $row->count === EngagementCount::First ? 1 : (int) $fact->getAttribute('counted')])
                ->all();
        }

        $members = $this->memberDays();
        $values = [];

        foreach (array_chunk($query()->distinct()->pluck('user_id')->map(fn (mixed $id): int => (int) $id)->all(), self::MEMBERS_AT_A_TIME) as $batch) {
            $facts = $query()->whereIn('user_id', $batch)->get(['user_id', 'local_day', 'subject', 'value', 'filters'])->groupBy('user_id');

            foreach ($facts as $userId => $own) {
                if ($signup) {
                    [$first, $last] = $row->period->days($today, $members[(int) $userId] ?? null);
                    $own = $own->filter(fn (EngagementFact $fact): bool => $fact->local_day >= $first && $fact->local_day <= $last)->values();
                }

                $values[(int) $userId] = EngagementConditionQuery::fromFacts($row, $own);
            }
        }

        return $values;
    }

    /**
     * The members a row is true of, by id: those whose value meets it — and, where none meets it too, every member
     * with none. With `judgedOnly` false, a member it cannot be judged for yet counts as one it is true of.
     *
     * @param  array<int, int|null>  $values
     * @param  array<int, string|null>  $members
     * @return array<int, true>
     */
    private function meeting(ConditionRow $row, array $values, array $members, bool $judgedOnly): array
    {
        // A member with no fact counts none — or, within one play, has no play, which no comparison meets.
        $none = match (true) {
            $row->perPlay => EngagementConditionQuery::NO_PLAY,
            $row->count === EngagementCount::Accuracy => null,
            default => 0,
        };
        // No value: cannot be judged yet, held back where judgedOnly says so.
        $true = fn (?int $value): bool => $value === null ? ! $judgedOnly : EngagementConditionQuery::meets($row, $value);
        $meeting = [];

        foreach (array_keys($members) as $id) {
            if ($true(array_key_exists($id, $values) ? $values[$id] : $none)) {
                $meeting[$id] = true;
            }
        }

        return $meeting;
    }

    /** @return array<int, string|null> each member's UTC day of signing up, by id: members, not deleted */
    private function memberDays(): array
    {
        return $this->members ??= User::query()->where('role', UserRole::User->value)->whereNull('anonymized_at')->pluck('created_at', 'id')
            ->map(fn (mixed $at): ?string => $at === null ? null : CarbonImmutable::parse($at)->utc()->format('Y-m-d'))
            ->all();
    }

    private static function label(int $from, ?int $to, bool $share): string
    {
        if ($share) {
            return $from.'–'.$to.'%';
        }

        return match (true) {
            $to === null => number_format($from).'+',
            $to === $from => number_format($from),
            default => number_format($from).'–'.number_format($to),
        };
    }

    /** @param  array<string, mixed>  $what */
    private static function key(array $what, string $today): string
    {
        return 'engagement.preview.values.'.md5(json_encode([$what, $today], JSON_THROW_ON_ERROR));
    }
}
