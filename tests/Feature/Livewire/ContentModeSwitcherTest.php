<?php

use App\Enums\ContentRating;
use App\Enums\FeedContentMode;
use App\Livewire\Feed\ContentModeSwitcher;
use App\Livewire\Feed\FeedPage;
use App\Models\Post;
use App\Models\User;
use App\Support\Feed\ContentModePreference;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Cookie;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/**
 * Which posts a visitor's feed shows when its address does not say: what
 * they chose in a switcher — kept in this browser's cookie and, for a
 * member, on their account — else the site's default. A link with ?mode=
 * outranks it and is kept too; signing in brings the account's choice to
 * the browser, or the browser's to an account that has none.
 */
function contentModeFeedPosts(): void
{
    foreach (['Rated SFW' => ContentRating::Sfw, 'Rated NSFW' => ContentRating::Nsfw, 'Not rated yet' => ContentRating::Unknown] as $title => $rating) {
        Post::factory()->published()->create(['title' => $title, 'content_rating' => $rating]);
    }
}

/** The content mode cookie this request queued, or null. */
function queuedContentMode(): ?string
{
    return Cookie::queued(ContentModePreference::COOKIE)?->getValue();
}

beforeEach(fn () => Cookie::flushQueuedCookies());

it('shows the mode the visitor chose, from this browser before their account, else the site\'s default', function (?string $cookie, string|false|null $account, string $shown) {
    $user = $account === false ? null : User::factory()->create(['content_mode' => $account]);
    $test = $cookie === null ? Livewire::withoutLazyLoading() : Livewire::withCookie(ContentModePreference::COOKIE, $cookie);

    ($user === null ? $test : $test->actingAs($user))->test(ContentModeSwitcher::class)->assertSet('mode', $shown);
})->with([
    'a guest who chose nothing' => [null, false, 'nsfw'],
    'a guest who chose' => ['sfw', false, 'sfw'],
    'a guest with a cookie that is no mode' => ['everything', false, 'nsfw'],
    'a member who chose' => [null, 'all', 'all'],
    'a member who chose nothing' => [null, null, 'nsfw'],
    'this browser over the account' => ['sfw', 'all', 'sfw'],
]);

it('follows the site\'s default for a visitor who chose nothing', function () {
    config(['feed.content_mode' => 'all']);

    Livewire::test(ContentModeSwitcher::class)->assertSet('mode', 'all');
});

it('keeps a guest\'s choice in this browser for a year, and tells the page', function () {
    Livewire::test(ContentModeSwitcher::class)
        ->call('setContentMode', 'sfw')
        ->assertSet('mode', 'sfw')
        ->assertDispatched('content-mode-changed', mode: 'sfw');

    $cookie = Cookie::queued(ContentModePreference::COOKIE);

    expect($cookie?->getValue())->toBe('sfw')
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('lax')
        ->and($cookie->getExpiresTime())->toBeGreaterThan(now()->addDays(364)->getTimestamp());
});

it('keeps a member\'s choice in this browser and on their account', function () {
    $user = User::factory()->create(['content_mode' => null]);

    Livewire::actingAs($user)->test(ContentModeSwitcher::class)->call('setContentMode', 'all');

    expect($user->refresh()->content_mode)->toBe('all')
        ->and(queuedContentMode())->toBe('all');
});

it('changes nothing for something that is no mode', function (mixed $mode) {
    $user = User::factory()->create(['content_mode' => 'sfw']);

    Livewire::actingAs($user)->test(ContentModeSwitcher::class)
        ->call('setContentMode', $mode)
        ->assertSet('mode', 'sfw')
        ->assertNotDispatched('content-mode-changed');

    expect($user->refresh()->content_mode)->toBe('sfw')
        ->and(queuedContentMode())->toBeNull();
})->with([
    'no mode' => ['neon'],
    'nothing' => [''],
    'null' => [null],
    'a list' => [['sfw']],
]);

it('shows a mode chosen in another switcher on the page, and nothing else', function () {
    Livewire::test(ContentModeSwitcher::class, ['layout' => 'menu'])
        ->dispatch('content-mode-changed', mode: 'sfw')->assertSet('mode', 'sfw')
        ->dispatch('content-mode-changed', mode: 'neon')->assertSet('mode', 'sfw');
});

