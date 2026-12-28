<?php

use App\Enums\AuthTrigger;
use App\Enums\GameEventType;
use App\Enums\GameOnwardKind;
use App\Models\GameAttempt;
use App\Models\GameEvent;
use App\Models\Post;
use App\Models\TrafficSetting;
use App\Models\TrafficSource;
use App\Models\TrafficVisit;
use App\Models\TrafficVisitPost;
use App\Models\User;
use App\Support\Traffic\Capture\ArrivalToken;
use App\Support\Traffic\Capture\BotSignals;
use App\Support\Traffic\Capture\PresenceChecks;
use Illuminate\Foundation\Http\Events\RequestHandled;

/**
 * While Record site visits is on, the small script of a page that is no game
 * hands its arrival back once the page is in a real browser: on the feed, on
 * a post, and on each page a wire:navigate move brings in with a head of its
 * own — every token once, however often its page is shown.
 */
beforeEach(function () {
    recordTraffic(site: true);

    // The arrival each "opened" signal hands back, in the order they come.
    $this->arrivals = new ArrayObject;
    $this->app['events']->listen(RequestHandled::class, function (RequestHandled $event): void {
        if ($event->request->is('visit/signal') && $event->request->input('signal') === 'opened') {
            $this->arrivals[] = (string) $event->request->input('arrival');
        }
    });
});

/** The routes the arrivals handed back so far were printed on, read as the tracker reads them. */
function signalledRoutes(ArrayObject $arrivals): array
{
    $hash = TrafficVisit::query()->value('visitor_hash');

    return array_map(fn (string $token): ?string => ArrivalToken::read($token, (string) $hash, now()->getTimestamp())['route'] ?? null, $arrivals->getArrayCopy());
}

it('hands the arrival back on the feed, on a post and after a wire:navigate move, each once', function () {
    $author = User::factory()->create(['username' => 'beacon_author']);
    $post = Post::factory()->published()->for($author)->create(['title' => 'A post the beacon reads']);

    // As a desktop Chrome: a headless browser's own User-Agent reads as a crawler's, which leaves no unpaid visit.
    $page = visit('/')->withUserAgent(DESKTOP_CHROME_USER_AGENT);
    waitForScript($page, "document.querySelector('meta[name=\"rg-arrival\"]')?.dataset.sent === '1'");
    eventually(fn () => expect(TrafficVisit::query()->count())->toBe(1));

    expect(signalledRoutes($this->arrivals))->toBe(['feed'])
        ->and(TrafficVisit::query()->sole())->landing_key->toBe('feed')->game_id->toBeNull()->opened_at->not->toBeNull();

    navigatePageTo($page, route('posts.show', $post));
    eventually(fn () => expect(count($this->arrivals))->toBe(2));

    // The author's name moves to the profile by wire:navigate: no new document, a new head.
    $page->assertSee('A post the beacon reads');
    $page->script(<<<'JS'
        () => { setTimeout(() => document.querySelector('a[wire\\:navigate][href$="/u/beacon_author"]').click(), 0); return true; }
    JS);
    waitForScript($page, "location.pathname === '/u/beacon_author' && document.querySelector('[data-testid=\"profile-page\"]') !== null");
    eventually(fn () => expect(count($this->arrivals))->toBe(3));

    expect(signalledRoutes($this->arrivals))->toBe(['feed', 'posts.show', 'profile.show'])
        // One visit a session, whatever pages of the site it shows.
        ->and(TrafficVisit::query()->count())->toBe(1);

    // Back to the post: the page Livewire kept is shown again, with the token it already handed back.
    $page->script('() => { setTimeout(() => history.back(), 0); return true; }');
    waitForScript($page, "location.pathname === '/posts/{$post->id}'");
    // Half a second is far longer than the signal of a page already in takes to arrive.
    proveNothingHappensFor($page, 0.5, 'a second "opened" signal for the post');

    expect(count($this->arrivals))->toBe(3);
});

