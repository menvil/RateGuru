<?php

use App\Models\Post;
use App\Models\User;

/*
 * What the page says of a request that failed under it (resources/js/failed-requests.js): in the visitor's language,
 * without Livewire's own English dialogs or the whole error page laid over the one they are on.
 */

/** A post's page in Russian, its next requests answered with this status, and what the page asks kept. */
function pageWhoseRequestsFail(int $status): mixed
{
    offerEveryInstalledLocale();
    test()->actingAs(User::factory()->create(['locale' => 'ru']));
    $post = Post::factory()->published()->create();

    $page = visit(route('posts.show', $post));
    waitForScript($page, "typeof window.Livewire?.interceptRequest === 'function' && document.querySelector('[data-testid=\"toast-container\"]') !== null");
    $page->script(<<<JS
        window.__questions = [];
        window.confirm = (question) => { window.__questions.push(question); return false; };
        window.fetch = () => Promise.resolve(new Response('<h1>Failed</h1>', { status: {$status} }));
        JS);

    return $page;
}

const FAILED_ASK = 'Livewire.all()[0].$wire.$refresh().catch(() => {}); undefined';

const FAILED_TOLD = "document.querySelector('[data-testid=\"toast-container\"]').textContent.trim()";

it('asks once to reload a page left open past its session, whatever it goes on asking', function () {
    $page = pageWhoseRequestsFail(419);
    $page->script('window.__failed = 0; window.__ask = () => Livewire.all()[0].$wire.$refresh().catch(() => window.__failed++); undefined');

    foreach ([1, 2] as $failed) {
        $page->script('void window.__ask()');
        waitForScript($page, 'window.__failed', $failed);
    }

    waitForScript($page, 'window.__questions', [__('ui.errors.expired_confirm', locale: 'ru')]);
    expect($page->script("document.getElementById('livewire-error') === null"))->toBeTrue();
});

it('says in a toast what else went wrong, and leaves the page as it was', function (int $status, string $line) {
    config()->set('app.debug', false);
    $page = pageWhoseRequestsFail($status);
    $page->script(FAILED_ASK);

    waitForScript($page, FAILED_TOLD.".includes('".__($line, locale: 'ru')."')");
    expect($page->script("document.getElementById('livewire-error') === null && window.__questions.length === 0"))->toBeTrue();
})->with([
    'too many requests' => [429, 'ui.rate_limit.default'],
    'maintenance' => [503, 'ui.errors.unavailable_description'],
    'a failure of the site' => [500, 'ui.errors.failed_toast'],
]);
