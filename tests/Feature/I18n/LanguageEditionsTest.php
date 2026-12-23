<?php

use App\Enums\PushDeliveryStatus;
use App\Models\Comment;
use App\Models\GameAttempt;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Notifications\EmailAddressChangedNotification;
use App\Notifications\PostCommentedNotification;
use App\Support\Locale\LanguagePrefix;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Facades\URL;
use Laravel\Socialite\Facades\Socialite;
use Livewire\Mechanisms\FrontendAssets\FrontendAssets;
use Livewire\Mechanisms\HandleComponents\CorruptComponentPayloadException;

/**
 * Language editions (docs/architecture/language-editions.md): `/de/…` is the
 * German edition of the site, its links keep the prefix, and the interface
 * is the visitor's own language — the one they chose, or the edition's for a
 * visitor who never chose. Nothing redirects by language, entering an edition
 * saves nothing, and the whole of it is behind a Project settings switch that
 * is off until an administrator turns it on.
 *
 * Roles, not languages: the edition, the language a visitor saved, the one
 * they choose next and one the project withholds come from config.
 */
beforeEach(function () {
    [$this->edition, $this->saved] = twoTranslatedLocales();
    [, , $this->chosen, $this->withheld] = translatedLocales();
    offerLocales([$this->edition, $this->saved, $this->chosen]);
    allowLanguageEditions();
});

/**
 * Every address a page links to, posts to or loads, as the HTML writes it.
 *
 * @return list<string>
 */
function addressesOn(string $html): array
{
    preg_match_all('/(?:href|action|src)="([^"]+)"/', $html, $found);

    return array_values(array_unique(array_map(html_entity_decode(...), $found[1])));
}

/** Whether an address is at a language's prefix on this site: `/de`, `/de/…`. */
function isAtPrefix(string $address, string $locale): bool
{
    return $address === url('/'.$locale) || str_starts_with($address, url('/'.$locale).'/') || str_starts_with($address, url('/'.$locale).'?');
}

/** The route table cached and loaded the way `route:cache` leaves it in production (CompiledRouteCollection). */
function cacheRoutesAsProductionDoes(): void
{
    $router = app('router');
    $routes = $router->getRoutes();
    $routes->refreshNameLookups();
    $routes->refreshActionLookups();

    foreach ($routes as $route) {
        $route->prepareForSerialization();
    }

    $router->setCompiledRoutes($routes->compile());
}

/**
 * The path a page's Livewire components are updated through, as the page's
 * script config names it (`@livewireScriptConfig`).
 */
function livewireUpdatePathOn(string $html): string
{
    preg_match('/window\.livewireScriptConfig = (\{.*?\});<\/script>/s', $html, $config);
    $uri = json_decode($config[1] ?? '{}', true)['uri'] ?? null;

    expect($uri)->toBeString('the page names no Livewire update address');

    return (string) parse_url($uri, PHP_URL_PATH);
}

// The switch ----------------------------------------------------------------------------------------------------------

it('is off on an installation until an administrator switches it on', function () {
    expect(app(ProjectSettingsManager::class)->defaults()['feature_flags'][LanguagePrefix::SWITCH])->toBeFalse();

    allowLanguageEditions(false);

    expect(app(LanguagePrefix::class)->switchedOn())->toBeFalse();
});

it('sends every prefixed address to the plain one for now while the switch is off', function () {
    allowLanguageEditions(false);
    $post = Post::factory()->published()->create();

    $this->get("/{$this->edition}/")->assertStatus(302)->assertRedirect('/');
    $this->get("/{$this->edition}")->assertStatus(302)->assertRedirect('/');
    $this->get("/{$this->edition}/posts/{$post->id}?y=1")->assertStatus(302)->assertRedirect("/posts/{$post->id}?y=1");
    $this->get('/en/about')->assertStatus(302)->assertRedirect('/about');
});

it('puts a prefix on no link while the switch is off', function () {
    allowLanguageEditions(false);
    $post = Post::factory()->published()->create();
    $post->comments()->create(['user_id' => User::factory()->create()->id, 'body' => 'First!']);

    foreach (['/', "/posts/{$post->id}", '/about', '/login'] as $page) {
        $html = $this->withHeaders(acceptLanguage($this->edition))->get($page)->assertOk()->getContent();

        foreach ([$this->edition, $this->saved, $this->chosen] as $locale) {
            expect(array_filter(addressesOn($html), fn (string $address): bool => isAtPrefix($address, $locale)))->toBe([], "{$page} links to a {$locale} prefix");
        }

        expect($html)->not->toContain(LanguagePrefix::MEMO);
    }

    $this->from('/about?x=1')->post('/locale', ['locale' => $this->chosen])->assertRedirect(url('/about?x=1'));
});

// An edition's pages ---------------------------------------------------------------------------------------------------

it('serves the home page and a post at an edition\'s prefix', function () {
    $post = Post::factory()->published()->create();

    $this->get("/{$this->edition}")->assertOk();
    $this->get("/{$this->edition}/")->assertOk();
    $this->get("/{$this->edition}/posts/{$post->id}")->assertOk();
});

