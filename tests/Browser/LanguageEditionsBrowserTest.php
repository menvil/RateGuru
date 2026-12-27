<?php

use App\Models\Post;
use App\Queries\Feed\FeedQuery;

/*
 * Language editions in the browser (docs/architecture/language-editions.md):
 * the switcher moves a reader of an edition to the same page in the chosen
 * language's edition, and a page turned in place through Livewire stays in
 * the edition it was drawn in.
 */

beforeEach(function () {
    [$this->edition, $this->chosen] = twoTranslatedLocales();
    offerLocales([$this->edition, $this->chosen]);
    allowLanguageEditions();
});

/** The header's language switcher on a wide screen: opened, and the language picked from it. */
function chooseLanguageOn(mixed $page, string $locale): void
{
    $switcher = "[...document.querySelectorAll('[data-testid=\"language-switcher\"]')].find((switcher) => switcher.checkVisibility())";

    $page->script("{$switcher}.querySelector('[data-testid=\"locale-switcher-trigger\"]').click()");
    waitForScript($page, "{$switcher}.querySelector('[data-testid=\"locale-switcher-menu\"]').checkVisibility()");
    $page->script("{$switcher}.querySelector('[data-testid=\"locale-option-{$locale}\"]').click()");
}

it('moves a reader of an edition to the same page in the chosen language\'s edition, read in that language', function () {
    $page = visit("/{$this->edition}/about?x=1")->resize(1440, 900);

    $page->assertScript('document.documentElement.lang', $this->edition);

    chooseLanguageOn($page, $this->chosen);

    waitForScript($page, "location.pathname === '/{$this->chosen}/about' && location.search === '?x=1'");
    waitForScript($page, "document.documentElement.lang === '{$this->chosen}'");
});

it('keeps a reader of a plain address there when they choose a language', function () {
    $page = visit('/about')->resize(1440, 900);

    chooseLanguageOn($page, $this->chosen);

    waitForScript($page, "document.documentElement.lang === '{$this->chosen}'");
    $page->assertScript('location.pathname', '/about');
});

it('keeps the edition in the posts an endless feed goes on with', function () {
    config()->set('feed.default_per_page', 4);
    Post::factory()->count(9)->published()->create();
    $page = visit("/{$this->edition}")->resize(1440, 900);

    waitForScript($page, "(window.scrollTo(0, document.body.scrollHeight), document.querySelectorAll('[data-testid=\"post-card\"]').length)", 9);

    $page->assertScript('location.pathname', "/{$this->edition}");
    $page->assertScript("[...document.querySelectorAll('[data-testid=\"post-card\"] a[href*=\"/posts/\"]')].filter((link) => new URL(link.href).pathname.startsWith('/{$this->edition}/posts/')).length >= 9", true);
    $page->assertScript("[...document.querySelectorAll('[data-testid=\"post-card\"] a[href*=\"/posts/\"]')].every((link) => new URL(link.href).pathname.startsWith('/{$this->edition}/posts/'))", true);
});

it('keeps the edition through a page of the feed turned in place', function () {
    splitFeedIntoPages();
    Post::factory()->count(app(FeedQuery::class)->paginate()->perPage() + 1)->published()->create();
    $page = visit("/{$this->edition}")->resize(1440, 900);

    $page->click('[aria-label="'.trans('ui.pagination.next', [], $this->edition).'"]');

    waitForScript($page, "document.querySelectorAll('[data-testid=\"post-card\"]').length === 1");
    waitForScript($page, "new URL(location.href).searchParams.get('page') === '2'");
    $page->assertScript('location.pathname', "/{$this->edition}");
    $page->assertScript("[...document.querySelectorAll('[data-testid=\"post-card\"] a[href*=\"/posts/\"]')].every((link) => new URL(link.href).pathname.startsWith('/{$this->edition}/posts/'))", true);
    $page->assertScript("document.querySelectorAll('[data-testid=\"post-card\"] a[href*=\"/posts/\"]').length > 0", true);
});
