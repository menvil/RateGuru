<?php

use App\Support\Traffic\Capture\BotSignals;
use App\Support\Traffic\Capture\PresenceChecks;
use App\Support\Traffic\Capture\VisitQuality;

/**
 * A visit looks like a person's when its page was seen and used, with no
 * sign that is enough by itself and at most one of those that count only
 * together.
 */
it('tells a visit that looks like a person’s', function (int $bot, int $quality, bool $seen, bool $engaged, bool $human) {
    expect(VisitQuality::isHumanLike($bot, $quality, $seen, $engaged))->toBe($human);
})->with([
    'seen and used, nothing against it' => [0, 0, true, true, true],
    'with no browser headers or a burst, which say little' => [BotSignals::NO_BROWSER_HEADERS | BotSignals::BURST, 0, true, true, true],
    'one sign that counts only together' => [0, PresenceChecks::TIME_ZONE, true, true, true],
    'never seen' => [0, 0, false, true, false],
    'seen, never used' => [0, 0, true, false, false],
    'from a datacenter' => [BotSignals::DATACENTER, 0, true, true, false],
    'not opened as a page' => [BotSignals::NOT_A_PAGE, 0, true, true, false],
    'driven by WebDriver' => [0, PresenceChecks::WEBDRIVER, true, true, false],
    'inside another site’s frame' => [0, PresenceChecks::FRAMED, true, true, false],
    'two signs that count only together' => [0, PresenceChecks::TIME_ZONE | PresenceChecks::SCREEN, true, true, false],
    'hints and a time zone not its own' => [BotSignals::HINTS_MISMATCH, PresenceChecks::TIME_ZONE, true, true, false],
]);

it('counts each sign that counts only together once, of both flags', function () {
    expect(VisitQuality::softCount(BotSignals::HINTS_MISMATCH | BotSignals::DATACENTER, PresenceChecks::PLATFORM | PresenceChecks::GRAPHICS | PresenceChecks::WEBDRIVER))->toBe(3)
        ->and(VisitQuality::softCount(0, 0))->toBe(0);
});