it('serves an edition entirely in its language to a visitor who never chose one, whatever their browser asks for', function (array $browser) {
    $post = Post::factory()->published()->create();

    $page = $this->withHeaders($browser)->get("/{$this->edition}/posts/{$post->id}")->assertOk();

    expect(app()->getLocale())->toBe($this->edition)
        ->and($page->getContent())->toContain('<html lang="'.$this->edition.'"')
        ->toContain(e(trans('ui.nav.open_menu', [], $this->edition)))
        ->not->toContain(e(trans('ui.nav.open_menu', [], 'en')));
})->with([
    'a newcomer whose browser asks for another language' => fn () => acceptLanguage(twoTranslatedLocales()[1]),
    'a crawler that asks for none' => fn () => noBrowserLanguage(),
]);

it('serves an edition in the language a signed-in member chose, keeps the edition, and leaves their choice as it was', function () {
    $member = User::factory()->create(['locale' => $this->saved]);

    $page = $this->actingAs($member)->withHeaders(acceptLanguage($this->edition))->get("/{$this->edition}/about")->assertOk();

    expect(app()->getLocale())->toBe($this->saved)
        ->and($page->getContent())->toContain('<html lang="'.$this->saved.'"')
        ->toContain(e(trans('ui.nav.open_menu', [], $this->saved)))
        ->toContain('href="'.url("/{$this->edition}/privacy").'"')
        ->and($member->fresh()->locale)->toBe($this->saved);

    $page->assertCookieMissing('locale')->assertSessionMissing('locale');
});

it('serves an edition in the language a guest chose earlier, by session or cookie, and saves nothing for it', function (string $kept) {
    $request = $kept === 'session' ? $this->withSession(['locale' => $this->saved]) : $this->withCookie('locale', $this->saved);

    $page = $request->withHeaders(noBrowserLanguage())->get("/{$this->edition}/about")->assertOk();

    expect(app()->getLocale())->toBe($this->saved)
        ->and($page->getContent())->toContain('<html lang="'.$this->saved.'"')->toContain('href="'.url("/{$this->edition}/privacy").'"');

    $page->assertCookieMissing('locale');

    if ($kept === 'session') {
        $page->assertSessionHas('locale', $this->saved);
    } else {
        $page->assertSessionMissing('locale');
    }
})->with(['session', 'cookie']);

it('serves a plain address in the visitor\'s own language, its links plain, as before', function () {
    $post = Post::factory()->published()->create();

    $html = $this->withHeaders(acceptLanguage($this->saved))->get("/posts/{$post->id}")->assertOk()->getContent();

    expect(app()->getLocale())->toBe($this->saved)
        ->and($html)->toContain('href="'.url("/u/{$post->user->username}").'"')
        ->and(array_filter(addressesOn($html), fn (string $address): bool => isAtPrefix($address, $this->edition)))->toBe([]);
});

it('names the plain address in its one canonical link and share card, and shares a post plain', function () {
    $post = Post::factory()->published()->create();

    foreach (["/{$this->edition}/about" => url('/about'), "/{$this->edition}" => url('/'), "/{$this->edition}/posts/{$post->id}" => url("/posts/{$post->id}")] as $address => $plain) {
        $html = $this->get($address)->assertOk()->getContent();

        expect(substr_count($html, 'rel="canonical"'))->toBe(1, "{$address} names one canonical address")
            ->and($html)->toContain('<link rel="canonical" href="'.$plain.'">')
            ->toContain('<meta property="og:url" content="'.$plain.'">');
    }

    $this->get("/{$this->edition}/posts/{$post->id}")->assertSee('value="'.url("/posts/{$post->id}").'"', false);
});

// Redirects ------------------------------------------------------------------------------------------------------------

it('sends the default language\'s prefix to the plain address for good, its query kept', function () {
    $this->get('/en/about?y=1&a=2')->assertStatus(301)->assertRedirect('/about?y=1&a=2');
    $this->get('/en')->assertStatus(301)->assertRedirect('/');
    $this->get('/en/')->assertStatus(301)->assertRedirect('/');
});

it('sends a language the project does not offer to the plain address for now, and finds nothing at a code that is no language', function () {
    $this->get("/{$this->withheld}/about?x=1")->assertStatus(302)->assertRedirect('/about?x=1');
    $this->get('/xx/about')->assertNotFound();
});

it('keeps a redirect away from a prefix on the site\'s own host, whatever follows the prefix', function (string $address) {
    $redirects = function (string $address, int $status): void {
        $response = sentAsTheServerHandsItOver($address)->assertStatus($status);
        $location = (string) $response->headers->get('Location');

        expect(parse_url($location, PHP_URL_HOST))->toBe(parse_url((string) config('app.url'), PHP_URL_HOST))
            ->and($location)->toStartWith(rtrim((string) config('app.url'), '/').'/');
    };

    // The default language's prefix, for good.
    $redirects('/en'.$address, 301);
    // A language the project does not offer, for now.
    $redirects("/{$this->withheld}".$address, 302);

    // An edition's: no page there, and nowhere else either.
    sentAsTheServerHandsItOver("/{$this->edition}".$address)->assertNotFound();

    // Every prefix while the switch is off.
    allowLanguageEditions(false);
    $redirects("/{$this->edition}".$address, 302);
})->with([
    'a second slash' => ['//evil.com'],
    'a second slash with a query' => ['//evil.com?a=b'],
    'encoded slashes' => ['/%2F%2Fevil'],
    'a backslash' => ['/\\evil.com'],
    'an address' => ['/https://evil.com'],
]);

it('takes no code written otherwise for a prefix', function (string $address) {
    $this->get($address)->assertNotFound();
})->with([
    'in capitals' => fn () => '/'.strtoupper(twoTranslatedLocales()[0]).'/about',
    'with a region' => fn () => '/'.twoTranslatedLocales()[0].'-AT/about',
]);

