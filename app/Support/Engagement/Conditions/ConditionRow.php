<?php

namespace App\Support\Engagement\Conditions;

use App\Enums\EngagementCount;
use App\Enums\EngagementFilter;
use App\Enums\EngagementSignal;
use InvalidArgumentException;
use LogicException;

/**
 * One row of a condition: a signal, counted one of the ways it may be, against
 * a threshold, over a period, narrowed by the details its facts carry. A row
 * of what must not be true is `not`. Accuracy needs a least number of facts to
 * judge by (`sample`); a game's signals can be counted within one play at a
 * time (`perPlay`), the best play counting — ten times against the crowd in
 * one game.
 */
final readonly class ConditionRow
{
    public const array OPS = ['gte' => 'at least', 'eq' => 'exactly', 'lte' => 'at most'];

    /** @param  array<string, string>  $filters */
    public function __construct(
        public EngagementSignal $signal,
        public EngagementCount $count,
        public string $op,
        public int $value,
        public ConditionPeriod $period,
        public array $filters = [],
        public bool $not = false,
        public ?int $sample = null,
        public bool $perPlay = false,
    ) {
        if (! in_array($count, $signal->counts(), true)) {
            throw new InvalidArgumentException("A [{$signal->value}] fact is not counted as [{$count->value}].");
        }

        if (! array_key_exists($op, self::OPS)) {
            throw new InvalidArgumentException('A row compares at least, exactly or at most.');
        }

        if ($value < 0 || $value > 1_000_000 || ($count === EngagementCount::Accuracy && $value > 100)) {
            throw new InvalidArgumentException('A threshold is 0 to 1,000,000, and a share 0 to 100.');
        }

        $allowed = array_map(fn (EngagementFilter $filter): string => $filter->value, $signal->filters());

        foreach ($filters as $key => $filter) {
            if (! in_array($key, $allowed, true) || $filter === '' || mb_strlen($filter) > 64) {
                throw new InvalidArgumentException("A [{$signal->value}] fact carries no [{$key}] to filter by, or the value is not one.");
            }
        }

        if ($count === EngagementCount::First && ! in_array($value, [0, 1], true)) {
            throw new InvalidArgumentException('Whether there is one at all is counted 0 or 1.');
        }

        if ($count === EngagementCount::Accuracy && ($sample === null || $sample < 1)) {
            throw new InvalidArgumentException('Accuracy is judged on at least one fact: give the least number of facts.');
        }

        if ($perPlay && ! $signal->countsPerPlay()) {
            throw new InvalidArgumentException('Only a game\'s signals are counted within one play.');
        }
    }

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data, bool $joined = false): self
    {
        $signal = EngagementSignal::tryFrom(is_string($data['signal'] ?? null) ? $data['signal'] : '');
        $count = EngagementCount::tryFrom(is_string($data['count'] ?? null) ? $data['count'] : '');

        if ($signal === null || $count === null) {
            throw new InvalidArgumentException('A row names a signal and a way to count it.');
        }

        $filters = is_array($data['filters'] ?? null) ? array_map(fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $data['filters']) : [];

        return new self(
            $signal,
            $count,
            is_string($data['op'] ?? null) ? $data['op'] : 'gte',
            isset($data['value']) && is_numeric($data['value']) ? (int) $data['value'] : -1,
            ConditionPeriod::fromArray(is_array($data['period'] ?? null) ? $data['period'] : [], $joined),
            $filters,
            self::flag($data['not'] ?? false, 'not'),
            isset($data['sample']) && is_numeric($data['sample']) ? (int) $data['sample'] : null,
            self::flag($data['per_play'] ?? false, 'per_play'),
        );
    }

    /** A yes or no as stored: a true or false, 1 or 0, "true" or "false" — never "no" read as yes; null for none of them. */
    public static function flagOf(mixed $value): ?bool
    {
        return is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    private static function flag(mixed $value, string $name): bool
    {
        $flag = self::flagOf($value);

        if ($flag === null) {
            throw new InvalidArgumentException("A row's [{$name}] is yes or no.");
        }

        return $flag;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'signal' => $this->signal->value,
            'count' => $this->count->value,
            'op' => $this->op,
            'value' => $this->value,
            'period' => $this->period->toArray(),
            'filters' => $this->filters === [] ? null : $this->filters,
            'not' => $this->not ?: null,
            'sample' => $this->sample,
            'per_play' => $this->perPlay ?: null,
        ], fn (mixed $value): bool => $value !== null);
    }

    /** Whether a counted value meets the row's threshold. */
    public function meets(int $counted): bool
    {
        return match ($this->op) {
            'gte' => $counted >= $this->value,
            'eq' => $counted === $this->value,
            'lte' => $counted <= $this->value,
            default => throw new LogicException("No comparison [{$this->op}]."),
        };
    }

    /**
     * The row in words: "Comment kept after moderation (48 h): count at least 25, all time".
     *
     * @param  string|null  $threshold  words in place of the threshold, where tiers set it
     */
    public function describe(?string $threshold = null): string
    {
        $what = $this->count === EngagementCount::First
            ? match (true) {
                $this->meets(1) && ! $this->meets(0) => 'at least once',
                $this->meets(0) && ! $this->meets(1) => 'never',
                default => 'whether or not',
            }
        : mb_strtolower($this->count->label()).' '.self::OPS[$this->op].' '.($threshold ?? number_format($this->value).($this->count === EngagementCount::Accuracy ? '%' : ''));
        $filters = array_map(fn (string $key, string $value): string => (EngagementFilter::tryFrom($key)?->label() ?? $key).' '.$value, array_keys($this->filters), $this->filters);
        $extra = array_filter([
            $this->period->describe(),
            ...$filters,
            $this->perPlay ? 'in one play' : null,
            $this->sample !== null ? 'out of at least '.number_format($this->sample) : null,
        ]);

        return $this->signal->label().': '.$what.', '.implode(', ', $extra);
    }
}
