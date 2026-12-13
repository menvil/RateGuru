<?php

namespace App\Actions\Engagement;

use App\Actions\Engagement\Concerns\LocksEngagementAdministrator;
use App\Actions\Engagement\Concerns\MakesEngagementRecords;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Models\EngagementQuest;
use App\Models\User;
use App\Support\Engagement\Conditions\ConditionRow;
use App\Support\Engagement\Conditions\EngagementCondition;
use App\Support\Engagement\QuestRewards;
use App\Support\Engagement\QuestTasks;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Makes, saves and duplicates quests from Engagement → Quests
 * (docs/admin/engagement.md, "Quests"), the administrator read again under
 * lock. A quest starts as a draft; once it is switched on, its kind, schedule,
 * audience, tasks and reward stay as members were offered them — its name and
 * status still change — and a copy in a new draft is how it changes.
 */
final class SaveEngagementQuestAction
{
    use LocksEngagementAdministrator;
    use MakesEngagementRecords;

    /** What an active or archived quest keeps. */
    private const array KEPT = ['kind', 'days', 'starts_on', 'ends_on', 'audience', 'tasks', 'rewards'];

    /** A new quest of a kind: a draft with one task of its period and an XP reward. */
    public function create(User $admin, string $kind): EngagementQuest
    {
        if (! array_key_exists($kind, EngagementQuest::KINDS)) {
            throw new InvalidArgumentException('A quest is daily, weekly, seasonal or personal.');
        }

        return DB::transaction(function () use ($admin, $kind): EngagementQuest {
            $this->lockAdministrator($admin);
            $today = CarbonImmutable::now()->utc();
            $season = $kind === EngagementQuest::SEASONAL ? [$today->format('Y-m-d'), $today->addDays(29)->format('Y-m-d')] : [null, null];
            $name = 'New '.strtolower(EngagementQuest::KINDS[$kind]).' quest';

            return self::madeWithFreeKey(EngagementQuest::class, $name, 'quest', fn (string $key): EngagementQuest => EngagementQuest::query()->create([
                'key' => $key,
                'kind' => $kind,
                'name' => $name,
                'status' => EngagementQuest::DRAFT,
                'days' => $kind === EngagementQuest::DAILY ? [0, 1, 2, 3, 4, 5, 6] : null,
                'starts_on' => $season[0],
                'ends_on' => $season[1],
                'tasks' => ['match' => EngagementCondition::ALL, 'rows' => [[
                    'signal' => 'game.completed', 'count' => 'count', 'op' => 'gte', 'value' => 1,
                    'period' => self::period($kind, $season[0], $season[1]) ?? ['type' => 'rolling', 'days' => 7],
                ]]],
                'rewards' => [['type' => QuestRewards::XP, 'xp' => 50]],
                'position' => (int) EngagementQuest::query()->max('position') + 1,
            ]));
        });
    }

    /**
     * @param  array{name: string, status: string, kind: string, days: list<int>|null, starts_on: string|null, ends_on: string|null, audience: array<string, mixed>|null, tasks: array<string, mixed>, rewards: list<array<string, mixed>>}  $values
     *
     * @throws CannotManageEngagementException
     */
    public function handle(User $admin, EngagementQuest $quest, array $values): EngagementQuest
    {
        return DB::transaction(function () use ($admin, $quest, $values): EngagementQuest {
            $this->lockAdministrator($admin);
            $current = EngagementQuest::query()->lockForUpdate()->find($quest->id) ?? throw CannotManageEngagementException::because('The quest is no longer there.');

            try {
                // The medal a quest gives already stays, whatever became of it since — an active quest can still be
                // renamed or archived, a draft saved or archived — but a quest switched on, from a draft or from archived,
                // must give one there is.
                $switchedOn = $current->status !== EngagementQuest::ACTIVE && $values['status'] === EngagementQuest::ACTIVE;
                $kept = $switchedOn ? [] : array_values(array_map(fn (array $reward): string => (string) ($reward['medal'] ?? ''), array_filter($current->rewards ?? [], fn (array $reward): bool => ($reward['type'] ?? null) === QuestRewards::MEDAL)));
                $checked = self::checked($values, $kept);
            } catch (InvalidArgumentException $exception) {
                throw CannotManageEngagementException::because($exception->getMessage());
            }

            if ($current->status !== EngagementQuest::DRAFT) {
                // Back to a draft it would be changed under members working on it.
                if ($checked['status'] === EngagementQuest::DRAFT) {
                    throw CannotManageEngagementException::because('A quest members were offered stays active or archived: duplicate it into a draft to change it.');
                }

                foreach (self::KEPT as $field) {
                    if (self::sorted(self::comparable($current, $field)) !== self::sorted($checked[$field])) {
                        throw CannotManageEngagementException::because('A quest members were offered keeps its kind, schedule, audience, tasks and reward: duplicate it into a draft to change them.');
                    }
                }
            }

            $current->fill($checked)->save();

            return $current;
        });
    }