it('sends nobody anywhere by their language: an edition answers whoever asks', function () {
    $this->actingAs(User::factory()->create(['locale' => $this->saved]))->withHeaders(acceptLanguage($this->chosen))
        ->get("/{$this->edition}/about")->assertOk();
    $this->withCookie('locale', 'en')->get("/{$this->edition}/about")->assertOk();
});

/** Request forgery checked as outside the tests, where Laravel lets every test request through. */
function checkRequestForgery(): void
{
    app()->instance(PreventRequestForgery::class, new class(app(), app('encrypter')) extends PreventRequestForgery
    {
        protected function runningUnitTests(): bool
        {
            return false;
        }
    });
}

it('signs a member out from a page drawn at an edition since switched off, or withdrawn, and only with the page\'s token', function (Closure $withdraw, string $address) {
    checkRequestForgery();
    $this->actingAs(User::factory()->create());
    $withdraw($this);
    $address = str_replace(['{edition}', '{withheld}'], [$this->edition, $this->withheld], $address);

    // A form sent from another site has no token of the session's: refused, and nobody signed out.
    $this->withSession(['_token' => 'the-page-token'])->post($address)->assertStatus(419);
    $this->assertAuthenticated();

    $this->withSession(['_token' => 'the-page-token'])->post($address, ['_token' => 'the-page-token'])->assertRedirect(url('/'));
    $this->assertGuest();
})->with([
    'language editions switched off' => [fn ($test) => allowLanguageEditions(false), '/{edition}/logout'],
    'its language withdrawn' => [fn ($test) => offerLocales([$test->saved]), '/{edition}/logout'],
    'the default language\'s prefix' => [fn ($test) => null, '/en/logout'],
    'a language never offered' => [fn ($test) => null, '/{withheld}/logout'],
]);

it('signs a member in from an edition\'s form sent after its language was withdrawn', function () {
    $member = User::factory()->create();
    offerLocales([$this->saved]);

    $this->post("/{$this->edition}/login", ['email' => $member->email, 'password' => 'password'])->assertRedirect();

    $this->assertAuthenticatedAs($member);
});

it('finds no page at a withdrawn edition\'s address for a form whose route takes no prefix, and redirects no form', function () {
    allowLanguageEditions(false);

    $this->post("/{$this->edition}/locale", ['locale' => $this->saved])->assertNotFound();
    $this->post("/{$this->edition}/visit/signal")->assertNotFound();
    // A page asked for, not a form sent, is still led to the plain address.
    $this->get("/{$this->edition}/about")->assertRedirect('/about');
});

// The language switcher ------------------------------------------------------------------------------------------------

it('moves a reader of an edition to the same page in the chosen language\'s edition, and saves the choice', function () {
    $response = $this->from(url("/{$this->edition}/about?x=1"))->post('/locale', ['locale' => $this->chosen])
        ->assertRedirect(url("/{$this->chosen}/about?x=1"))
        ->assertCookie('locale', $this->chosen)
        ->assertSessionHas('locale', $this->chosen);

    $this->from(url("/{$this->edition}"))->post('/locale', ['locale' => $this->chosen])->assertRedirect(url("/{$this->chosen}"));

    // English's edition is the plain address.
    $this->from(url("/{$this->edition}/about?x=1"))->post('/locale', ['locale' => 'en'])->assertRedirect(url('/about?x=1'));

    expect($response->status())->toBe(302);
});

it('saves the choice of a signed-in member on an edition\'s page, as anywhere', function () {
    $member = User::factory()->create(['locale' => $this->saved]);

    $this->actingAs($member)->from(url("/{$this->edition}/about"))->post('/locale', ['locale' => $this->chosen])
        ->assertRedirect(url("/{$this->chosen}/about"));

    expect($member->fresh()->locale)->toBe($this->chosen);
});

it('keeps a plain address plain when the language is switched', function () {
    $this->from(url('/about?x=1'))->post('/locale', ['locale' => $this->chosen])->assertRedirect(url('/about?x=1'))->assertCookie('locale', $this->chosen);
    $this->from(url('/'))->post('/locale', ['locale' => $this->chosen])->assertRedirect(url('/'));
});

// Links and Livewire ---------------------------------------------------------------------------------------------------

it('keeps the edition on the links its page draws, and leaves machine endpoints and assets where they are', function () {
    $post = Post::factory()->published()->create();

    $html = $this->get("/{$this->edition}/posts/{$post->id}")->assertOk()->getContent();

    expect($html)->toContain('href="'.url("/{$this->edition}/u/{$post->user->username}").'"')
        ->toContain('href="'.url("/{$this->edition}/about").'"')
        ->toContain('href="'.url("/{$this->edition}/login").'"')
        ->toContain('action="'.url('/locale').'"')
        ->toContain('href="'.url("/posts/{$post->id}/share/x").'"')
        ->not->toContain(url("/{$this->edition}/build/"))
        ->not->toContain(url("/{$this->edition}/livewire"))
        ->not->toContain(url("/{$this->edition}/site.webmanifest"));
});

it('signs a member in from an edition\'s sign-in form and keeps them in the edition', function () {
    $member = User::factory()->create(['locale' => $this->saved]);

    $this->get("/{$this->edition}/login")->assertOk()->assertSee('action="'.url("/{$this->edition}/login").'"', false);
    $this->post("/{$this->edition}/login", ['email' => $member->email, 'password' => 'password'])
        ->assertRedirect(url("/{$this->edition}/dashboard"));

    $this->assertAuthenticatedAs($member);
    $this->get("/{$this->edition}/dashboard")->assertRedirect(url("/{$this->edition}"));

    expect($member->fresh()->locale)->toBe($this->saved);
});

