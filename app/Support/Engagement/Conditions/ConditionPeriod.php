<?php

namespace App\Support\Engagement\Conditions;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;
use LogicException;

/**
 * The days a condition row counts, on the member's own calendar
 * (`engagement_facts.local_day`): all time, today, this week (Monday on),
 * this month, the last N days, the first N days after signing up, a season
 * between two dates, or — a challenge's task alone — the member's days in the
 * challenge, from the day they joined it to the day it is due.
 */
final readonly class ConditionPeriod
{
    public const array TYPES = ['all', 'today', 'week', 'month', 'rolling', 'signup', 'season', self::JOINED];

    /** The member's days in a challenge: read only by a challenge's tasks, which know them. */
    public const string JOINED = 'joined';

    public function __construct(public string $type, public ?int $days = null, public ?string $from = null, public ?string $to = null)
    {
        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('A period is one of: '.implode(', ', self::TYPES).'.');
        }

        if (in_array($type, ['rolling', 'signup'], true) && ($days === null || $days < 1 || $days > 3660)) {
            throw new InvalidArgumentException('A period of days is 1 to 3,660 days long.');
        }

        if ($type === 'season' && (! self::isDay($from) || ! self::isDay($to) || $from > $to)) {
            throw new InvalidArgumentException('A season runs from one Y-m-d day to a later one.');
        }
    }

    /**
     * @param  array<string, mixed>  $data  only what the type reads is kept: days for the last or the first days, dates for a season
     * @param  bool  $joined  whether the member's days in a challenge may be read: a challenge's tasks alone know them
     */
    public static function fromArray(array $data, bool $joined = false): self
    {
        $type = is_string($data['type'] ?? null) ? $data['type'] : 'all';

        if ($type === self::JOINED && ! $joined) {
            throw new InvalidArgumentException('Only a challenge’s task counts the days in a challenge: choose another period.');
        }
        $counted = in_array($type, ['rolling', 'signup'], true);

        return new self(
            $type,
            $counted && isset($data['days']) && is_numeric($data['days']) ? (int) $data['days'] : null,
            $type === 'season' && is_string($data['from'] ?? null) ? $data['from'] : null,
            $type === 'season' && is_string($data['to'] ?? null) ? $data['to'] : null,
        );
    }

    /** @return array<string, string|int> */
    public function toArray(): array
    {
        return array_filter(['type' => $this->type, 'days' => $this->days, 'from' => $this->from, 'to' => $this->to], fn (mixed $value): bool => $value !== null);
    }

    /**
     * The first and last of the member's days it covers, Y-m-d, given the member's today and the day they signed up;
     * null for no bound. A member's days in a challenge are counted by the moment, from joining to being due
     * (EngagementConditionQuery): as days they cover none.
     *
     * @return array{0: string|null, 1: string|null}
     */
    public function days(string $today, ?string $signedUp): array
    {
        $day = CarbonImmutable::parse($today, 'UTC');

        return match ($this->type) {
            'all' => [null, null],
            'today' => [$today, $today],
            'week' => [$day->startOfWeek(CarbonInterface::MONDAY)->format('Y-m-d'), $today],
            'month' => [$day->startOfMonth()->format('Y-m-d'), $today],
            'rolling' => [$day->subDays((int) $this->days - 1)->format('Y-m-d'), $today],
            'signup' => $signedUp === null ? ['9999-12-31', '0000-01-01'] : [$signedUp, CarbonImmutable::parse($signedUp, 'UTC')->addDays((int) $this->days - 1)->format('Y-m-d')],
            'season' => [$this->from, $this->to],
            self::JOINED => ['9999-12-31', '0000-01-01'],
            default => throw new LogicException("No period [{$this->type}]."),
        };
    }

    public function describe(): string
    {
        return match ($this->type) {
            'all' => 'all time',
            'today' => 'today',
            'week' => 'this week',
            'month' => 'this month',
            'rolling' => "in the last {$this->days} ".($this->days === 1 ? 'day' : 'days'),
            'signup' => "in the first {$this->days} ".($this->days === 1 ? 'day' : 'days').' after signing up',
            'season' => "from {$this->from} to {$this->to}",
            self::JOINED => 'during the challenge',
            default => throw new LogicException("No period [{$this->type}]."),
        };
    }

    /** A real calendar day, Y-m-d: not 31 February. */
    private static function isDay(?string $value): bool
    {
        if ($value === null || preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $parts) !== 1) {
            return false;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }
}
