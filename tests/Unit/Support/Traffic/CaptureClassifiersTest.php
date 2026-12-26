<?php

use App\Enums\TrafficChannel;
use App\Enums\TrafficDevice;
use App\Support\Traffic\Capture\BotSignals;
use App\Support\Traffic\Capture\ChannelClassifier;
use App\Support\Traffic\Capture\ClickParameters;
use App\Support\Traffic\Capture\DeviceClassifier;
use App\Support\Traffic\Links\LinkTokenDetector;

const CLASSIFIER_CHROME_WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

const CLASSIFIER_CHROME_PHONE = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36';

const CAPTURE_LINK_PARAMS = [
    ['kind' => 'click', 'param' => 'cid'],
    ['kind' => 'campaign', 'param' => 'campaign'],
    ['kind' => 'site', 'param' => 'site'],
    ['kind' => 'zone', 'param' => 'zone'],
    ['kind' => 'cost', 'param' => 'cost'],
];

it('tells every network\'s placeholder from a real value', function (string $value, bool $token) {
    expect(LinkTokenDetector::isToken($value))->toBe($token);
})->with([
    ['{click_id}', true], ['[IMPRESSIONID]', true], ['##SUB_ID_SHORT(action)##', true], ['${SUBID}', true],
    ['%7Bconversions_tracking%7D', true], ['abc123', false], ['12{3}', false], ['', false],
    ['{pubfeed}.{subid}', true], ['1011.{subid}', false], ['{pubfeed}.test', false], ['{pubfeed}{subid}', false],
]);

it('reads a paid click by the source\'s own parameters, and keeps the other ones', function () {
    $click = ClickParameters::parse(['rg_src' => 'exo', 'cid' => 'tag-1', 'campaign' => '5521904', 'site' => '40123', 'zone' => '44718', 'cost' => '0.00045', 'utm_term' => 'pop', 'lang' => 'en'], CAPTURE_LINK_PARAMS);

    expect([$click->clickId, $click->campaign, $click->site, $click->zone, $click->cost])->toBe(['tag-1', '5521904', '40123', '44718', '0.00045'])
        ->and($click->extra)->toBe(['utm_term' => 'pop', 'lang' => 'en']);
});

it('counts an unfilled placeholder, a non-string, an overlong value and a price that is no number as no value', function () {
    $click = ClickParameters::parse(['cid' => '{conversions_tracking}', 'campaign' => ['5521904'], 'site' => str_repeat('s', 121), 'zone' => " \t", 'cost' => '1e5'], CAPTURE_LINK_PARAMS);

    expect([$click->clickId, $click->campaign, $click->site, $click->zone, $click->cost])->toBe([null, null, null, null, null]);
});

it('reads a price written with a comma in place of its point', function () {
    expect(ClickParameters::parse(['cost' => '0,003'], CAPTURE_LINK_PARAMS)->cost)->toBe('0.003')
        ->and(ClickParameters::parse(['cost' => '1,000.5'], CAPTURE_LINK_PARAMS)->cost)->toBeNull();
});

it('takes a banner\'s creative from rg_cr', function () {
    expect(ClickParameters::parse(['rg_src' => 'banner', 'rg_cr' => 'main'], [])->creative)->toBe('main');
});

it('tells mobile from desktop, a tablet counting as mobile', function (?string $agent, ?string $mobile, ?string $platform, TrafficDevice $device) {
    expect(DeviceClassifier::classify($agent, $mobile, $platform))->toBe($device);
})->with([
    'a phone by its hint' => [null, '?1', '"Android"', TrafficDevice::Mobile],
    'a tablet that says it is no phone' => [null, '?0', '"Android"', TrafficDevice::Mobile],
    'a desktop by its hint' => [null, '?0', '"Windows"', TrafficDevice::Desktop],
    'an iPhone by its agent' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148', null, null, TrafficDevice::Mobile],
    'an iPad by its agent' => ['Mozilla/5.0 (iPad; CPU OS 18_0 like Mac OS X)', null, null, TrafficDevice::Mobile],
    'a desktop by its agent' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36', null, null, TrafficDevice::Desktop],
    'nothing at all' => [null, null, null, TrafficDevice::Desktop],
]);