it('sends a guest at an edition\'s page for members to the edition\'s sign-in, and back to the page after it', function () {
    $member = User::factory()->create();

    $this->get("/{$this->edition}/saved")->assertRedirect(url("/{$this->edition}/login"));
    $this->post("/{$this->edition}/login", ['email' => $member->email, 'password' => 'password'])
        ->assertRedirect(url("/{$this->edition}/saved"));
});

it('leaves the route being served as it was bound when it tells whether a path takes a prefix', function (bool $cached) {
    if ($cached) {
        cacheRoutesAsProductionDoes();
    }

    $route = app('router')->getRoutes()->getByName('profile.show');
    $route->bind(Request::create('/u/alice'));
    app(LanguagePrefix::class)->use($this->edition);

    expect(url('/u/bob'))->toBe(url("/{$this->edition}/u/bob"))
        ->and(app('router')->getRoutes()->getByName('profile.show'))->toBe($route)
        ->and($route->parameter('username'))->toBe('alice');
})->with(['routes as written' => false, 'routes cached' => true]);

// Signing in with a provider -------------------------------------------------------------------------------------------

it('makes the account a newcomer signs up for through a provider from an edition in its language, and leads back into it', function () {
    Socialite::fake('google', fakeSocialiteUser(['email' => 'newcomer@example.com']));

    $this->get("/{$this->edition}/login")->assertOk()->assertSee(url("/{$this->edition}/auth/google"), false);
    $this->withSession(['state' => 'fake-state'])->withHeaders(acceptLanguage($this->saved))->get("/{$this->edition}/auth/google")->assertRedirect()->assertCookieMissing('locale');

    expect(session('locale'))->toBeNull();

    $this->withHeaders(acceptLanguage($this->saved))->get(socialCallbackUrl('google'))
        ->assertRedirect(url("/{$this->edition}/dashboard"))
        ->assertCookieMissing('locale');

    expect(User::query()->where('email', 'newcomer@example.com')->sole()->locale)->toBe($this->edition)
        ->and(session('locale'))->toBeNull();
});

it('makes the account in the language a guest chose earlier when they sign up through a provider from an edition', function () {
    Socialite::fake('google', fakeSocialiteUser(['email' => 'chooser@example.com']));

    $this->withSession(['state' => 'fake-state'])->withCookie('locale', $this->saved)->get("/{$this->edition}/auth/google")->assertRedirect();
    $this->withCookie('locale', $this->saved)->get(socialCallbackUrl('google'))->assertRedirect(url("/{$this->edition}/dashboard"));

    expect(User::query()->where('email', 'chooser@example.com')->sole()->locale)->toBe($this->saved);
});

it('saves nothing for a visitor who leaves an edition for a provider and comes back without signing up', function () {
    $this->withHeaders(noBrowserLanguage())->get("/{$this->edition}/auth/google")->assertRedirect();

    $this->withHeaders(acceptLanguage($this->chosen))->get('/about')->assertOk();

    expect(app()->getLocale())->toBe($this->chosen)
        ->and(session('locale'))->toBeNull();
});

it('tells a newcomer back from a provider without an account why, in the language they left reading, and saves nothing', function (Closure $back, Closure $told) {
    Socialite::fake('google');
    $this->withSession(['state' => 'fake-state'])->withHeaders(acceptLanguage($this->saved))->get("/{$this->edition}/auth/google")->assertRedirect();

    $response = $back($this)->assertRedirect(url("/{$this->edition}/login"))->assertCookieMissing('locale');

    $told($this, $response);
    expect(session('locale'))->toBeNull();
})->with([
    'the provider cancelled' => [
        fn ($test) => $test->withHeaders(acceptLanguage($test->saved))->get(socialCallbackUrl('google', ['code' => null, 'error' => 'access_denied'])),
        fn ($test, $response) => $response->assertSessionHasErrors(['social' => trans('auth.social.cancelled', ['provider' => 'Google'], $test->edition)]),
    ],
    'the address already has an account' => [
        function ($test) {
            User::factory()->create(['email' => 'taken@example.com']);
            Socialite::fake('google', fakeSocialiteUser(['email' => 'taken@example.com']));

            return $test->withHeaders(acceptLanguage($test->saved))->get(socialCallbackUrl('google'));
        },
        fn ($test, $response) => $response->assertSessionHas('status', trans('auth.social.pending_link', ['provider' => 'Google'], $test->edition)),
    ],
]);

it('tells a guest who chose a language back from a provider in that language, whichever edition they left from', function () {
    Socialite::fake('google');
    $this->withSession(['state' => 'fake-state'])->withCookie('locale', $this->saved)->get("/{$this->edition}/auth/google")->assertRedirect();

    $this->withCookie('locale', $this->saved)->get(socialCallbackUrl('google', ['code' => null, 'error' => 'access_denied']))
        ->assertSessionHasErrors(['social' => trans('auth.social.cancelled', ['provider' => 'Google'], $this->saved)]);
});

