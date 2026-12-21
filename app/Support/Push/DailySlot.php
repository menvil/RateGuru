<?php

namespace App\Support\Push;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Exception;

/**
 * When a person's daily push goes (docs/architecture/push.md, "The daily
 * push"): at the hour it is sent — 19:00 — in their own time zone, on their
 * own day. A slot is open from an hour before that hour until two after it,
 * so a scheduler that runs late, or was down at 19:00, still sends the day's
 * push in the evening rather than dropping it — and never in the night.
 *
 * Pure: the zone, the hour and the moment are given.
 */
final readonly class DailySlot
{
    public const int OPENS_MINUTES_BEFORE = 60;

    public const int CLOSES_MINUTES_AFTER = 120;

    private function __construct(
        // The person's own date, Y-m-d: one push a day is counted on it.
        public string $localDay,
        // The hour it is sent at, that day, in UTC.
        public CarbonImmutable $sendAt,
        public bool $open,
        // When the person's day began, and the day before it, in UTC.
        public CarbonImmutable $dayStart,
        public CarbonImmutable $yesterdayStart,
    ) {}

    /** @param  string  $hour  H:i in the person's own time */
    public static function at(string $timezone, string $hour, CarbonImmutable $now, string $fallbackZone = 'UTC'): self
    {
        $zone = self::zone($timezone) ?? self::zone($fallbackZone) ?? new DateTimeZone('UTC');
        [$h, $m] = array_map(intval(...), explode(':', $hour) + [1 => '0']);
        $local = $now->setTimezone($zone);
        // On a day the clocks change, the hour is whatever 19:00 is that day there: Carbon moves a time that doesn't exist forward.
        $sendAt = $local->setTime($h, $m)->utc();
        $open = $now->greaterThanOrEqualTo($sendAt->subMinutes(self::OPENS_MINUTES_BEFORE)) && $now->lessThan($sendAt->addMinutes(self::CLOSES_MINUTES_AFTER));

        return new self($local->format('Y-m-d'), $sendAt, $open, $local->startOfDay()->utc(), $local->startOfDay()->subDay()->utc());
    }

    /** When the push is due: the hour itself, or now when the slot opened late. */
    public function dueAt(CarbonImmutable $now): CarbonImmutable
    {
        return $now->greaterThan($this->sendAt) ? $now : $this->sendAt;
    }

    private static function zone(string $name): ?DateTimeZone
    {
        try {
            return $name === '' ? null : new DateTimeZone($name);
        } catch (Exception) {
            return null;
        }
    }
}