it('marks the cheap signs that a hit is no person', function () {
    $browser = ['accept-language' => 'en-GB', 'sec-ch-ua' => '"Chromium";v="131"', 'sec-fetch-mode' => 'navigate'];
    $chrome = 'Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 Chrome/131.0 Safari/537.36';

    expect(BotSignals::of($chrome, $browser))->toBe(0)
        ->and(BotSignals::of('facebookexternalhit/1.1', $browser) & BotSignals::CRAWLER)->toBe(BotSignals::CRAWLER)
        ->and(BotSignals::of($chrome, [...$browser, 'sec-purpose' => 'prefetch;prerender']) & BotSignals::PREFETCH)->toBe(BotSignals::PREFETCH)
        ->and(BotSignals::of('Mozilla/5.0 HeadlessChrome/131.0', $browser) & BotSignals::HEADLESS)->toBe(BotSignals::HEADLESS)
        ->and(BotSignals::of($chrome, ['accept-language' => 'en']) & BotSignals::NO_BROWSER_HEADERS)->toBe(BotSignals::NO_BROWSER_HEADERS)
        ->and(BotSignals::of(null, []) & BotSignals::NO_BROWSER_HEADERS)->toBe(BotSignals::NO_BROWSER_HEADERS)
        // Chromium says what each request is for; a browser that never did says nothing by leaving it out.
        ->and(BotSignals::of($chrome, ['accept-language' => 'en', 'sec-ch-ua' => '"Chromium";v="131"']) & BotSignals::NO_BROWSER_HEADERS)->toBe(BotSignals::NO_BROWSER_HEADERS)
        ->and(BotSignals::of('Mozilla/5.0 (Windows NT 10.0; rv:133.0) Gecko/20100101 Firefox/133.0', ['accept-language' => 'en']))->toBe(0)
        // A phone whose brand ends in "bot" is a person; a crawler's name ending in "bot" is not.
        ->and(BotSignals::of('Mozilla/5.0 (Linux; Android 11; CUBOT P50) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36', $browser))->toBe(0)
        ->and(BotSignals::of('Mozilla/5.0 (compatible; Googlebot/2.1)', $browser) & BotSignals::CRAWLER)->toBe(BotSignals::CRAWLER)
        ->and(BotSignals::of('Mozilla/5.0 (compatible; AhrefsBot/7.0)', $browser) & BotSignals::CRAWLER)->toBe(BotSignals::CRAWLER);
});

it('tells Client Hints that say another browser than the User-Agent does', function (string $agent, array $hints, bool $contradict) {
    $flags = BotSignals::of($agent, ['accept-language' => 'en', 'sec-fetch-mode' => 'navigate', ...$hints]);

    expect(($flags & BotSignals::HINTS_MISMATCH) !== 0)->toBe($contradict);
})->with([
    'Chrome on Windows, as it is' => [CLASSIFIER_CHROME_WINDOWS, ['sec-ch-ua' => '"Chromium";v="131", "Google Chrome";v="131"', 'sec-ch-ua-mobile' => '?0', 'sec-ch-ua-platform' => '"Windows"'], false],
    'Edge on Windows, as it is' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0', ['sec-ch-ua' => '"Microsoft Edge";v="131", "Chromium";v="131"', 'sec-ch-ua-platform' => '"Windows"'], false],
    'a phone, as it is' => [CLASSIFIER_CHROME_PHONE, ['sec-ch-ua' => '"Chromium";v="131"', 'sec-ch-ua-mobile' => '?1', 'sec-ch-ua-platform' => '"Android"'], false],
    'a phone asking for the desktop site' => ['Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36', ['sec-ch-ua' => '"Chromium";v="131"', 'sec-ch-ua-mobile' => '?0', 'sec-ch-ua-platform' => '"Android"'], false],
    'a Googlebook, an Android laptop that names itself ChromeOS' => ['Mozilla/5.0 (X11; CrOS x86_64 14541.0.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', ['sec-ch-ua' => '"Chromium";v="131"', 'sec-ch-ua-mobile' => '?0', 'sec-ch-ua-platform' => '"Android"'], false],
    'a system it keeps to itself' => [CLASSIFIER_CHROME_WINDOWS, ['sec-ch-ua' => '"Chromium";v="131"', 'sec-ch-ua-platform' => '"Unknown"'], false],
    'Firefox, which sends none' => ['Mozilla/5.0 (Windows NT 10.0; rv:133.0) Gecko/20100101 Firefox/133.0', [], false],
    'Windows on a Linux machine' => [CLASSIFIER_CHROME_WINDOWS, ['sec-ch-ua' => '"Chromium";v="131"', 'sec-ch-ua-platform' => '"Linux"'], true],
    'another Chromium than it names' => [CLASSIFIER_CHROME_WINDOWS, ['sec-ch-ua' => '"Chromium";v="125"', 'sec-ch-ua-platform' => '"Windows"'], true],
    'a phone that is no phone' => [CLASSIFIER_CHROME_PHONE, ['sec-ch-ua' => '"Chromium";v="131"', 'sec-ch-ua-mobile' => '?0', 'sec-ch-ua-platform' => '"Android"'], true],
    'a Linux machine whose hints say it is a phone' => ['Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', ['sec-ch-ua' => '"Chromium";v="131"', 'sec-ch-ua-mobile' => '?1', 'sec-ch-ua-platform' => '"Linux"'], true],
    'a desktop that is a phone' => [CLASSIFIER_CHROME_WINDOWS, ['sec-ch-ua' => '"Chromium";v="131"', 'sec-ch-ua-mobile' => '?1', 'sec-ch-ua-platform' => '"Windows"'], true],
    'an iPhone sending Chromium’s hints' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1', ['sec-ch-ua' => '"Chromium";v="131"', 'sec-ch-ua-mobile' => '?1'], true],
    'Firefox sending Chromium’s hints' => ['Mozilla/5.0 (Windows NT 10.0; rv:133.0) Gecko/20100101 Firefox/133.0', ['sec-ch-ua' => '"Chromium";v="131"'], true],
]);