it('keeps each round trip its own edition and language when an older one comes back first and fails', function () {
    Socialite::fake('google', fakeSocialiteUser(['email' => 'second@example.com']));

    $this->withSession(['state' => 'older'])->withHeaders(noBrowserLanguage())->get("/{$this->edition}/auth/google")->assertRedirect();
    $this->withSession(['state' => 'newer'])->withHeaders(noBrowserLanguage())->get("/{$this->chosen}/auth/google")->assertRedirect();

    $this->withHeaders(noBrowserLanguage())->get(socialCallbackUrl('google', ['state' => 'older', 'code' => null, 'error' => 'access_denied']))
        ->assertRedirect(url("/{$this->edition}/login"))
        ->assertSessionHasErrors(['social' => trans('auth.social.cancelled', ['provider' => 'Google'], $this->edition)]);

    $this->withHeaders(noBrowserLanguage())->get(socialCallbackUrl('google', ['state' => 'newer']))->assertRedirect(url("/{$this->chosen}/dashboard"));

    expect(User::query()->where('email', 'second@example.com')->sole()->locale)->toBe($this->chosen);
});

it('keeps the round trips of a session to a few, each for an hour', function () {
    Socialite::fake('google');

    foreach (range(1, 6) as $trip) {
        $this->withSession(['state' => "trip-{$trip}"])->get("/{$this->edition}/auth/google")->assertRedirect();
    }

    // The oldest of six is no longer kept, nor one older than an hour.
    $this->get(socialCallbackUrl('google', ['state' => 'trip-1', 'code' => null, 'error' => 'access_denied']))->assertRedirect(url('/login'));
    $this->get(socialCallbackUrl('google', ['state' => 'trip-2', 'code' => null, 'error' => 'access_denied']))->assertRedirect(url("/{$this->edition}/login"));
    $this->travel(61)->minutes();
    $this->get(socialCallbackUrl('google', ['state' => 'trip-3', 'code' => null, 'error' => 'access_denied']))->assertRedirect(url('/login'));
});

it('makes the account Google\'s own button signs up for on an edition in its language, and stays in the edition', function () {
    Cache::flush();
    fakeGoogleSigningKeys();
    $settings = ProjectSettings::query()->findOrFail(1);
    $settings->forceFill(['feature_flags' => [...$settings->feature_flags, 'google_one_tap' => true]])->save();
    app(ProjectSettingsManager::class)->flush();

    $this->withHeaders(acceptLanguage($this->saved))->post("/{$this->edition}/auth/google/one-tap", ['credential' => googleIdToken(oneTapNonce())])
        ->assertRedirect(url("/{$this->edition}/dashboard"));

    expect(User::query()->where('email', 'tapper@gmail.com')->sole()->locale)->toBe($this->edition)
        ->and(session('locale'))->toBeNull();
});

it('lands a member who connects or disconnects a provider on an edition\'s profile back on it', function () {
    Socialite::fake('google', fakeSocialiteUser(['id' => 'subject-9', 'email' => 'member@example.com']));
    $member = User::factory()->create(['email' => 'member@example.com', 'locale' => $this->saved]);
    $card = url("/{$this->edition}/profile").'#connected-accounts';

    $this->actingAs($member)->withSession([...recentlyConfirmedSession(), 'state' => 'fake-state'])
        ->post("/{$this->edition}/profile/connected-accounts/google")->assertRedirect();
    $this->get(socialCallbackUrl('google'))->assertRedirect($card);

    $this->delete("/{$this->edition}/profile/connected-accounts/google")->assertRedirect($card);

    expect($member->fresh()->locale)->toBe($this->saved);
});

it('starts a test\'s next request plain: an edition ends with its response', function () {
    $this->get("/{$this->edition}/about")->assertOk();

    expect(app(LanguagePrefix::class)->current())->toBeNull()
        ->and(url('/about'))->toBe(rtrim((string) config('app.url'), '/').'/about')
        ->and(route('pages.about'))->toBe(url('/about'));
});

it('keeps the page\'s edition and language through a Livewire update', function () {
    $post = Post::factory()->published()->create();
    $commenter = User::factory()->create();
    $post->comments()->create(['user_id' => $commenter->id, 'body' => 'First!']);

    $page = $this->withHeaders(noBrowserLanguage())->get("/{$this->edition}/posts/{$post->id}")->assertOk()->getContent();
    preg_match('/wire:snapshot="([^"]+)"[^>]*wire:name="comments.comments-section"/', $page, $snapshot);
    $update = livewireUpdatePathOn($page);
    $snapshot = html_entity_decode($snapshot[1]);

    expect(json_decode($snapshot, true)['memo'])->toMatchArray(['locale' => $this->edition, LanguagePrefix::MEMO => $this->edition]);

    $response = $this->withHeaders(['X-Livewire' => '1', ...noBrowserLanguage()])
        ->postJson($update, [
            'components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [['method' => '$refresh', 'params' => [], 'metadata' => []]]]],
        ])->assertOk();

    expect(app()->getLocale())->toBe($this->edition)
        ->and($response->json('components.0.effects.html'))->toContain('href="'.url("/{$this->edition}/u/{$commenter->username}").'"');
});

it('refuses a Livewire update whose edition was swapped for another language\'s', function () {
    $post = Post::factory()->published()->create();
    $post->comments()->create(['user_id' => User::factory()->create()->id, 'body' => 'First!']);

    $page = $this->get("/{$this->edition}/posts/{$post->id}")->assertOk()->getContent();
    preg_match('/wire:snapshot="([^"]+)"[^>]*wire:name="comments.comments-section"/', $page, $snapshot);
    $update = livewireUpdatePathOn($page);
    $forged = json_decode(html_entity_decode($snapshot[1]), true);
    $forged['memo'][LanguagePrefix::MEMO] = $this->saved;

    $this->withoutExceptionHandling();

    expect(fn () => $this->withHeaders(['X-Livewire' => '1'])->postJson($update, [
        'components' => [['snapshot' => json_encode($forged), 'updates' => [], 'calls' => [['method' => '$refresh', 'params' => [], 'metadata' => []]]]],
    ]))->toThrow(CorruptComponentPayloadException::class);
});