it('counts a post opened through its own page, and a copied link of it as its share', function () {
    $post = Post::factory()->published()->create(['title' => 'A post the reader shares']);

    $page = visit('/posts/'.$post->id)->withUserAgent(DESKTOP_CHROME_USER_AGENT);
    waitForScript($page, "document.querySelector('meta[name=\"rg-arrival\"]')?.dataset.sent === '1'");
    eventually(fn () => expect(TrafficVisitPost::query()->sole())->post_id->toBe($post->id)->views->toBe(1)->shared_at->toBeNull());

    // The copy button of the share dialog: the link is copied and the tracker told, the post naming itself.
    // A headless browser may not write to the clipboard: the write succeeds here as a person's browser lets it.
    $page->script("() => { Object.defineProperty(navigator.clipboard, 'writeText', { value: () => Promise.resolve() }); return true; }");
    $page->click('[data-testid="post-show-share-btn"]');
    $page->click('[data-testid="share-copy-link"]');
    waitForScript($page, "document.querySelector('[data-testid=\"copy-check\"]')?.offsetParent !== null");
    eventually(fn () => expect(TrafficVisitPost::query()->sole()->shared_at)->not->toBeNull());

    expect(TrafficVisit::query()->sole())->landing_key->toBe('posts.show');
});

it('puts the sign-up form a page shows on the visit that page makes, its signal waiting for the page’s own', function () {
    $page = visit('/register')->withUserAgent(DESKTOP_CHROME_USER_AGENT);
    waitForScript($page, "document.querySelector('meta[name=\"rg-arrival\"]')?.dataset.sent === '1'");

    eventually(fn () => expect(TrafficVisit::query()->sole())->game_id->toBeNull()->signup_form_at->not->toBeNull());
});

it('tells the tracker what opened the sign-in dialog, and that it showed the registration form once the email needed it', function () {
    $page = visit('/')->withUserAgent(DESKTOP_CHROME_USER_AGENT);
    waitForScript($page, "document.querySelector('meta[name=\"rg-arrival\"]')?.dataset.sent === '1'");
    eventually(fn () => expect(TrafficVisit::query()->sole()->opened_at)->not->toBeNull());

    // Sign up opens the email first: a sign-in form, not yet the registration form.
    $page->click('[data-testid="header-register-link"]');

    eventually(fn () => expect(TrafficVisit::query()->sole())
        ->auth_trigger->toBe(AuthTrigger::HeaderSignup)
        ->signup_form_at->not->toBeNull());
    expect(TrafficVisit::query()->sole()->register_form_at)->toBeNull();

    continueWithEmail($page, 'beacon.newcomer@example.test', 'register');

    eventually(fn () => expect(TrafficVisit::query()->sole())
        ->register_form_at->not->toBeNull()
        ->auth_trigger->toBe(AuthTrigger::HeaderSignup));
    $page->assertNoJavaScriptErrors();
});

it('names the post the sign-in dialog opens on, crediting the game that sent the browser there', function () {
    $post = Post::factory()->published()->create(['title' => 'A post a guest tries to vote on']);

    $page = visit('/posts/'.$post->id)->withUserAgent(DESKTOP_CHROME_USER_AGENT);
    waitForScript($page, "document.querySelector('meta[name=\"rg-arrival\"]')?.dataset.sent === '1'");
    $hash = eventually(fn () => expect(TrafficVisit::query()->sole()->visitor_hash)->toBeString()->value);
    // The play of this browser whose result sent it to the post a minute ago.
    $sent = GameAttempt::factory()->completed()->create(['visitor_hash' => $hash, 'onward_kind' => GameOnwardKind::Post, 'onward_post_id' => $post->id, 'onward_at' => now()->subMinute()]);

    // A guest's vote is refused, and the refusal opens the dialog.
    $page->click("[data-testid=\"post-upvote-button-{$post->id}\"]");

    eventually(fn () => expect(GameEvent::query()->where('type', GameEventType::PostSignInForm)->pluck('attempt_id')->all())->toBe([$sent->id]));
});

