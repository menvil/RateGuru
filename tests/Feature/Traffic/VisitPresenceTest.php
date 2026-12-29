<?php

use App\Models\TrafficSetting;
use App\Models\TrafficSource;
use App\Models\TrafficVisit;
use App\Support\Traffic\Capture\ArrivalToken;
use App\Support\Traffic\Capture\PresenceChecks;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * What a landing page measured of its visitor, while Traffic sources records
 * it: the page says so with <meta name="rg-presence"> only where a visitor
 * arrived; its report marks the paid click its token names — on screen, then
 * touched or clicked, each once — adds what contradicts what the browser says
 * it is, and keeps the facts on the click's details, a later report merged
 * over the first. Switched off, or for a crawler, nothing is recorded.
 */
const PRESENCE_BROWSER = 'presenceBrowserpresenceBrowserpresenceBr';

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-11-17 12:00:00');
    recordTraffic()->forceFill(['presence_enabled' => true])->save();
    TrafficSetting::refreshCaptureFlags();
    $this->source = TrafficSource::factory()->create(['link_key' => 'exo']);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/** The arrival token a landing page printed, and whether it asked to be measured. */
function landing(string $clickId): array
{
    $page = (string) clickOn('/?rg_src=exo&cid='.$clickId, PRESENCE_BROWSER)->assertOk()->getContent();
    preg_match('/<meta name="rg-arrival" content="([^"]+)">/', $page, $meta);

    return [html_entity_decode($meta[1] ?? ''), (bool) preg_match('/<meta name="rg-presence" content="1"/', $page)];
}

function reportPresence(?string $arrival, array $fields, string $agent = DESKTOP_CHROME_USER_AGENT): void
{
    test()->withCookie((string) config('games.visitor_cookie.name'), PRESENCE_BROWSER)
        ->withHeaders(['User-Agent' => $agent, 'Accept-Language' => 'en-GB', 'Sec-CH-UA' => '"Chromium";v="131"'])
        ->post(route('traffic.signal'), ['signal' => 'presence', ...($arrival === null ? [] : ['arrival' => $arrival]), ...$fields])
        ->assertNoContent();
}

it('asks an arriving page to measure its visitor, and marks its click on screen, then used, each once, with what contradicts the browser', function () {
    [$arrival, $measured] = landing('tag-1');
    $visit = TrafficVisit::query()->sole();

    expect($measured)->toBeTrue();

    // On screen three seconds after it loaded behind the window; nothing touched yet; a Linux machine calling itself Windows.
    reportPresence($arrival, ['vis0' => '0', 'tvis' => '41000', 'tload' => '1800', 'visms' => '3000', 'plat' => 'Linux x86_64', 'gl' => 'hw', 'sw' => '1920', 'sh' => '1080', 'ww' => '1280', 'wh' => '700', 'mtp' => '0']);
    $visit->refresh();

    expect($visit->seen_at?->toDateTimeString())->toBe('2026-11-17 12:00:00')
        ->and($visit->measured_at?->toDateTimeString())->toBe('2026-11-17 12:00:00')
        ->and($visit->engaged_at)->toBeNull()
        ->and($visit->quality_flags)->toBe(PresenceChecks::PLATFORM)
        ->and($visit->detail->presence)->toMatchArray(['to_visible_ms' => 41000, 'to_load_ms' => 1800, 'platform' => 'Linux x86_64']);

    CarbonImmutable::setTestNow('2026-11-17 12:00:05');
    reportPresence($arrival, ['vis0' => '0', 'tvis' => '41000', 'tload' => '2500', 'visms' => '8000', 'tin' => '2200', 'inkind' => 'pointer', 'ins' => '2', 'unt' => '3', 'plat' => 'Win32']);
    $visit->refresh();

    expect($visit->seen_at?->toDateTimeString())->toBe('2026-11-17 12:00:00')
        ->and($visit->engaged_at?->toDateTimeString())->toBe('2026-11-17 12:00:05')
        // Scripted events beside the visitor's own say nothing.
        ->and($visit->quality_flags)->toBe(PresenceChecks::PLATFORM)
        ->and($visit->detail->presence)->toMatchArray(['to_input_ms' => 2200, 'to_load_ms' => 1800, 'inputs' => 2, 'visible_ms' => 8000, 'platform' => 'Linux x86_64']);
});