it('serves a Livewire update plain once the page\'s language has no edition any more', function () {
    $post = Post::factory()->published()->create();
    $commenter = User::factory()->create();
    $post->comments()->create(['user_id' => $commenter->id, 'body' => 'First!']);

    $page = $this->get("/{$this->edition}/posts/{$post->id}")->assertOk()->getContent();
    preg_match('/wire:snapshot="([^"]+)"[^>]*wire:name="comments.comments-section"/', $page, $snapshot);
    $update = livewireUpdatePathOn($page);
    allowLanguageEditions(false);

    $response = $this->withHeaders(['X-Livewire' => '1'])
        ->postJson($update, [
            'components' => [['snapshot' => html_entity_decode($snapshot[1]), 'updates' => [], 'calls' => [['method' => '$refresh', 'params' => [], 'metadata' => []]]]],
        ])->assertOk();

    expect($response->json('components.0.effects.html'))->toContain('href="'.url("/u/{$commenter->username}").'"');
});

it('leads a notification into the edition of its recipient\'s language, whichever edition the action that sent it was taken in', function (Closure $recipient, Closure $expected) {
    $post = Post::factory()->published()->create(['user_id' => $recipient($this)->id]);
    $actor = User::factory()->create();
    $comment = Comment::factory()->create(['post_id' => $post->id, 'user_id' => $actor->id]);

    // Sent from a page of another edition, as a comment posted there sends it.
    app(LanguagePrefix::class)->within($this->saved, fn () => $post->user->notify(new PostCommentedNotification($post, $comment, $actor)));

    expect($post->user->notifications()->sole()->data['url'] ?? null)->toBe($expected($this, $post).'#comment-'.$comment->id);
})->with([
    'a recipient whose language has an edition' => [fn ($test) => User::factory()->create(['locale' => $test->edition]), fn ($test, Post $post) => url("/{$test->edition}/posts/{$post->id}")],
    'an English recipient' => [fn ($test) => User::factory()->create(['locale' => 'en']), fn ($test, Post $post) => url("/posts/{$post->id}")],
    'a recipient whose language is not offered' => [fn ($test) => User::factory()->create(['locale' => $test->withheld]), fn ($test, Post $post) => url("/posts/{$post->id}")],
]);

it('leads every notification to the plain addresses while the switch is off', function () {
    allowLanguageEditions(false);
    $recipient = User::factory()->create(['locale' => $this->edition]);
    $post = Post::factory()->published()->create(['user_id' => $recipient->id]);
    $actor = User::factory()->create();

    $comment = Comment::factory()->create(['post_id' => $post->id, 'user_id' => $actor->id]);
    $post->user->notify(new PostCommentedNotification($post, $comment, $actor));

    expect($recipient->notifications()->sole()->data['url'] ?? null)->toBe(url("/posts/{$post->id}").'#comment-'.$comment->id);
});

it('sends a mail whose links lead into the edition of its recipient\'s language, the signed confirmation link plain', function () {
    config(['mail.default' => 'array']);
    Mail::purge('array');
    $recipient = User::factory()->unverified()->create(['locale' => $this->edition]);

    $recipient->notify(new ResetPassword('a-token'));
    $recipient->notify(new VerifyEmail);

    $sent = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
    $html = fn (int $index): string => html_entity_decode((string) $sent[$index]->getOriginalMessage()->getHtmlBody());

    expect($html(0))->toContain(url("/{$this->edition}/reset-password/a-token"))
        ->and($html(1))->toContain(url('/verify-email/'.$recipient->id.'/'))
        ->not->toContain(url("/{$this->edition}/verify-email"));
});

it('leads a mail written in a language of its own into that language\'s edition, as its text is', function () {
    config(['mail.default' => 'array']);
    Mail::purge('array');

    // The notice of a changed address goes to the old one, in the account's language: no recipient's to read.
    Notification::route('mail', 'old@example.com')->notify((new EmailAddressChangedNotification('new@example.com'))->locale($this->edition));

    $html = html_entity_decode((string) app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()[0]->getOriginalMessage()->getHtmlBody());

    expect($html)->toContain(url("/{$this->edition}/profile"))
        ->toContain(url("/{$this->edition}/contact"));
});

it('opens a push into the edition of the language it was written in, and plain for English or while the switch is off', function () {
    $open = fn (string $locale): string => $this->get(URL::temporarySignedRoute('push.open', now()->addDay(), ['delivery' => queuedPush([], ['status' => PushDeliveryStatus::Sent, 'url' => '/?sort=top', 'locale' => $locale])->id], absolute: false))->headers->get('Location');

    expect($open($this->edition))->toBe(url("/{$this->edition}?sort=top"))
        ->and($open('en'))->toBe(url('/?sort=top'))
        ->and($open($this->withheld))->toBe(url('/?sort=top'));

    allowLanguageEditions(false);

    expect($open($this->edition))->toBe(url('/?sort=top'));
});