it('marks the mode shown, in the header\'s menu and side by side', function (string $layout, string $pressed) {
    Livewire::withCookie(ContentModePreference::COOKIE, 'sfw')
        ->test(ContentModeSwitcher::class, ['layout' => $layout])
        ->assertSeeHtmlInOrder([$pressed.'="true"'])
        ->assertSee('data-testid="content-mode-'.($layout === 'menu' ? 'option' : 'choice').'-sfw"', false);
})->with([
    'the header\'s' => ['header', 'aria-pressed'],
    'the drawer\'s' => ['compact', 'aria-pressed'],
    'side by side' => ['menu', 'aria-pressed'],
]);

it('shows a feed without ?mode= by the visitor\'s choice, a guest\'s and a member\'s', function (Closure $visit, array $seen, array $unseen) {
    contentModeFeedPosts();

    $page = $visit($this)->assertOk();

    foreach ($seen as $title) {
        $page->assertSee($title);
    }

    foreach ($unseen as $title) {
        $page->assertDontSee($title);
    }
})->with([
    'a guest who chose SFW' => [fn ($test) => $test->withCookie(ContentModePreference::COOKIE, 'sfw')->get('/'), ['Rated SFW'], ['Rated NSFW', 'Not rated yet']],
    'a guest who chose all' => [fn ($test) => $test->withCookie(ContentModePreference::COOKIE, 'all')->get('/'), ['Rated SFW', 'Rated NSFW', 'Not rated yet'], []],
    'a member who chose SFW' => [fn ($test) => $test->actingAs(User::factory()->create(['content_mode' => 'sfw']))->get('/'), ['Rated SFW'], ['Rated NSFW', 'Not rated yet']],
    'a link\'s ?mode= over the choice' => [fn ($test) => $test->withCookie(ContentModePreference::COOKIE, 'sfw')->get('/?mode=nsfw'), ['Rated NSFW', 'Not rated yet'], ['Rated SFW']],
]);

it('keeps the mode a link asked for in this browser, so the visitor stays in it, and nothing for one that is no mode', function () {
    $this->get('/?mode=sfw')->assertOk()->assertCookie(ContentModePreference::COOKIE, 'sfw');

    Cookie::flushQueuedCookies();

    $this->get('/?mode=whatever')->assertOk()->assertCookieMissing(ContentModePreference::COOKIE);
});

it('keeps the mode a link to any page asked for, not only the feed\'s, so the feed opened next shows it', function () {
    $this->withCookie(ContentModePreference::COOKIE, 'nsfw')->get('/about?mode=SFW')
        ->assertOk()
        ->assertSee('aria-label="Show: SFW"', false)
        ->assertCookie(ContentModePreference::COOKIE, 'sfw');

    Cookie::flushQueuedCookies();

    $this->withCookie(ContentModePreference::COOKIE, 'nsfw')->get('/about?mode=whatever')
        ->assertOk()
        ->assertCookieMissing(ContentModePreference::COOKIE);
});

it('marks in the header the mode a link asked for, over the one this browser kept', function () {
    $this->withCookie(ContentModePreference::COOKIE, 'nsfw')->get('/?mode=sfw')
        ->assertSee('data-testid="header-content-mode"', false)
        ->assertSee('aria-label="Show: SFW"', false);
});

it('reads a mode in any case and spacing, and nothing else, a list included', function () {
    expect(FeedContentMode::tryFromInput(' SFW '))->toBe(FeedContentMode::Sfw)
        ->and(FeedContentMode::tryFromInput('all'))->toBe(FeedContentMode::All)
        ->and(FeedContentMode::tryFromInput('neon'))->toBeNull()
        ->and(FeedContentMode::tryFromInput(['sfw']))->toBeNull()
        ->and(FeedContentMode::tryFromInput(null))->toBeNull();
});

it('answers a page whose ?mode= is a list as one without it', function (string $path) {
    $this->get($path)->assertOk()->assertCookieMissing(ContentModePreference::COOKIE);
})->with(['the feed' => ['/?mode[]=sfw'], 'another page' => ['/about?mode[]=sfw']]);

