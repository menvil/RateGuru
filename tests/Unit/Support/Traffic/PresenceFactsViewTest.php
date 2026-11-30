<?php

use App\Support\Traffic\Capture\PresenceFactsView;

/**
 * What a visit's landing page measured, as the lines an administrator reads:
 * whether it looks like a person's, then the page and the browser, a fact
 * the report left out left out.
 */
it('reads what a landing page measured as lines, whether it looks like a person’s first', function () {
    $lines = PresenceFactsView::lines([
        'visible_at_start' => false, 'to_visible_ms' => 41000, 'to_load_ms' => 1800, 'visible_ms' => 8000,
        'to_input_ms' => 2200, 'input_kind' => 'key', 'inputs' => 2, 'untrusted' => 3,
        'time_zone' => 'Asia/Kolkata', 'offset_minutes' => -330, 'languages' => 'en-GB,en', 'platform' => 'Linux x86_64',
        'screen_width' => 1920, 'screen_height' => 1080, 'window_width' => 1280, 'window_height' => 700, 'pixel_ratio' => 1.5,
        'touch_points' => 0, 'cores' => 8, 'memory_gb' => 8, 'graphics' => 'software', 'botd' => 'headless_chrome', 'webdriver' => true,
    ], humanLike: false);

    expect($lines)->toBe([
        ['Looks like a person', 'No'],
        ['On screen when it began', 'No'],
        ['Until on screen', '41.0 s'],
        ['Until loaded', '1.8 s'],
        ['On screen for', '8.0 s'],
        ['First input', 'A key, 2.2 s after it was on screen'],
        ['Inputs', '2 by the visitor · 3 by a script'],
        ['Time zone', 'Asia/Kolkata (UTC+5:30)'],
        ['Languages', 'en-GB,en'],
        ['System', 'Linux x86_64'],
        ['Screen', '1,920 × 1,080 · window 1,280 × 700 · pixel ratio 1.5'],
        ['Touch points', '0'],
        ['Cores · memory', '8 cores · 8 GB'],
        ['Graphics', 'Drawn by software'],
        ['WebDriver', 'Yes'],
        ['BotD', 'A bot: headless_chrome'],
    ]);
});

it('gives no lines for a visit whose page never reported, and a time zone west of UTC as behind it', function () {
    expect(PresenceFactsView::lines([], humanLike: true))->toBe([])
        ->and(PresenceFactsView::lines(['visible_at_start' => true, 'time_zone' => 'America/New_York', 'offset_minutes' => 300, 'botd' => 'none'], humanLike: true))->toBe([
            ['Looks like a person', 'Yes'],
            ['On screen when it began', 'Yes'],
            ['Time zone', 'America/New_York (UTC−5)'],
            ['BotD', 'No bot found'],
        ]);
});