it('measures an arriving page in the browser: on screen, used, and what the headless browser it runs in gives away', function () {
    recordTraffic()->forceFill(['presence_enabled' => true])->save();
    TrafficSetting::refreshCaptureFlags();
    TrafficSource::factory()->create(['link_key' => 'exo']);

    $page = visit('/?rg_src=exo&cid=tag-presence')->withUserAgent(DESKTOP_CHROME_USER_AGENT);
    waitForScript($page, "document.querySelector('meta[name=\"rg-presence\"]') !== null");
    // Once the page has painted: the browser names no largest paint for a page used before it.
    $page->script('() => new Promise((painted) => new PerformanceObserver(() => painted(true)).observe({ type: "largest-contentful-paint", buffered: true }))');
    // A key the browser itself presses, which does nothing on the page but keep it busy for a while: a slow response.
    // A bare 'body' would be read as text to find, and waited for.
    $page->script('() => { document.addEventListener("keydown", () => { const from = performance.now(); while (performance.now() - from < 120) {} }); return true; }');
    $page->keys('html > body', 'Shift');

    eventually(fn () => expect(TrafficVisit::query()->sole())->seen_at->not->toBeNull()->engaged_at->not->toBeNull()->detail->presence->toHaveKey('inp_ms'), timeoutSeconds: 20);
    $visit = TrafficVisit::query()->sole();

    expect($visit->detail->presence)->toHaveKeys(['visible_at_start', 'to_load_ms', 'to_input_ms', 'input_kind', 'graphics', 'platform', 'screen_width', 'window_width', 'time_zone', 'ttfb_ms', 'fcp_ms', 'lcp_ms', 'lcp_element'])
        // What the first byte was made of, the server's part read from its own Server-Timing; plain HTTP here, so no encryption.
        ->and($visit->detail->presence)->toHaveKeys(['nav_dns_ms', 'nav_connect_ms', 'nav_wait_ms', 'server_ms', 'nav_protocol'])->not->toHaveKey('nav_tls_ms')
        ->and($visit->detail->presence['input_kind'])->toBe('key')
        ->and($visit->detail->presence)->inp_ms->toBeGreaterThanOrEqual(120)->inp_kind->toBe('key')->inp_target->toStartWith('body')
        // Playwright's Chromium says it is driven: WebDriver, or BotD naming it.
        ->and($visit->quality_flags & (PresenceChecks::WEBDRIVER | PresenceChecks::AUTOMATION))->not->toBe(0)
        // Opened as a page, with every header a browser sends; its hints are the Chromium it is, not the Windows Chrome its User-Agent names.
        ->and($visit->bot_flags & (BotSignals::NOT_A_PAGE | BotSignals::NO_BROWSER_HEADERS | BotSignals::HINTS_MISMATCH))->toBe(BotSignals::HINTS_MISMATCH);
});

it('measures a page a wire:navigate move brings in on its own, and never puts what happens on it on the page before', function () {
    recordTraffic(site: true)->forceFill(['presence_enabled' => true])->save();
    TrafficSetting::refreshCaptureFlags();
    TrafficSource::factory()->create(['link_key' => 'exo']);
    User::factory()->create(['username' => 'presence_author']);
    // Each presence report's arrival token and what it says, in the order they come.
    $reports = new ArrayObject;
    $this->app['events']->listen(RequestHandled::class, function (RequestHandled $event) use ($reports): void {
        if ($event->request->is('visit/signal') && $event->request->input('signal') === 'presence') {
            $reports[] = $event->request->only(['arrival', 'tvis', 'ins', 'inkind']);
        }
    });
    $reportsOf = fn (string $arrival): array => array_values(array_filter($reports->getArrayCopy(), fn (array $report): bool => $report['arrival'] === $arrival));

    $page = visit('/?rg_src=exo&cid=tag-moved')->withUserAgent(DESKTOP_CHROME_USER_AGENT);
    waitForScript($page, "document.querySelector('meta[name=\"rg-presence\"]') !== null");
    $landing = (string) $page->script("() => document.querySelector('meta[name=\"rg-arrival\"]').content");
    eventually(fn () => expect(TrafficVisit::query()->sole())->seen_at->not->toBeNull());

    // A move the page's own script makes, so nothing on the landing page is touched, clicked or typed.
    $page->script("() => { setTimeout(() => window.Livewire.navigate('/u/presence_author'), 0); return true; }");
    waitForScript($page, "location.pathname === '/u/presence_author' && document.querySelector('[data-testid=\"profile-page\"]') !== null");
    $moved = (string) $page->script("() => document.querySelector('meta[name=\"rg-arrival\"]').content");
    $page->keys('html > body', 'Shift');

    // The key is the profile page's: its own report says so, under its own token.
    eventually(fn () => expect(collect($reportsOf($moved))->contains(fn (array $report): bool => (int) ($report['ins'] ?? 0) > 0 && ($report['inkind'] ?? null) === 'key'))->toBeTrue());

    expect($moved)->not->toBe($landing)
        // On screen as it came in, seconds after the window opened: its time counts from its own start.
        ->and((int) $reportsOf($moved)[0]['tvis'])->toBeLessThan(1000)
        // The paid click the landing page arrived on was on screen, and was never used: the key came on the next page.
        ->and(TrafficVisit::query()->where('source_id', '!=', null)->sole()->engaged_at)->toBeNull();
});
