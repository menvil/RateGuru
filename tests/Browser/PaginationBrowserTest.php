<?php

use App\Models\Post;
use App\Queries\Feed\FeedQuery;

/*
 * Lists drawn a page at a time: the next page starts where a page starts.
 */

it('takes the reader to the top of the next page, not to the foot of it', function () {
    // One more than a page, as the feed itself sizes a page here.
    Post::factory()->count(app(FeedQuery::class)->paginate()->perPage() + 1)->published()->create();
    $page = visit(route('feed'))->resize(1440, 900);

    $page->script('window.scrollTo(0, document.documentElement.scrollHeight)');
    waitForScript($page, 'window.scrollY > 0');

    $page->click('[aria-label="'.__('ui.pagination.next').'"]');

    // The next page drawn, and then the reader at its top: each its own failure.
    waitForScript($page, "document.querySelectorAll('[data-testid=\"post-card\"]').length === 1");
    waitForScript($page, 'window.scrollY === 0');
});

it('turns no page from an arrow while one is on its way, by a click or by Enter', function () {
    $perPage = app(FeedQuery::class)->paginate()->perPage();
    Post::factory()->count($perPage * 2 + 1)->published()->create();
    $page = visit(route('feed'))->resize(1440, 900);
    $next = '[aria-label="'.__('ui.pagination.next').'"]';

    // The mark a request on its way puts on the arrow, put there by hand so
    // the pause is not a race against the server.
    $page->script("document.querySelector('{$next}').setAttribute('aria-disabled', 'true')");
    $page->script("document.querySelector('{$next}').click()");
    $page->script("document.querySelector('{$next}').focus()");
    $page->keys($next, 'Enter');

    proveNothingHappensFor($page, 1, 'a page turned by the arrow while it was marked busy');

    expect($page->script("new URL(location.href).searchParams.get('page')"))->toBeNull()
        ->and($page->script("document.querySelectorAll('[data-testid=\"post-card\"]').length"))->toBe($perPage);

    // Idle again, one click turns one page.
    $page->script("document.querySelector('{$next}').removeAttribute('aria-disabled')");
    $page->click($next);

    waitForScript($page, "new URL(location.href).searchParams.get('page') === '2'");
});