it('marks a visit measured at its page’s first report, though the page was never on screen', function () {
    [$arrival] = landing('tag-hidden');

    // A popunder behind the window, left there: its 15-second report says it was never on screen.
    reportPresence($arrival, ['vis0' => '0', 'visms' => '0']);

    expect(TrafficVisit::query()->sole())->measured_at->not->toBeNull()->seen_at->toBeNull();
});

it('puts a report without a token on the browser’s visit seen last, never on an older paid click that only still holds it', function () {
    landing('tag-old');
    $click = TrafficVisit::query()->sole();
    CarbonImmutable::setTestNow('2026-11-19 09:00:00');
    $now = TrafficVisit::factory()->create(['visitor_hash' => browserHashOf(PRESENCE_BROWSER), 'source_id' => null, 'arrived_at' => now(), 'last_seen_at' => now(), 'network_day' => '2026-11-19']);

    reportPresence(null, ['vis0' => '1', 'tvis' => '300', 'tin' => '900', 'ins' => '1']);

    expect($click->fresh())->seen_at->toBeNull()->engaged_at->toBeNull()
        ->and($now->fresh())->seen_at->not->toBeNull()->engaged_at->not->toBeNull();
});

it('stops recording once switched off, though a page read the switches just before the save and kept them after it', function () {
    expect(TrafficSetting::captureFlags()['presence'])->toBeTrue();
    // Nothing cached, so the next page reads the row.
    Cache::flush();

    // The save commits, and stores its switches, between a page's read of the row and its keeping what it read.
    $saved = false;
    DB::listen(function ($query) use (&$saved): void {
        if (! $saved && str_contains($query->sql, 'traffic_settings') && str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
            $saved = true;
            TrafficSetting::query()->whereKey(1)->update(['presence_enabled' => false]);
            TrafficSetting::refreshCaptureFlags();
        }
    });

    expect(TrafficSetting::captureFlags()['presence'])->toBeTrue()
        ->and($saved)->toBeTrue()
        ->and(TrafficSetting::captureFlags()['presence'])->toBeFalse();
});

it('stores the switches one save at a time, so a save read before a later one never writes after that one’s', function () {
    $locked = null;
    DB::listen(function ($query) use (&$locked): void {
        if ($locked === null && str_contains($query->sql, 'traffic_settings') && str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
            // Another process's save, storing its switches while this one holds the row it read.
            $lock = Cache::lock('traffic-capture-switches-refresh', 10);
            $locked = ! $lock->get();

            if (! $locked) {
                $lock->release();
            }
        }
    });

    TrafficSetting::refreshCaptureFlags();

    expect($locked)->toBeTrue();
});

it('reads the switches whole again when the value cached before measuring came lacks it', function () {
    Cache::forever('traffic-capture-flags', ['capture' => true, 'site' => false]);

    expect(TrafficSetting::captureFlags())->toBe(['capture' => true, 'site' => false, 'presence' => true])
        ->and(landing('tag-cache')[1])->toBeTrue();
});

it('drops a report that comes before its page’s opening rather than put it on an earlier visit of the browser', function () {
    $earlier = TrafficVisit::factory()->create(['visitor_hash' => browserHashOf(PRESENCE_BROWSER), 'source_id' => null, 'arrived_at' => now()->subMinutes(10), 'last_seen_at' => now()->subMinutes(10), 'network_day' => '2026-11-17']);
    // A page of the site drawn now: its visit is made, or the earlier one touched, only when its opening comes back.
    $arrival = ArrivalToken::make(['channel' => 'direct', 'route' => 'feed', 'path' => '/'], browserHashOf(PRESENCE_BROWSER), now()->getTimestamp());

    // Left at once: its departure report comes first.
    reportPresence($arrival, ['vis0' => '1', 'tvis' => '0', 'visms' => '200', 'tin' => '100', 'ins' => '1']);

    expect($earlier->fresh())->seen_at->toBeNull()->engaged_at->toBeNull();

    // Once the opening touched it, the page's report is that visit's.
    $earlier->forceFill(['last_seen_at' => now()])->save();
    reportPresence($arrival, ['vis0' => '1', 'tvis' => '0', 'visms' => '200', 'tin' => '100', 'ins' => '1']);

    expect($earlier->fresh())->seen_at->not->toBeNull()->engaged_at->not->toBeNull();
});

