<?php

use App\Http\Middleware\SetLocale;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * What a visitor sees of a request that failed (docs/i18n/multilingual-ui.md, "Error pages"): their own language,
 * whether the request failed before or after its language was set, or for want of the database itself — in a page
 * that needs no layout, no built files and no database.
 */

beforeEach(function () {
    config()->set('app.debug', false);
    offerEveryInstalledLocale();
});

/** A page that fails with this status before the site has set the request's language. */
function failingPage(int $status): string
{
    Route::get('/fails', fn () => throw match ($status) {
        419 => new TokenMismatchException,
        500 => new RuntimeException('Broken.'),
        default => new HttpException($status),
    });

    return '/fails';
}

it('says what went wrong in the visitor\'s language, and stands alone', function (int $status, string $title, ?string $description) {
    $page = $this->withHeaders(acceptLanguage('ru'))->get(failingPage($status))->assertStatus($status);

    $page->assertSee('<html lang="ru" dir="ltr"', false)
        ->assertSee("data-testid=\"error-{$status}\"", false)
        ->assertSee(__($title, locale: 'ru'))
        ->assertDontSee('<link', false)
        ->assertDontSee(' src=', false);

    expect(__($title, locale: 'ru'))->not->toBe(__($title, locale: 'en'));

    if ($description !== null) {
        $page->assertSee(__($description, locale: 'ru'));
    }
})->with([
    'no access' => [403, 'ui.errors.forbidden_title', 'ui.errors.forbidden_description'],
    'an expired form' => [419, 'ui.errors.expired_title', 'ui.errors.expired_description'],
    'too many requests' => [429, 'ui.rate_limit.default', null],
    'a failure of the site' => [500, 'ui.errors.failed_title', 'ui.errors.failed_description'],
    'a release under way' => [503, 'ui.errors.unavailable_title', 'ui.errors.unavailable_description'],
]);

it('answers an address the site does not have in the visitor\'s language too', function () {
    $this->withHeaders(acceptLanguage('ru'))->get('/no/such/page')->assertNotFound()
        ->assertSee(__('ui.errors.not_found_title', locale: 'ru'));
});

it('speaks the language the visitor chose on an earlier visit, before their cookies are read', function (string $page, int $status, string $title) {
    failingPage(503);

    $this->withCookie('locale', 'ru')->withHeaders(acceptLanguage('de'))->get($page)->assertStatus($status)->assertSee(__($title, locale: 'ru'));
})->with([
    'an address the site does not have' => ['/no/such/page', 404, 'ui.errors.not_found_title'],
    'maintenance' => ['/fails', 503, 'ui.errors.unavailable_title'],
]);

it('passes over a chosen language the project no longer offers, and a cookie it cannot read', function () {
    offerEveryInstalledLocaleExcept('ru');
    $page = failingPage(503);

    $this->withCookie('locale', 'ru')->withHeaders(acceptLanguage('de'))->get($page)->assertSee(__('ui.errors.unavailable_title', locale: 'de'));
    $this->withHeaders(acceptLanguage('ru'))->get($page)->assertSee(__('ui.errors.unavailable_title', locale: 'en'));
    $this->withUnencryptedCookie('locale', 'not-ours')->withHeaders(acceptLanguage('de'))->get($page)->assertSee(__('ui.errors.unavailable_title', locale: 'de'));

    // Ours, but the value of a cookie of another name.
    $another = Crypt::encryptString(CookieValuePrefix::create('another', Crypt::getKey()).'fr');
    $this->withUnencryptedCookie('locale', $another)->withHeaders(acceptLanguage('de'))->get($page)->assertSee(__('ui.errors.unavailable_title', locale: 'de'));
});

it('reads right to left in a language that does', function () {
    $this->withHeaders(acceptLanguage('ar'))->get(failingPage(503))->assertSee('<html lang="ar" dir="rtl"', false);
});

it('still speaks the visitor\'s language with no database to read the offered ones from', function () {
    $default = config('database.default');
    $page = failingPage(500);
    $this->app->forgetScopedInstances();
    config([
        'database.connections.unreachable' => ['driver' => 'sqlite', 'database' => '/nonexistent/rateguru-error-page.sqlite'],
        'database.default' => 'unreachable',
    ]);

    try {
        $inRussian = $this->withHeaders(acceptLanguage('ru'))->get($page);
        $inNoneOfOurs = $this->withHeaders(['Accept-Language' => 'xx'])->get($page);
    } finally {
        config(['database.default' => $default]);
    }

    $inRussian->assertStatus(500)->assertSee(__('ui.errors.failed_title', locale: 'ru'));
    $inNoneOfOurs->assertStatus(500)->assertSee(__('ui.errors.failed_title', locale: 'en'));
});

it('keeps the language the request was already served in', function () {
    Route::get('/fails-later', function () {
        app()->setLocale('de');

        abort(403);
    })->middleware(['web', SetLocale::class]);

    $this->withHeaders(acceptLanguage('ru'))->get('/fails-later')->assertForbidden()
        ->assertSee(__('ui.errors.forbidden_title', locale: 'de'));
});

it('leaves the admin\'s error pages in English', function () {
    Route::get('/admin/fails', fn () => abort(403));

    $this->withHeaders(acceptLanguage('ru'))->get('/admin/fails')->assertForbidden()
        ->assertSee(__('ui.errors.forbidden_title', locale: 'en'));
});

it('leads an expired form back to its own page, and never to another site', function () {
    $page = failingPage(419);

    $this->get($page, ['referer' => url('/login')])->assertSee('href="'.url('/login').'"', false)->assertSee(__('ui.errors.reload'));
    $this->get($page, ['referer' => rtrim(url('/'), '/').'.example.test/login'])->assertDontSee('example.test')->assertSee(__('ui.errors.back_home'));
});

it('gives the page the words for a request that fails under it, and leaves the site\'s own failures to Livewire while debugging', function () {
    $words = function (): array {
        preg_match('/<meta name="rg-failed-request" content="([^"]*)">/', (string) $this->withHeaders(acceptLanguage('ru'))->get('/')->assertOk()->getContent(), $match);

        return json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
    };

    expect($words())->toBe([
        'expired' => __('ui.errors.expired_confirm', locale: 'ru'),
        'limited' => __('ui.rate_limit.default', locale: 'ru'),
        'unavailable' => __('ui.errors.unavailable_description', locale: 'ru'),
        'failed' => __('ui.errors.failed_toast', locale: 'ru'),
    ]);

    config()->set('app.debug', true);

    expect($words())->not->toHaveKey('failed')->toHaveKey('expired');
});
