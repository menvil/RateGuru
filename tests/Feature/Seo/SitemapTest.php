<?php

use App\Enums\GameStatus;
use App\Enums\MediaVariantName;
use App\Enums\UserStatus;
use App\Models\Game;
use App\Models\Post;
use App\Models\User;

/**
 * The sitemap (docs/architecture/seo.md, "Sitemap"): an index of files, each
 * the pages of one kind search engines may index, by the same rules the
 * pages themselves keep — a published post with its picture, a profile
 * worth a result, a live game, the home and static pages — and nothing but
 * the static pages while guests cannot view the site.
 */
function sitemapLocations(string $xml): array
{
    preg_match_all('#<loc>([^<]+)</loc>#', $xml, $matches);

    return array_map(fn (string $loc): string => html_entity_decode($loc, ENT_XML1 | ENT_QUOTES), $matches[1]);
}

it('lists a file for each kind of page search engines may index', function () {
    allowGames();
    Post::factory()->published()->create();
    $author = User::factory()->create(['created_at' => now()->subDays(30), 'trust_level' => 10]);
    Post::factory()->published()->for($author)->create();

    $index = $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');

    expect(sitemapLocations($index->getContent()))->toBe([
        route('sitemaps.file', ['file' => 'pages']),
        route('sitemaps.file', ['file' => 'games']),
        route('sitemaps.file', ['file' => 'posts-1']),
        route('sitemaps.file', ['file' => 'profiles-1']),
    ]);
});

it('lists the home page and the static pages', function () {
    $pages = sitemapLocations($this->get('/sitemaps/pages.xml')->assertOk()->getContent());

    expect($pages)->toContain(route('feed'), route('pages.about'), route('pages.privacy'), route('pages.contact'));
});

it('lists published posts with their pictures, and never a post that is not public', function () {
    $published = postWithVariants([MediaVariantName::PostDetail1920->value => [1920, 1280]]);
    $draft = Post::factory()->draft()->create();
    $hidden = Post::factory()->hidden()->create();
    $deleted = Post::factory()->authorDeleted()->create();
    $deleted->delete();

    $xml = $this->get('/sitemaps/posts-1.xml')->assertOk()->getContent();

    expect(sitemapLocations($xml))->toContain(route('posts.show', $published))
        ->not->toContain(route('posts.show', $draft))
        ->not->toContain(route('posts.show', $hidden))
        ->not->toContain(route('posts.show', $deleted))
        ->and($xml)->toContain('xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"')
        ->toContain('<image:image><image:loc>');
});

it('lists a profile worth a result, and leaves out the new, the untrusted, the inactive and those with nothing published', function () {
    $worth = User::factory()->create(['created_at' => now()->subDays(30), 'trust_level' => 10]);
    Post::factory()->published()->for($worth)->create();
    $new = User::factory()->create(['created_at' => now()->subDays(2), 'trust_level' => 10]);
    Post::factory()->published()->for($new)->create();
    $untrusted = User::factory()->create(['created_at' => now()->subDays(30), 'trust_level' => 0]);
    Post::factory()->published()->for($untrusted)->create();
    $banned = User::factory()->create(['created_at' => now()->subDays(30), 'trust_level' => 10, 'status' => UserStatus::Banned]);
    Post::factory()->published()->for($banned)->create();
    $silent = User::factory()->create(['created_at' => now()->subDays(30), 'trust_level' => 10]);
    Post::factory()->draft()->for($silent)->create();

    $profiles = sitemapLocations($this->get('/sitemaps/profiles-1.xml')->assertOk()->getContent());

    expect($profiles)->toBe([route('profile.show', $worth->username)]);
});

it('lists the live games while games are on, and none while they are off', function () {
    allowGames();
    $live = Game::factory()->create(['status' => GameStatus::Live]);
    $draft = Game::factory()->create(['status' => GameStatus::Draft]);

    expect(sitemapLocations($this->get('/sitemaps/games.xml')->assertOk()->getContent()))->toBe([route('games.play', $live->slug)])
        ->not->toContain(route('games.play', $draft->slug));

    allowGames(false);
    cache()->flush();

    $this->get('/sitemaps/games.xml')->assertNotFound();
});

it('lists only the static pages while guests cannot view the site', function () {
    allowGuestViewing(false);
    Post::factory()->published()->create();

    expect(sitemapLocations($this->get('/sitemap.xml')->assertOk()->getContent()))->toBe([route('sitemaps.file', ['file' => 'pages'])])
        ->and(sitemapLocations($this->get('/sitemaps/pages.xml')->getContent()))->not->toContain(route('feed'));

    $this->get('/sitemaps/posts-1.xml')->assertNotFound();
});

it('answers Not Found for a file there is nothing in, or no such file', function () {
    $this->get('/sitemaps/posts-1.xml')->assertNotFound();
    $this->get('/sitemaps/posts-0.xml')->assertNotFound();
    $this->get('/sitemaps/comments-1.xml')->assertNotFound();
});

it('lists no file there is nothing in: a profile file only once a profile is worth a result', function () {
    $author = User::factory()->create(['created_at' => now()->subDay(), 'trust_level' => 10]);
    Post::factory()->published()->for($author)->create();

    $files = sitemapLocations($this->get('/sitemap.xml')->assertOk()->getContent());

    expect($files)->toContain(route('sitemaps.file', ['file' => 'posts-1']))
        ->not->toContain(route('sitemaps.file', ['file' => 'profiles-1']));

    foreach ($files as $file) {
        $this->get($file)->assertOk();
    }
});