    /** A copy of a quest in a new draft, to change what a quest members were offered keeps. */
    public function duplicate(User $admin, EngagementQuest $quest): EngagementQuest
    {
        return DB::transaction(function () use ($admin, $quest): EngagementQuest {
            $this->lockAdministrator($admin);
            $name = Str::limit($quest->name, 52, '').' (copy)';

            return self::madeWithFreeKey(EngagementQuest::class, $name, 'quest', fn (string $key): EngagementQuest => EngagementQuest::query()->create([
                ...$quest->only(['kind', 'days', 'starts_on', 'ends_on', 'audience', 'tasks', 'rewards']),
                'key' => $key,
                'name' => $name,
                'status' => EngagementQuest::DRAFT,
                'position' => (int) EngagementQuest::query()->max('position') + 1,
            ]));
        });
    }

    /**
     * The period a quest's tasks count by its kind: the day, the week, the season; null for a personal quest, whose
     * tasks each say their own.
     *
     * @return array<string, string>|null
     */
    public static function period(string $kind, ?string $from, ?string $to): ?array
    {
        return match ($kind) {
            EngagementQuest::DAILY => ['type' => 'today'],
            EngagementQuest::WEEKLY => ['type' => 'week'],
            EngagementQuest::SEASONAL => $from !== null && $to !== null ? ['type' => 'season', 'from' => $from, 'to' => $to] : null,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $keptMedals  the medal the quest gives already
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    private static function checked(array $values, array $keptMedals = []): array
    {
        $kind = (string) $values['kind'];
        $name = trim((string) $values['name']);

        if (! array_key_exists($kind, EngagementQuest::KINDS)) {
            throw new InvalidArgumentException('A quest is daily, weekly, seasonal or personal.');
        }

        if ($name === '' || mb_strlen($name) > 60) {
            throw new InvalidArgumentException('A name is 1 to 60 characters.');
        }

        if (! in_array($values['status'], EngagementQuest::STATUSES, true)) {
            throw new InvalidArgumentException('A quest is a draft, active or archived.');
        }

        $days = $kind === EngagementQuest::DAILY ? array_values(array_unique(array_map(intval(...), $values['days'] ?? []))) : null;

        if ($days !== null && ($days === [] || array_diff($days, range(0, 6)) !== [])) {
            throw new InvalidArgumentException('A daily quest is offered on one weekday at least.');
        }

        if ($days !== null) {
            sort($days);
        }

        [$from, $to] = $kind === EngagementQuest::SEASONAL ? [self::day($values['starts_on'] ?? null), self::day($values['ends_on'] ?? null)] : [null, null];

        if ($kind === EngagementQuest::SEASONAL && ($from === null || $to === null || $from > $to)) {
            throw new InvalidArgumentException('A season runs from one day to the same or a later one.');
        }

        $period = self::period($kind, $from, $to);
        $tasks = EngagementCondition::fromArray(is_array($values['tasks'] ?? null) ? $values['tasks'] : []);

        foreach ($tasks->rows as $row) {
            if ($row->not || ! QuestTasks::allows($row->signal)) {
                throw new InvalidArgumentException('A task is something a member is asked to do: '.$row->signal->label().' cannot be one.');
            }

            // Done by doing something: at least once, never "at most" or none, which a member meets by doing nothing.
            if ($row->op !== 'gte' || $row->value < 1) {
                throw new InvalidArgumentException('A task asks for at least one of something: '.$row->signal->label().' at least 1 or more.');
            }
        }

        $rows = array_map(fn (ConditionRow $row): array => $period === null ? $row->toArray() : [...$row->toArray(), 'period' => $period], $tasks->rows);
        $audience = $kind === EngagementQuest::PERSONAL && is_array($values['audience'] ?? null) ? EngagementCondition::fromArray($values['audience']) : null;

        return [
            'name' => $name,
            'status' => $values['status'],
            'kind' => $kind,
            'days' => $days,
            'starts_on' => $from,
            'ends_on' => $to,
            'audience' => $audience?->toArray(),
            'tasks' => (new EngagementCondition(EngagementCondition::ALL, array_map(ConditionRow::fromArray(...), $rows)))->toArray(),
            'rewards' => QuestRewards::checked(is_array($values['rewards'] ?? null) ? $values['rewards'] : [], $keptMedals),
        ];
    }

    /** A field as checked() gives it, from the quest as stored. */
    private static function comparable(EngagementQuest $quest, string $field): mixed
    {
        return match ($field) {
            'starts_on', 'ends_on' => $quest->{$field}?->format('Y-m-d'),
            default => $quest->{$field},
        };
    }

    /** A value with every map's keys in order: jsonb keeps its own order of an object's keys. */
    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::sorted(...), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