it('opens every kind of push for a reader of an edition at a page that serves it, a signed link still signed', function (Closure $path, Closure $expected) {
    $version = liveGame(publishableGameDraft());
    // The reader's own attempt, played in their browser.
    $browser = str_repeat('r', 40);
    $attempt = GameAttempt::factory()->create(['game_id' => $version->game_id, 'version_id' => $version->id, 'locale' => $this->edition, 'visitor_hash' => browserHashOf($browser)]);
    $stored = $path($this, $attempt);
    $push = queuedPush([], ['status' => PushDeliveryStatus::Sent, 'url' => $stored, 'locale' => $this->edition]);

    $location = (string) $this->get(URL::temporarySignedRoute('push.open', now()->addDay(), ['delivery' => $push->id], absolute: false))->headers->get('Location');

    expect($location)->toBe($expected($this, $stored));

    // The page it leads to answers, and a signed one with its signature whole.
    $onward = $this->withCookie((string) config('games.visitor_cookie.name'), $browser)->get($location);
    expect($onward->status())->toBeIn([200, 302]);

    if (str_contains($stored, 'signature=')) {
        expect(URL::hasValidRelativeSignature(Request::create((string) parse_url($location, PHP_URL_PATH).'?'.parse_url($location, PHP_URL_QUERY))))->toBeTrue()
            ->and($onward->headers->get('Location'))->toBe(url("/{$this->edition}/games/{$attempt->game->slug}"));
    }
})->with([
    'the feed' => [fn ($test) => '/', fn ($test, string $stored) => url("/{$test->edition}")],
    'the feed\'s best of the day' => [fn ($test) => '/?sort=top', fn ($test, string $stored) => url("/{$test->edition}?sort=top")],
    'a game' => [fn ($test, GameAttempt $attempt) => '/games/'.$attempt->game->slug, fn ($test, string $stored) => url("/{$test->edition}{$stored}")],
    'a rematch, signed' => [fn ($test, GameAttempt $attempt) => URL::temporarySignedRoute('push.rematch', now()->addDays(7), ['attempt' => $attempt->public_id], absolute: false), fn ($test, string $stored) => url($stored)],
]);

it('leads the player\'s own rematch push on into the edition of the language the game was played in, and anyone else\'s plain', function () {
    $browser = str_repeat('r', 40);
    $attempt = GameAttempt::factory()->create(['locale' => $this->edition, 'visitor_hash' => browserHashOf($browser)]);
    $english = GameAttempt::factory()->create(['locale' => 'en', 'visitor_hash' => browserHashOf($browser)]);
    $signed = fn (GameAttempt $attempt): string => URL::temporarySignedRoute('push.rematch', now()->addDays(7), ['attempt' => $attempt->public_id], absolute: false);
    $player = fn () => $this->withCookie((string) config('games.visitor_cookie.name'), $browser);

    $player()->get($signed($attempt))->assertRedirect(url("/{$this->edition}/games/{$attempt->game->slug}"));
    $player()->get($signed($english))->assertRedirect(url("/games/{$english->game->slug}"));

    // An attempt's id alone, or a signed link in another browser, tells nothing of the language it was played in.
    $player()->get("/push/rematch/{$attempt->public_id}")->assertRedirect(url("/games/{$attempt->game->slug}"));
    $this->withCookie((string) config('games.visitor_cookie.name'), str_repeat('o', 40))->get($signed($attempt))->assertRedirect(url("/games/{$attempt->game->slug}"));
});
it('puts the edition\'s language first in its feed, whoever reads it, and leaves the plain feed in its own order', function (bool $rankingOn) {
    $this->travelTo(now()->startOfHour());
    ProjectSettings::query()->findOrFail(1)->forceFill(['language_ranking' => ['enabled' => $rankingOn]])->save();
    app(ProjectSettingsManager::class)->flush();
    $publish = fn (?string $language, int $hoursAgo, string $title): Post => Post::factory()->published()->create(['language' => $language, 'title' => $title, 'published_at' => now()->subHours($hoursAgo), 'created_at' => now()->subHours($hoursAgo)]);
    $publish($this->edition, 5, 'Dish of the edition');
    $publish('en', 1, 'English dish');
    $publish($this->saved, 2, 'Dish of the reader');

    // A reader who chose another language: the interface is theirs, the feed the edition's.
    $this->withCookie('locale', $this->saved)->get("/{$this->edition}?sort=newest")->assertOk()
        ->assertSeeInOrder(['Dish of the edition', 'English dish', 'Dish of the reader']);

    $plain = $this->withCookie('locale', $this->saved)->get('/?sort=newest')->assertOk();
    $rankingOn
        ? $plain->assertSeeInOrder(['Dish of the reader', 'English dish', 'Dish of the edition'])
        : $plain->assertSeeInOrder(['English dish', 'Dish of the reader', 'Dish of the edition']);
})->with(['ranking by language on' => true, 'ranking by language off' => false]);

it('keeps the feed in today\'s order while the switch is off', function () {
    allowLanguageEditions(false);
    $this->travelTo(now()->startOfHour());
    Post::factory()->published()->create(['language' => $this->edition, 'title' => 'Dish of the edition', 'published_at' => now()->subHours(5), 'created_at' => now()->subHours(5)]);
    Post::factory()->published()->create(['language' => 'en', 'title' => 'English dish', 'published_at' => now()->subHour(), 'created_at' => now()->subHour()]);

    $this->get("/{$this->edition}?sort=newest")->assertRedirect('/?sort=newest');
    $this->get('/?sort=newest')->assertOk()->assertSeeInOrder(['English dish', 'Dish of the edition']);
});