it('tells a request for a page opened as one from a script’s fetch, an image or a frame', function (array $headers, int $flags) {
    expect(BotSignals::ofPage($headers))->toBe($flags);
})->with([
    'a page opened' => [['sec-fetch-mode' => 'navigate', 'sec-fetch-dest' => 'document'], 0],
    'a browser that sends neither' => [[], 0],
    'a script’s fetch' => [['sec-fetch-mode' => 'cors', 'sec-fetch-dest' => 'empty'], BotSignals::NOT_A_PAGE],
    'an image' => [['sec-fetch-mode' => 'no-cors', 'sec-fetch-dest' => 'image'], BotSignals::NOT_A_PAGE],
    'inside a frame' => [['sec-fetch-mode' => 'navigate', 'sec-fetch-dest' => 'iframe'], BotSignals::NOT_A_PAGE],
    'a wire:navigate move, which fetches the page' => [['sec-fetch-mode' => 'cors', 'sec-fetch-dest' => 'empty', 'sec-fetch-site' => 'same-origin', 'x-livewire-navigate' => '1'], 0],
    'another site’s fetch calling itself one' => [['sec-fetch-mode' => 'cors', 'sec-fetch-dest' => 'empty', 'sec-fetch-site' => 'cross-site', 'x-livewire-navigate' => '1'], BotSignals::NOT_A_PAGE],
]);

it('finds the unpaid channel a visit came through', function (?string $referrer, bool $result, ?string $route, ?string $agent, TrafficChannel $channel, ?string $origin) {
    expect(ChannelClassifier::classify($referrer, 'rateguru.test', $result, $route, $agent))->toBe(['channel' => $channel, 'origin' => $origin]);
})->with([
    'nothing' => [null, false, null, null, TrafficChannel::Direct, null],
    'a result link opened from a message' => [null, true, null, null, TrafficChannel::Shared, null],
    'a result page reached from a social network' => ['https://l.facebook.com/l.php?u=x', true, null, null, TrafficChannel::Shared, 'facebook.com'],
    'a game reached from a result page' => ['https://rateguru.test/games/taste/v1/expert', false, 'games.result', null, TrafficChannel::Shared, 'result page'],
    'the feed' => ['https://www.rateguru.test/', false, 'feed', null, TrafficChannel::Internal, 'feed'],
    'a post' => ['https://rateguru.test/posts/12', false, 'posts.show', null, TrafficChannel::Internal, 'post'],
    'a search engine' => ['https://www.google.com/', false, null, null, TrafficChannel::Search, 'google'],
    'a country domain of a search engine' => ['https://www.google.co.uk/', false, null, null, TrafficChannel::Search, 'google'],
    'a lookalike of a search engine' => ['https://bing.com.example.org/page', false, null, null, TrafficChannel::Referral, 'bing.com.example.org'],
    'a search app' => ['android-app://com.google.android.googlequicksearchbox/', false, null, null, TrafficChannel::Search, 'google'],
    'a result page opened from a Google app' => ['android-app://com.google.android.gm/', true, null, null, TrafficChannel::Shared, 'com.google.android.gm'],
    'another site' => ['https://forum.example.org/thread/1', false, null, null, TrafficChannel::Referral, 'forum.example.org'],
    'a redirector' => ['https://t.co/abc', false, null, null, TrafficChannel::Referral, 'twitter.com'],
    'an in-app browser' => [null, false, null, 'Mozilla/5.0 (iPhone) [FBAN/FBIOS;FBAV/450.0]', TrafficChannel::Referral, 'in-app browser'],
]);
