<?php

namespace App\Support\Engagement\Conditions;

use App\Enums\EngagementCount;
use App\Enums\EngagementSignalStatus;
use InvalidArgumentException;

/**
 * A condition Engagement checks a member's facts against
 * (docs/architecture/engagement.md, "Conditions"): rows, each a signal counted
 * one way against a threshold over a period, matched all together or any one
 * of them, and rows of what must not be true besides. Medals, quests,
 * challenges and leaderboards keep theirs as this one JSON shape.
 *
 *     {"match": "all", "rows": [{"signal": "comment.kept", "count": "count", "op": "gte", "value": 25,
 *       "period": {"type": "all"}, "filters": {"category": "3"}}]}
 */
final readonly class EngagementCondition
{
    public const string ALL = 'all';

    public const string ANY = 'any';

    /** At most this many rows: a condition an administrator can read at a glance. */
    public const int MOST_ROWS = 10;

    /** @param  list<ConditionRow>  $rows */
    public function __construct(public string $match, public array $rows)
    {
        if (! in_array($match, [self::ALL, self::ANY], true)) {
            throw new InvalidArgumentException('A condition matches all of its rows or any one of them.');
        }

        if ($rows === [] || count($rows) > self::MOST_ROWS) {
            throw new InvalidArgumentException('A condition has 1 to '.self::MOST_ROWS.' rows.');
        }

        if (array_filter($rows, fn (ConditionRow $row): bool => ! $row->not) === []) {
            throw new InvalidArgumentException('A condition needs a row of what must be true, not only of what must not.');
        }
    }

    /**
     * A condition as stored, checked against what each signal can be counted and filtered by — a row counting the
     * member's days in a challenge refused unless it is a challenge's.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, bool $joined = false): self
    {
        $rows = $data['rows'] ?? null;

        if (! is_array($rows)) {
            throw new InvalidArgumentException('A condition has rows.');
        }

        return new self(
            is_string($data['match'] ?? null) ? $data['match'] : self::ALL,
            array_values(array_map(fn (mixed $row): ConditionRow => ConditionRow::fromArray(is_array($row) ? $row : [], $joined), $rows)),
        );
    }

    /** Whether it reads a signal the site does not record yet: it can be saved, and counts nothing until the site does. */
    public function readsUnrecorded(): bool
    {
        foreach ($this->rows as $row) {
            if ($row->signal->status() !== EngagementSignalStatus::Recorded) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a member with no fact of its signals meets it: every row of what must be true — or one, of any — met by
     * nothing counted, as "at most 1 vote" is. A share is judged on facts only, and a row of one play needs a play.
     */
    public function metWithoutFacts(): bool
    {
        $nothing = fn (ConditionRow $row): bool => ! $row->perPlay && $row->count !== EngagementCount::Accuracy && $row->meets(0);
        $positive = array_values(array_filter($this->rows, fn (ConditionRow $row): bool => ! $row->not));

        return $this->match === self::ANY
            ? array_filter($positive, $nothing) !== []
            : $positive !== [] && array_filter($positive, $nothing) === $positive;
    }

    /** @return array{match: string, rows: list<array<string, mixed>>} */
    public function toArray(): array
    {
        return ['match' => $this->match, 'rows' => array_map(fn (ConditionRow $row): array => $row->toArray(), $this->rows)];
    }

    /**
     * The condition in words: "At least 25 comments kept after moderation, all time, and …".
     *
     * @param  string|null  $tiers  the words for the first row's threshold where tiers set it: "each tier's threshold"
     */
    public function describe(?string $tiers = null): string
    {
        $positive = array_values(array_filter($this->rows, fn (ConditionRow $row): bool => ! $row->not));
        $negative = array_values(array_filter($this->rows, fn (ConditionRow $row): bool => $row->not));
        $joined = implode($this->match === self::ALL ? '; and ' : '; or ', array_map(fn (ConditionRow $row, int $index): string => $row->describe($index === 0 ? $tiers : null), $positive, array_keys($positive)));
        $except = $negative === [] ? '' : '; except '.implode('; or ', array_map(fn (ConditionRow $row): string => $row->describe(), $negative));

        return ucfirst($joined.$except).'.';
    }
}