it('puts nothing on a paid click another browser took before the report could hold it', function () {
    [$arrival] = landing('tag-taken');
    $visit = TrafficVisit::query()->sole();

    // The click's page not yet opened, the same click ID from another browser takes it between the report's look and its lock.
    $taken = false;
    DB::listen(function ($query) use (&$taken, $visit): void {
        if (! $taken && str_contains($query->sql, 'traffic_visits') && str_contains($query->sql, 'visitor_hash') && ! str_contains(strtolower($query->sql), 'for update')) {
            $taken = true;
            TrafficVisit::query()->whereKey($visit->id)->update(['visitor_hash' => browserHashOf('anotherBrowseranotherBrowseranotherBrow')]);
        }
    });

    reportPresence($arrival, ['vis0' => '1', 'tvis' => '300', 'tin' => '900', 'ins' => '1', 'plat' => 'Linux x86_64']);

    expect($taken)->toBeTrue()
        ->and($visit->fresh())->seen_at->toBeNull()->engaged_at->toBeNull()->quality_flags->toBe(0)
        ->and($visit->detail()->first()?->presence)->toBeNull();
});

it('drops the scripted input it found once the visitor’s own input comes, keeping every other finding', function () {
    [$arrival] = landing('tag-scripted');

    // A script's clicks before anyone's, on a Linux machine calling itself Windows.
    reportPresence($arrival, ['vis0' => '1', 'tvis' => '300', 'unt' => '2', 'plat' => 'Linux x86_64']);

    expect(TrafficVisit::query()->sole()->quality_flags)->toBe(PresenceChecks::SCRIPTED_INPUT | PresenceChecks::PLATFORM);

    CarbonImmutable::setTestNow('2026-11-17 12:00:05');
    reportPresence($arrival, ['vis0' => '1', 'tvis' => '300', 'tin' => '4000', 'ins' => '1', 'unt' => '2']);

    expect(TrafficVisit::query()->sole()->quality_flags)->toBe(PresenceChecks::PLATFORM);
});

it('puts a report without a token on the visit the browser is on now', function () {
    landing('tag-2');

    reportPresence(null, ['vis0' => '1', 'tvis' => '300', 'tin' => '900', 'ins' => '1']);

    expect(TrafficVisit::query()->sole())->seen_at->not->toBeNull()->engaged_at->not->toBeNull();
});

it('neither asks a page to measure nor records a report while it is switched off, and never for a crawler', function () {
    TrafficSetting::current()->forceFill(['presence_enabled' => false])->save();
    TrafficSetting::refreshCaptureFlags();
    [$arrival, $measured] = landing('tag-3');

    reportPresence($arrival, ['vis0' => '1', 'tvis' => '300', 'wd' => '1']);

    expect($measured)->toBeFalse()
        ->and(TrafficVisit::query()->sole())->seen_at->toBeNull()->quality_flags->toBe(0);

    TrafficSetting::current()->forceFill(['presence_enabled' => true])->save();
    TrafficSetting::refreshCaptureFlags();
    reportPresence($arrival, ['vis0' => '1', 'tvis' => '300', 'wd' => '1'], 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)');

    expect(TrafficVisit::query()->sole())->seen_at->toBeNull()->quality_flags->toBe(0);
});

it('asks no page to measure where no visitor arrived', function () {
    $page = (string) clickOn('/', PRESENCE_BROWSER)->assertOk()->getContent();

    expect($page)->not->toContain('rg-presence');
});

it('refuses a report whose facts are too long, and records nothing for a browser without the tracker’s cookie', function () {
    [$arrival] = landing('tag-4');

    test()->withCookie((string) config('games.visitor_cookie.name'), PRESENCE_BROWSER)
        ->post(route('traffic.signal'), ['signal' => 'presence', 'arrival' => $arrival, 'tz' => str_repeat('x', 65)])
        ->assertSessionHasErrors('tz');

    // Cookies set for one request stay for the next: this browser sends none.
    $this->defaultCookies = [];
    $this->post(route('traffic.signal'), ['signal' => 'presence', 'arrival' => $arrival, 'vis0' => '1'])->assertNoContent();

    expect(TrafficVisit::query()->sole()->seen_at)->toBeNull();
});

