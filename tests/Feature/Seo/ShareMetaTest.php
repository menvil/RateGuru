<?php

use App\Enums\ContentRating;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\Tag;
use App\Models\User;
use App\Support\Seo\AdultContent;
use App\Support\Settings\ProjectSettingsManager;

/**
 * A page's canonical address and the card it is shared with
 * (docs/architecture/seo.md, "Canonical addresses and share cards"): every
 * page has one canonical and one card — the site's unless the page writes
 * its own, as a post's does — the feed keeps only its page number, the home
 * page says what the site is, a post that is not known to be safe is marked
 * adult, and search engines reach every post and every page of the feed by
 * an ordinary link.
 */
it('gives the feed its own address with only its page number, whatever the visitor chose', function () {
    config()->set('feed.default_per_page', 2);
    Post::factory()->published()->count(3)->create();

    expect(canonicalsOf($this->get('/')->getContent()))->toBe([url('/')])
        ->and(canonicalsOf($this->get('/?page=2')->getContent()))->toBe([url('/').'?page=2'])
        ->and(canonicalsOf($this->get('/?search=cats&sort=top')->getContent()))->toBe([url('/')]);
});

it('names the page a list shows, not one past its last that its address asked for', function () {
    config()->set('feed.default_per_page', 2);
    Post::factory()->published()->count(3)->create();

    // Two pages: page 99 shows the second, and says so, so it is never a copy of it in search results.
    expect(canonicalsOf($this->get('/?page=99')->assertOk()->getContent()))->toBe([url('/').'?page=2'])
        ->and(canonicalsOf($this->get('/?page=2')->getContent()))->toBe([url('/').'?page=2']);

    // One page: any later one is the feed itself.
    config()->set('feed.default_per_page', 12);

    expect(canonicalsOf($this->get('/?page=2')->assertOk()->getContent()))->toBe([url('/')]);
});

it('names a profile\'s page of posts it shows, not one past its last', function () {
    $owner = User::factory()->create();
    Post::factory()->published()->for($owner)->create();

    expect(canonicalsOf($this->get(route('profile.show', $owner->username).'?page=7')->assertOk()->getContent()))
        ->toBe([route('profile.show', $owner->username)]);
});

it('gives a page without a card of its own the site\'s: its title and description over the site\'s picture', function () {
    $html = $this->get(route('pages.about'))->assertOk()->getContent();

    expect(canonicalsOf($html))->toBe([route('pages.about')])
        ->and($html)->toContain('<meta property="og:type" content="website">')
        ->toContain('<meta property="og:url" content="'.route('pages.about').'">')
        ->toContain('<meta property="og:image" content="'.asset(config('share.open_graph.fallback_path')).'">')
        ->toContain('<meta name="twitter:card" content="summary_large_image">')
        ->toMatch('#<meta property="og:title" content="[^"]+">#')
        ->not->toContain('application/ld+json');
});

it('says what the site is on its home page alone', function () {
    config()->set('feed.default_per_page', 1);
    Post::factory()->published()->count(2)->create();
    $html = $this->get('/')->getContent();

    preg_match('#<script type="application/ld\+json">(.+?)</script>#s', $html, $match);
    $data = json_decode($match[1] ?? '[]', true);

    expect(array_column($data, '@type'))->toBe(['WebSite', 'Organization'])
        ->and($data[0]['url'])->toBe(url('/'))
        ->and($data[1]['logo'])->toBe(asset('android-chrome-512x512.png'))
        ->and($this->get('/?page=2')->getContent())->not->toContain('"WebSite"');
});

it('keeps a post to its own canonical and card, and marks it adult unless it is known to be safe', function (ContentRating $rating, bool $adult) {
    $post = Post::factory()->published()->create(['content_rating' => $rating]);

    $html = $this->get(route('posts.show', $post))->assertOk()->getContent();

    expect(canonicalsOf($html))->toBe([canonical_post_url($post)])
        ->and(substr_count($html, 'property="og:type"'))->toBe(1)
        ->and($html)->toContain('<meta property="og:url" content="'.canonical_post_url($post).'">')
        ->and(str_contains($html, '<meta name="rating" content="'.AdultContent::LABEL.'">'))->toBe($adult);
})->with([
    'not rated yet' => [ContentRating::Unknown, true],
    'nudity' => [ContentRating::Nsfw, true],
    'safe' => [ContentRating::Sfw, false],
]);

it('links every post in the feed and every page of it by an ordinary address', function () {
    $posts = Post::factory()->published()->count(25)->create();

    $html = $this->get('/')->getContent();

    expect($html)->toContain('href="'.route('posts.show', $posts->sortByDesc('id')->first()).'"')
        ->toMatch('#<a href="[^"]*\?page=2"\s+rel="next"#');
});

it('links the pages of a profile\'s posts by their full address, and keeps each page\'s own canonical', function () {
    $author = User::factory()->create(['username' => 'pagetester']);
    Post::factory()->published()->for($author)->count(30)->create();

    $first = $this->get(route('profile.show', 'pagetester'))->assertOk()->getContent();
    $second = $this->get(route('profile.show', 'pagetester').'?page=2')->assertOk()->getContent();

    // Livewire's paginator path has no leading slash: a relative href would lead to /u/u/pagetester.
    expect($first)->toContain('href="'.route('profile.show', 'pagetester').'?page=2"')
        ->and(canonicalsOf($second))->toBe([route('profile.show', 'pagetester').'?page=2']);
});

it('cannot be closed by the site\'s name: the home page\'s JSON-LD keeps a script\'s end inside its strings', function () {
    $settings = ProjectSettings::query()->find(1) ?? ProjectSettings::factory()->create();
    $settings->forceFill(['site_name' => 'Club</script><script>alert(1)</script>'])->save();
    app(ProjectSettingsManager::class)->flush();

    $html = $this->get('/')->assertOk()->getContent();

    preg_match_all('#<script type="application/ld\+json">(.+?)</script>#s', $html, $blocks);

    expect($html)->not->toContain('<script>alert(1)</script>')
        ->and($blocks[1])->toHaveCount(1)
        ->and(json_decode($blocks[1][0], true)[0]['name'])->toBe('Club</script><script>alert(1)</script>');
});

it('keeps a description of "0", which is one', function () {
    User::factory()->create(['username' => 'zero_bio', 'bio' => '0']);

    expect($this->get(route('profile.show', 'zero_bio'))->assertOk()->getContent())
        ->toContain('<meta name="description" content="0">')
        ->toContain('<meta property="og:description" content="0">');
});

it('carries the feed\'s filters in its pages\' links, as its address does', function () {
    $tag = Tag::factory()->create();
    Post::factory()->published()->count(25)->create()->each(fn (Post $post) => $post->tags()->attach($tag->id));

    $html = $this->get('/?tag='.$tag->slug.'&sort=top')->assertOk()->getContent();

    preg_match('#<a href="([^"]+)"\s+rel="next"#', $html, $next);

    expect(html_entity_decode($next[1] ?? ''))->toContain('page=2')->toContain('tag='.$tag->slug)->toContain('sort=top')
        // The mode a page starts in is not named, as the address leaves it out.
        ->not->toContain('mode=');
});

it('gives the pages drawn in the guest layout the same address and card as every other page', function () {
    $html = $this->get('/login')->assertOk()->getContent();

    expect(canonicalsOf($html))->toBe([route('login')])
        ->and($html)->toContain('<meta property="og:title" content="')
        ->toContain('<meta name="twitter:card" content="summary_large_image">')
        ->toContain('<meta property="og:image" content="'.asset(config('share.open_graph.fallback_path')).'">');
});