it('fixes the mode a feed shows when it opens, so a choice made in another tab waits for the next page', function () {
    contentModeFeedPosts();

    $page = Livewire::withCookie(ContentModePreference::COOKIE, 'sfw')->test(FeedPage::class)
        ->assertSet('preferredMode', 'sfw')
        ->assertSee('Rated SFW')
        ->assertDontSee('Rated NSFW');

    expect(fn () => $page->set('preferredMode', 'all'))->toThrow(CannotUpdateLockedPropertyException::class);
});

it('follows a switcher on the page, dropping a ?mode= from its address', function () {
    contentModeFeedPosts();

    Livewire::withCookie(ContentModePreference::COOKIE, 'nsfw')->withQueryParams(['mode' => 'sfw'])->test(FeedPage::class)
        ->assertSet('mode', 'sfw')
        // The address's mode is the visitor's from here on, on this page too.
        ->assertSet('preferredMode', 'sfw')
        ->dispatch('content-mode-changed', mode: 'all')
        ->assertSet('mode', '')
        ->assertSet('preferredMode', 'all')
        ->assertSee('Rated NSFW')
        ->assertSee('Rated SFW')
        ->dispatch('content-mode-changed', mode: 'neon')
        ->assertSet('preferredMode', 'all');
});

it('offers the switcher in the header and the drawer, to guests and members, and in the account\'s settings', function () {
    $this->get('/')->assertSee('data-testid="header-content-mode"', false)->assertSee('data-testid="mobile-nav-content-mode"', false);

    $user = User::factory()->create(['content_mode' => 'all']);

    $this->actingAs($user)->get('/')->assertSee('data-testid="header-content-mode"', false);
    $this->actingAs($user)->get(route('profile.edit'))
        ->assertOk()
        ->assertSee('data-testid="content-mode-settings"', false)
        ->assertSee(__('ui.content_mode.title'));
});

it('brings to the browser, at sign-in, the mode the account chose', function () {
    $user = User::factory()->create(['content_mode' => 'sfw']);

    $this->withCookie(ContentModePreference::COOKIE, 'all')
        ->post('/login', ['email' => $user->email, 'password' => 'password'] + authModalFields('login', '/'))
        ->assertCookie(ContentModePreference::COOKIE, 'sfw');

    expect($user->refresh()->content_mode)->toBe('sfw');
});

it('shows the account\'s mode on the very page a remember-me sign-in happens on, over the mode this browser had', function () {
    contentModeFeedPosts();
    $user = User::factory()->create(['content_mode' => 'sfw']);
    request()->cookies->set(ContentModePreference::COOKIE, 'all');

    // The sign-in the remember-me cookie makes as the page opens.
    event(new Login('web', $user, true));

    expect(app(ContentModePreference::class)->current(request(), $user))->toBe(FeedContentMode::Sfw)
        ->and(queuedContentMode())->toBe('sfw');
});

it('keeps the three a group of buttons the switcher shows and hides, and goes back to it on Escape', function () {
    $html = Livewire::test(ContentModeSwitcher::class)->html();

    expect($html)->toContain('x-bind:aria-expanded')
        ->toContain('aria-controls=')
        ->toContain('role="group"')
        ->not->toContain('role="menu"')
        ->not->toContain('menuitemradio')
        // Taken before the drawer's own Escape, which would close the drawer around it.
        ->toContain('x-on:keydown.escape.window.capture="if (open) { open = false; $event.stopPropagation(); $refs.toggle.focus() }"');
});

it('gives an account that chose none, at sign-in, the mode this browser has', function () {
    $user = User::factory()->create(['content_mode' => null]);

    $this->withCookie(ContentModePreference::COOKIE, 'sfw')
        ->post('/login', ['email' => $user->email, 'password' => 'password'] + authModalFields('login', '/'));

    expect($user->refresh()->content_mode)->toBe('sfw');
});

it('chooses nothing at sign-in when neither the account nor the browser has', function () {
    $user = User::factory()->create(['content_mode' => null]);

    $this->post('/login', ['email' => $user->email, 'password' => 'password'] + authModalFields('login', '/'))
        ->assertCookieMissing(ContentModePreference::COOKIE);

    expect($user->refresh()->content_mode)->toBeNull();
});
