<?php

use App\Support\Votes\GuestVoteSettings;

it('runs on the defaults until an administrator saves the settings', function () {
    expect(GuestVoteSettings::fromArray([])->toArray())->toBe(GuestVoteSettings::DEFAULTS);
});

it('reads the numbers the window opens at from what an administrator typed', function () {
    expect(GuestVoteSettings::openings('10, 3 3;  25'))->toBe([3, 10, 25])
        ->and(GuestVoteSettings::openings('0, -4, abc'))->toBe([])
        ->and(GuestVoteSettings::openings([1, 2, 3, 4, 5, 6, 7]))->toBe([1, 2, 3, 4, 5])
        ->and(GuestVoteSettings::openings('500, 7'))->toBe([7]);
});

it('opens the window by itself only at those numbers, and never when it opens on a tap', function () {
    $after = GuestVoteSettings::fromArray(['open_after' => [3, 10]]);
    $tap = GuestVoteSettings::fromArray(['open_window' => GuestVoteSettings::OPEN_ON_TAP]);

    expect($after->opensAt(3))->toBeTrue()
        ->and($after->opensAt(4))->toBeFalse()
        ->and($tap->opensAt(3))->toBeFalse();
});

it('holds a hand-edited row to its ranges', function () {
    $settings = GuestVoteSettings::fromArray(['keep_days' => 400, 'open_window' => 'sideways', 'enabled' => 1]);

    expect($settings->keepDays)->toBe(GuestVoteSettings::LONGEST_KEEP_DAYS)
        ->and($settings->openWindow)->toBe(GuestVoteSettings::OPEN_AFTER_VOTES)
        ->and($settings->enabled)->toBeTrue()
        ->and(GuestVoteSettings::fromArray(['keep_days' => 'soon'])->keepDays)->toBe(7)
        ->and(GuestVoteSettings::fromArray(['keep_days' => 0])->keepDays)->toBe(1);
});
