<?php

use App\Support\Traffic\Capture\PresenceFacts;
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

it('reads how fast the page came: its first byte and what it was made of, its paints, what its largest was and where from, and its slowest response to input', function () {
    $speed = [
        'ttfb_ms' => 1600, 'nav_dns_ms' => 40, 'nav_connect_ms' => 450, 'nav_tls_ms' => 220, 'nav_wait_ms' => 900, 'server_ms' => 180, 'nav_protocol' => 'h2',
        'fcp_ms' => 2500, 'lcp_ms' => 2900, 'lcp_element' => 'image', 'lcp_from' => 'media',
        'lcp_load_start_ms' => 1900, 'lcp_load_end_ms' => 2700, 'lcp_connect_ms' => 300, 'lcp_wait_ms' => 50, 'lcp_cache' => 'network',
        'inp_ms' => 320, 'inp_wait_ms' => 200, 'inp_run_ms' => 80, 'inp_draw_ms' => 40, 'inp_target' => 'img game-option-0', 'inp_kind' => 'pointer',
    ];

    expect(array_slice(PresenceFactsView::lines($speed, humanLike: true), 2))->toBe([
        ['First byte', '1.6 s · the address 40 ms · connecting 450 ms, encryption 220 ms of it · the answer 900 ms, the server 180 ms of it · HTTP/2'],
        ['First paint', '2.5 s'],
        ['Largest paint', '2.9 s · a picture from the media host · its file 1.9–2.7 s · connecting 300 ms · the host’s answer 50 ms'],
        ['Slowest response to input', '320 ms · a touch or click on img game-option-0 · waiting 200 ms · handlers 80 ms · drawing 40 ms'],
    ])
        // Text, from a host that does not let the browser say more; a key, on an element the page no longer had.
        // A connection the browser kept, over plain HTTP/1 with no server timing; and a report from before the parts were sent.
        ->and(array_slice(PresenceFactsView::lines(['ttfb_ms' => 300, 'nav_dns_ms' => 0, 'nav_connect_ms' => 0, 'nav_wait_ms' => 290, 'nav_protocol' => 'h1'], humanLike: true), 2))->toBe([
            ['First byte', '0.3 s · the address 0 ms · connecting 0 ms · the answer 290 ms · HTTP/1'],
        ])
        ->and(array_slice(PresenceFactsView::lines(['ttfb_ms' => 1600], humanLike: true), 2))->toBe([['First byte', '1.6 s']])
        ->and(array_slice(PresenceFactsView::lines(['lcp_ms' => 1200, 'lcp_element' => 'text', 'inp_ms' => 48, 'inp_kind' => 'key', 'lcp_cache' => 'browser'], humanLike: true), 2))->toBe([
            ['Largest paint', '1.2 s · text · from the browser’s cache'],
            ['Slowest response to input', '48 ms · a key'],
        ]);
});

it('reads every protocol a report may name, each by its own name', function () {
    $named = ['h1' => 'HTTP/1', 'h2' => 'HTTP/2', 'h3' => 'HTTP/3'];

    expect(array_keys($named))->toBe(PresenceFacts::PROTOCOLS);

    foreach ($named as $protocol => $name) {
        expect(PresenceFactsView::lines(['ttfb_ms' => 500, 'nav_protocol' => $protocol], humanLike: true)[2][1])->toBe('0.5 s · '.$name);
    }
});

it('reads every kind of largest paint and every host a report may name', function () {
    $read = fn (array $facts): string => PresenceFactsView::lines(['lcp_ms' => 900, ...$facts], humanLike: true)[2][1];

    foreach (PresenceFacts::LARGEST_PAINTS as $kind) {
        expect($read(['lcp_element' => $kind]))->toMatch('/^0\.9 s · \S/');
    }

    foreach (PresenceFacts::HOSTS as $host) {
        expect($read(['lcp_element' => 'image', 'lcp_from' => $host]))->toMatch('/^0\.9 s · a picture from /');
    }
});