// Excluded addresses ---------------------------------------------------------------------------------------------------

it('finds no machine endpoint, admin page, asset, robots.txt or sitemap at a prefix', function (string $method, string $path) {
    $this->call($method, "/{$this->edition}{$path}")->assertNotFound();
})->with([
    'the admin' => ['GET', '/admin'],
    'the admin\'s sign-in' => ['GET', '/admin/login'],
    'the health check' => ['GET', '/up'],
    'robots.txt' => ['GET', '/robots.txt'],
    'the sitemap' => ['GET', '/sitemap.xml'],
    'a sitemap file' => ['GET', '/sitemaps/pages.xml'],
    'the web manifest' => ['GET', '/site.webmanifest'],
    'a built asset' => ['GET', '/build/manifest.json'],
    'a stored file' => ['GET', '/storage/media/x.jpg'],
    'the API' => ['GET', '/api/v1/posts'],
    'the language switch' => ['POST', '/locale'],
    'a page\'s signal' => ['POST', '/visit/signal'],
    'a push receipt' => ['POST', '/push/receipts/1/shown'],
    'a push opened' => ['GET', '/push/open/1'],
    'the app\'s hand-over' => ['POST', '/app/handover'],
    'a provider\'s callback' => ['GET', '/auth/google/callback'],
    'a mail\'s confirmation link' => ['GET', '/verify-email/1/hash'],
    'the cookie choice' => ['POST', '/cookies/measurement'],
]);

it('finds no share on its way to a provider at a prefix: what is shared is the plain address', function () {
    $post = Post::factory()->published()->create();

    $this->get("/posts/{$post->id}/share/x")->assertRedirect();
    $this->get("/{$this->edition}/posts/{$post->id}/share/x")->assertNotFound();
});

it('finds no Livewire endpoint at a prefix', function () {
    $page = $this->get("/{$this->edition}/about")->assertOk()->getContent();
    $update = livewireUpdatePathOn($page);

    $this->withHeaders(['X-Livewire' => '1'])->postJson("/{$this->edition}".$update, ['components' => []])->assertNotFound();
    // Livewire's own script: still a route, though the site's pages bundle the script with their own.
    $script = '/'.ltrim(app(FrontendAssets::class)->javaScriptRoute->uri(), '/');
    $this->get($script)->assertOk();
    $this->get("/{$this->edition}{$script}")->assertNotFound();
});

it('gives a prefix only to the pages a visitor reads and the forms on them', function () {
    $taking = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn (Route $route): bool => app(LanguagePrefix::class)->takes($route));
    $names = $taking->map(fn (Route $route): ?string => $route->getName())->filter()->values()->all();

    expect($names)->toContain('feed', 'posts.show', 'profile.show', 'pages.about', 'pages.contact.submit', 'login', 'register', 'games.play', 'profile.edit', 'push.settings', 'logout')
        // What starts a provider's round trip, or signs in through Google's button, from a page: its way back leads into the edition.
        ->toContain('auth.social.redirect', 'auth.google.one-tap', 'profile.connected-accounts.store', 'profile.connected-accounts.destroy', 'password.confirm.provider');

    $machine = '/^(filament\.|livewire\.|storage\.|locale\.|traffic\.|app\.|auth\.social\.callback|sitemap|robots|site-manifest|dev\.|moderation\.|account\.timezone|verification\.verify|pages\.cookies\.measurement|games\.preview)|share$|^push\.(?!settings$)/';

    foreach ($names as $name) {
        expect(preg_match($machine, $name))->toBe(0, "{$name} takes a prefix");
    }

    foreach ($taking as $route) {
        expect($route->uri())->not->toStartWith('admin')->not->toStartWith('api/')->not->toBe('up');
    }
});

it('lets a copy of the request — a form request, a duplicate — name the address as it came in once the page is found', function () {
    RouteFacade::group([LanguagePrefix::ROUTE_ACTION => true], function (): void {
        RouteFacade::get('/edition-probe', fn (Request $request): array => [
            'server' => $request->server('REQUEST_URI'),
            'copy' => $request->duplicate()->fullUrl(),
            'form' => FormRequest::createFrom($request)->fullUrl(),
            'path' => $request->path(),
        ]);
    });
    cacheRoutesAsProductionDoes();

    $this->get("/{$this->edition}/edition-probe?x=1")->assertOk()->assertExactJson([
        'server' => "/{$this->edition}/edition-probe?x=1",
        'copy' => url("/{$this->edition}/edition-probe?x=1"),
        'form' => url("/{$this->edition}/edition-probe?x=1"),
        'path' => 'edition-probe',
    ]);
});

it('serves an edition with the routes cached, as production does', function () {
    $post = Post::factory()->published()->create();
    cacheRoutesAsProductionDoes();

    $this->get("/{$this->edition}/posts/{$post->id}")->assertOk()->assertSee('href="'.url("/{$this->edition}/about").'"', false);
    $this->get("/{$this->edition}")->assertOk();
    $this->get("/{$this->edition}/about/")->assertOk();
    $this->get("/{$this->edition}/up")->assertNotFound();

    // A form sent to an edition switched off since is served at its plain address, as without the cache.
    $this->actingAs(User::factory()->create());
    allowLanguageEditions(false);
    $this->post("/{$this->edition}/logout")->assertRedirect(url('/'));
    $this->assertGuest();
});