it('keeps what the first byte was made of whole beside it, from the earliest report that has one, and only words and numbers the page may send', function () {
    [$arrival] = landing('tag-first-byte');
    $parts = fn (): array => array_intersect_key(TrafficVisit::query()->sole()->detail->presence, array_flip(['ttfb_ms', 'nav_dns_ms', 'nav_connect_ms', 'nav_tls_ms', 'nav_wait_ms', 'server_ms', 'nav_protocol']));

    // A part past an hour is an hour; a protocol the page cannot name is left out.
    reportPresence($arrival, ['vis0' => '1', 'ttfb' => '400', 'ndns' => '40', 'ncon' => '450', 'ntls' => '220', 'nwait' => '9999999', 'nsrv' => '180', 'nproto' => 'spdy']);

    $first = ['ttfb_ms' => 400, 'nav_dns_ms' => 40, 'nav_connect_ms' => 450, 'nav_tls_ms' => 220, 'nav_wait_ms' => 3_600_000, 'server_ms' => 180];
    expect($parts())->toBe($first);

    // A later page of the visit, slower, and one a move brought in, with no first byte: neither changes any of it.
    reportPresence($arrival, ['vis0' => '1', 'ttfb' => '1600', 'ndns' => '0', 'ncon' => '0', 'ntls' => '0', 'nwait' => '1500', 'nsrv' => '900', 'nproto' => 'h2']);
    reportPresence($arrival, ['vis0' => '1', 'fcp' => '300']);

    expect($parts())->toBe($first);
});

it('keeps how fast the page came, each largest paint and slowest response whole from the report that has the larger, whatever order they came in', function () {
    [$arrival] = landing('tag-speed');
    $speed = fn (): array => array_intersect_key(TrafficVisit::query()->sole()->detail->presence, array_flip(['ttfb_ms', 'fcp_ms', 'lcp_ms', 'lcp_element', 'lcp_from', 'lcp_load_start_ms', 'lcp_load_end_ms', 'lcp_connect_ms', 'lcp_wait_ms', 'lcp_cache', 'inp_ms', 'inp_wait_ms', 'inp_run_ms', 'inp_draw_ms', 'inp_target', 'inp_kind']));

    // The heading first; a picture later. Words the page cannot send are left out, and a number past an hour is an hour.
    reportPresence($arrival, ['vis0' => '1', 'ttfb' => '900', 'fcp' => '1500', 'lcp' => '1500', 'lcpel' => 'text', 'lcpfrom' => 'elsewhere', 'inp' => '96', 'inpwait' => '50', 'inprun' => '30', 'inpdraw' => '16', 'inpel' => 'button feed-vote', 'inpkind' => 'pointer']);
    reportPresence($arrival, ['vis0' => '1', 'ttfb' => '900', 'fcp' => '1500', 'lcp' => '2600', 'lcpel' => 'image', 'lcpfrom' => 'media', 'lcps' => '1700', 'lcpe' => '2500', 'lcpconn' => '9999999', 'lcpwait' => '40', 'lcpcache' => 'network', 'inp' => '200', 'inpwait' => '150', 'inprun' => '30', 'inpdraw' => '20', 'inpkind' => 'key']);

    expect($speed())->toBe([
        'ttfb_ms' => 900, 'fcp_ms' => 1500, 'lcp_ms' => 2600, 'lcp_element' => 'image', 'lcp_from' => 'media', 'lcp_load_start_ms' => 1700, 'lcp_load_end_ms' => 2500, 'lcp_connect_ms' => 3_600_000, 'lcp_wait_ms' => 40, 'lcp_cache' => 'network',
        // A key on an element the page no longer had: the earlier response's target does not stay beside it.
        'inp_ms' => 200, 'inp_wait_ms' => 150, 'inp_run_ms' => 30, 'inp_draw_ms' => 20, 'inp_kind' => 'key',
    ]);

    // A report the browser sent earlier, come last: it changes neither.
    reportPresence($arrival, ['vis0' => '1', 'lcp' => '1500', 'lcpel' => 'text', 'inp' => '96', 'inpel' => 'button feed-vote', 'inpkind' => 'pointer']);

    expect($speed())->toMatchArray(['lcp_ms' => 2600, 'lcp_element' => 'image', 'inp_ms' => 200, 'inp_kind' => 'key'])->not->toHaveKey('inp_target');
});
