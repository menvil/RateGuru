<?php

use App\Support\Push\DailySlot;
use Carbon\CarbonImmutable;

/*
 * When a person's daily push goes: 19:00 in their own zone, on their own
 * day, the slot open from an hour before until two after.
 */

it('opens an hour before the hour in the person\'s own zone and closes two after', function (string $zone, string $utc, bool $open, string $day, string $sendAtUtc) {
    $slot = DailySlot::at($zone, '19:00', CarbonImmutable::parse($utc, 'UTC'));

    expect($slot->open)->toBe($open)
        ->and($slot->localDay)->toBe($day)
        ->and($slot->sendAt->format('Y-m-d H:i'))->toBe($sendAtUtc);
})->with([
    'Berlin, half an hour before' => ['Europe/Berlin', '2026-12-12 17:30', true, '2026-12-12', '2026-12-12 18:00'],
    'Berlin, too early' => ['Europe/Berlin', '2026-12-12 16:59', false, '2026-12-12', '2026-12-12 18:00'],
    'Berlin, just before it closes' => ['Europe/Berlin', '2026-12-12 19:59', true, '2026-12-12', '2026-12-12 18:00'],
    'Berlin, closed' => ['Europe/Berlin', '2026-12-12 20:00', false, '2026-12-12', '2026-12-12 18:00'],
    'Kolkata, +5:30' => ['Asia/Kolkata', '2026-12-12 13:30', true, '2026-12-12', '2026-12-12 13:30'],
    'Calcutta, the old name Chrome still says' => ['Asia/Calcutta', '2026-12-12 13:30', true, '2026-12-12', '2026-12-12 13:30'],
    'Chatham, +13:45 in its summer' => ['Pacific/Chatham', '2026-12-12 05:15', true, '2026-12-12', '2026-12-12 05:15'],
    'Chatham, the next day already' => ['Pacific/Chatham', '2026-12-12 12:00', false, '2026-12-13', '2026-12-13 05:15'],
    'New York, the day the clocks go forward' => ['America/New_York', '2026-03-08 23:00', true, '2026-03-08', '2026-03-08 23:00'],
    'New York, the day the clocks go back' => ['America/New_York', '2026-11-01 23:59', true, '2026-11-01', '2026-11-02 00:00'],
    'New York, a winter evening' => ['America/New_York', '2026-12-12 23:59', true, '2026-12-12', '2026-12-13 00:00'],
]);

it('takes the fallback zone for one it can\'t read', function () {
    $slot = DailySlot::at('Etc/Unknown', '19:00', CarbonImmutable::parse('2026-12-12 18:30', 'UTC'));

    expect($slot->open)->toBeTrue()->and($slot->sendAt->format('H:i'))->toBe('19:00');
});

it('is due at the hour, or now when the slot opened late', function () {
    $slot = DailySlot::at('UTC', '19:00', CarbonImmutable::parse('2026-12-12 18:20', 'UTC'));

    expect($slot->dueAt(CarbonImmutable::parse('2026-12-12 18:20', 'UTC'))->format('H:i'))->toBe('19:00')
        ->and($slot->dueAt(CarbonImmutable::parse('2026-12-12 20:10', 'UTC'))->format('H:i'))->toBe('20:10');
});

it('knows when the person\'s day and the day before it began, in their own zone', function () {
    $slot = DailySlot::at('America/New_York', '19:00', CarbonImmutable::parse('2026-11-02 23:30', 'UTC'));

    expect($slot->dayStart->format('Y-m-d H:i'))->toBe('2026-11-02 05:00')
        ->and($slot->yesterdayStart->format('Y-m-d H:i'))->toBe('2026-11-01 04:00');
});
