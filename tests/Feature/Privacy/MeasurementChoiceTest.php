<?php

use App\Models\Post;
use App\Models\TrafficSource;
use App\Models\TrafficVisit;
use App\Support\Privacy\MeasurementChoice;
use App\Support\Traffic\Capture\ArrivalToken;
use App\Support\Traffic\Capture\TrafficArrival;
use Carbon\CarbonImmutable;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-11-30 12:00:00');
});

it('turns measurement off for the browser and gives its visitor cookie back for the session alone', function () {
    $token = str_repeat('t', 40);

    $response = $this->withCookie((string) config('games.visitor_cookie.name'), $token)
        ->withCredentials()->postJson(route('pages.cookies.measurement'), ['measuring' => false])
        ->assertNoContent()
        ->assertCookie(MeasurementChoice::MEASUREMENT_COOKIE, 'off');

    $visitor = $response->getCookie((string) config('games.visitor_cookie.name'));

    expect($visitor->getValue())->toBe($token)
        ->and($visitor->getExpiresTime())->toBe(0)
        ->and($response->getCookie(MeasurementChoice::MEASUREMENT_COOKIE)->getExpiresTime())->toBe(CarbonImmutable::now()->addYear()->getTimestamp());
});

it('turns measurement back on, the visitor cookie lasting its year again', function () {
    $token = str_repeat('t', 40);

    $response = $this->withCookie((string) config('games.visitor_cookie.name'), $token)
        ->withCookie(MeasurementChoice::MEASUREMENT_COOKIE, 'off')
        ->withCredentials()->postJson(route('pages.cookies.measurement'), ['measuring' => true])
        ->assertNoContent()
        ->assertCookieExpired(MeasurementChoice::MEASUREMENT_COOKIE);

    $visitor = $response->getCookie((string) config('games.visitor_cookie.name'));

    expect($visitor->getValue())->toBe($token)
        ->and($visitor->getExpiresTime())->toBe(CarbonImmutable::now()->addMinutes((int) config('games.visitor_cookie.lifetime_minutes'))->getTimestamp());
});

it('gives a browser without a visitor cookie none for the choice', function () {
    $this->withCredentials()->postJson(route('pages.cookies.measurement'), ['measuring' => false])
        ->assertNoContent()
        ->assertCookie(MeasurementChoice::MEASUREMENT_COOKIE, 'off')
        ->assertCookieMissing((string) config('games.visitor_cookie.name'));
});

it('refuses a choice that is neither on nor off', function () {
    $this->withCredentials()->postJson(route('pages.cookies.measurement'), ['measuring' => 'maybe'])
        ->assertUnprocessable()
        ->assertCookieMissing(MeasurementChoice::MEASUREMENT_COOKIE);
});

it('records no visit to the site’s own pages for a browser that turned measurement off', function () {
    recordTraffic(site: true);

    $this->withCookie(MeasurementChoice::MEASUREMENT_COOKIE, 'off');
    clickOn('/')->assertOk()->assertDontSee('name="rg-arrival"', false);

    expect(TrafficVisit::query()->count())->toBe(0);
});

it('still records a paid click from a browser that turned measurement off, giving it a visitor cookie for the session alone', function () {
    recordTraffic();
    TrafficSource::factory()->create(['link_key' => 'pop']);

    $response = $this->withCookie(MeasurementChoice::MEASUREMENT_COOKIE, 'off')
        ->withHeaders(['User-Agent' => DESKTOP_CHROME_USER_AGENT, 'Accept-Language' => 'en'])
        ->get('/?rg_src=pop')
        ->assertOk();

    expect(TrafficVisit::query()->count())->toBe(1)
        ->and($response->getCookie((string) config('games.visitor_cookie.name'))->getExpiresTime())->toBe(0);
});

it('shows the cookie notice on the home page until it is dismissed, and on no other page', function () {
    $post = Post::factory()->published()->create();

    $this->get('/')->assertOk()->assertSee('data-testid="cookie-notice"', false);
    $this->get(route('posts.show', $post))->assertOk()->assertDontSee('data-testid="cookie-notice"', false);
    $this->get(route('pages.cookies'))->assertOk()->assertDontSee('data-testid="cookie-notice"', false)->assertSee('data-testid="cookie-settings"', false);

    $this->withUnencryptedCookie(MeasurementChoice::NOTICE_COOKIE, '1')
        ->get('/')->assertOk()->assertDontSee('data-testid="cookie-notice"', false);
});

it('gives the desktop sidebar its own cookie notice, right above its page links, and the phone menu none', function () {
    $post = Post::factory()->published()->create();

    $dom = livewireDom($this->get('/')->assertOk()->getContent());

    expect($dom->query('//*[@data-testid="cookie-notice-sidebar"]')->length)->toBe(1)
        ->and($dom->query('//aside[@data-testid="app-sidebar"]//*[@data-testid="cookie-notice-sidebar"]')->length)->toBe(1)
        ->and($dom->query('//aside[@data-testid="app-sidebar"]//*[@data-testid="cookie-notice-sidebar"]/parent::div/following-sibling::div[1]//a[contains(@href, "/contact")]')->length)->toBe(1);

    $this->get(route('posts.show', $post))->assertOk()->assertDontSee('data-testid="cookie-notice-sidebar"', false);
    $this->withUnencryptedCookie(MeasurementChoice::NOTICE_COOKIE, '1')
        ->get('/')->assertOk()->assertDontSee('data-testid="cookie-notice-sidebar"', false);
});

it('opens the Cookies page’s switch the way the browser left it', function () {
    $this->get(route('pages.cookies'))->assertSee('measuring: true', false);
    $this->withCookie(MeasurementChoice::MEASUREMENT_COOKIE, 'off')
        ->get(route('pages.cookies'))->assertSee('measuring: false', false);
});

it('still opens a game for a browser that turned measurement off, its visitor cookie for the session alone', function () {
    recordTraffic();
    $draft = publishableGameDraft();
    liveGame($draft);
    allowGames();

    $response = $this->withCookie(MeasurementChoice::MEASUREMENT_COOKIE, 'off')
        ->withHeaders(['User-Agent' => DESKTOP_CHROME_USER_AGENT, 'Accept-Language' => 'en'])
        ->get(route('games.play', $draft['game']->slug))
        ->assertOk();
    $visitor = $response->getCookie((string) config('games.visitor_cookie.name'));

    // The game's player took the arrival for its first call, as on any game page.
    expect(ArrivalToken::read(app(TrafficArrival::class)->take(), browserHashOf($visitor->getValue()), now()->getTimestamp())['route'] ?? null)->toBe('games.play')
        ->and($visitor->getExpiresTime())->toBe(0);
});

it('holds the Cookies page’s switch still while its choice is being saved', function () {
    $html = $this->get(route('pages.cookies'))->assertOk()->getContent();

    expect(livewireDom($html)->query('//input[@id="cookie-measurement"][@*[name()="x-bind:disabled"]="saving"]')->length)->toBe(1);
});
