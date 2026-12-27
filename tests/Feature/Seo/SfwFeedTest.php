<?php

use App\Enums\ContentRating;
use App\Livewire\Feed\FeedPage;
use App\Models\Post;
use App\Support\Feed\ContentModePreference;
use App\Support\Seo\Indexing;
use App\Support\Settings\ProjectSettingsManager;
use Livewire\Livewire;

/*
 * The SFW feed at an address of its own (docs/architecture/seo.md, "The SFW
 * feed"): `/sfw` shows only what is known to be safe, names itself, has its
 * own title and description, is indexed and listed in the sitemap while it
 * has a post, carries no adult label, and links its pages without naming the
 * mode its address already names. Choosing another mode leaves it for the
 * home page, which shows the choice.
 */

it('shows only what is known to be safe, whatever the visitor chose before', function () {
    Post::factory()->published()->create(['title' => 'Sunset at the pier', 'content_rating' => ContentRating::Sfw]);
    Post::factory()->published()->create(['title' => 'Nothing on', 'content_rating' => ContentRating::Nsfw]);
    Post::factory()->published()->create(['title' => 'Not looked at yet', 'content_rating' => ContentRating::Unknown]);

    $this->withCookie(ContentModePreference::COOKIE, 'nsfw')->get('/sfw?mode=nsfw')->assertOk()
        ->assertSee('Sunset at the pier')
        ->assertDontSee('Nothing on')
        ->assertDontSee('Not looked at yet');
});

it('names itself, with its own title and description, and is indexed', function () {
    app()['env'] = 'production';
    Post::factory()->published()->create(['content_rating' => ContentRating::Sfw]);
    $site = app(ProjectSettingsManager::class)->current()->siteName();

    $response = $this->get('/sfw')->assertOk();
    $html = $response->getContent();

    expect(canonicalsOf($html))->toBe([route(FeedPage::SFW_ROUTE)])
        ->and($html)->toContain('<title>'.e(__('seo.sfw_feed.title')).' · '.e($site).'</title>')
        ->toContain('<meta name="description" content="'.e(__('seo.sfw_feed.description', ['site' => $site])).'">')
        ->and($response->headers->get(Indexing::HEADER))->toBeNull()
        ->and($this->get('/sfw?sort=top')->headers->get(Indexing::HEADER))->toBe('noindex, follow');
});

it('links its later pages at its own address, without naming the mode', function () {
    config()->set('feed.default_per_page', 1);
    Post::factory()->published()->count(2)->create(['content_rating' => ContentRating::Sfw]);

    $html = $this->get('/sfw')->getContent();

    expect($html)->toContain('href="'.route(FeedPage::SFW_ROUTE).'?page=2"')
        ->not->toContain('/sfw?mode=')
        ->and(canonicalsOf($this->get('/sfw?page=2')->getContent()))->toBe([route(FeedPage::SFW_ROUTE).'?page=2']);
});

it('is left out of search results while it has nothing to show', function () {
    app()['env'] = 'production';
    Post::factory()->published()->create(['content_rating' => ContentRating::Nsfw]);

    expect($this->get('/sfw')->assertOk()->headers->get(Indexing::HEADER))->toBe('noindex, follow');

    Post::factory()->published()->create(['content_rating' => ContentRating::Sfw]);

    expect($this->get('/sfw')->headers->get(Indexing::HEADER))->toBeNull();
});

it('is listed in the sitemap while it has a post to show, and not before', function () {
    Post::factory()->published()->create(['content_rating' => ContentRating::Nsfw]);

    expect(sitemapLocations($this->get('/sitemaps/pages.xml')->getContent()))->not->toContain(route(FeedPage::SFW_ROUTE));

    Post::factory()->published()->create(['content_rating' => ContentRating::Sfw]);
    cache()->flush();

    expect(sitemapLocations($this->get('/sitemaps/pages.xml')->getContent()))->toContain(route('feed'), route(FeedPage::SFW_ROUTE));
});

it('is linked from every page by an ordinary link', function () {
    expect($this->get(route('pages.about'))->getContent())->toContain('href="'.route(FeedPage::SFW_ROUTE).'"');
});

it('shows its switcher at SFW, and leaves for the home page when another mode is chosen', function () {
    $html = $this->withCookie(ContentModePreference::COOKIE, 'nsfw')->get('/sfw')->getContent();

    expect($html)->toContain('aria-label="'.e(__('ui.content_mode.label').': '.__('ui.content_mode.sfw')).'"');

    Livewire::test(FeedPage::class, ['sfw' => true])
        ->assertSet('pageMode', 'sfw')
        ->call('followContentMode', 'sfw')
        ->assertNoRedirect()
        ->call('followContentMode', 'nsfw')
        ->assertRedirect(route('feed'));
});
