<?php

use App\Enums\GameStatus;
use App\Enums\MediaVariantName;
use App\Enums\UserStatus;
use App\Models\Game;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Queries\Seo\SitemapQuery;
use App\Support\Media\PostImagePresenter;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Support\Facades\DB;

/**
 * The sitemap (docs/architecture/seo.md, "Sitemap"): an index of files, each
 * the pages of one kind search engines may index, by the same rules the
 * pages themselves keep — a published post with its picture, a profile
 * worth a result, a live game, the home and static pages — and nothing but
 * the static pages while guests cannot view the site.
 */
it('lists a file for each kind of page search engines may index', function () {
    allowGames();
    Game::factory()->create(['status' => GameStatus::Live]);
    Post::factory()->published()->create();
    $author = User::factory()->create(['created_at' => now()->subDays(30), 'trust_level' => 10]);
    Post::factory()->published()->for($author)->create();

    // Asked again each time by a crawler or a proxy, so a switch turned off takes its pages out at once.
    $index = $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
    expect($index->headers->get('Cache-Control'))->toContain('no-cache');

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

it('lists a post’s picture at the site’s media address from the moment it is saved, not when the kept file runs out', function () {
    $settings = ProjectSettings::factory()->create();
    postWithVariants([MediaVariantName::PostDetail1920->value => [1920, 1280]]);

    expect($this->get('/sitemaps/posts-1.xml')->assertOk()->getContent())->not->toContain('https://media.example.test/');

    $settings->update(['media_url' => 'https://media.example.test']);
    app(ProjectSettingsManager::class)->flush();

    expect($this->get('/sitemaps/posts-1.xml')->assertOk()->getContent())->toContain('<image:loc>https://media.example.test/');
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

    // At once, not within the hour the file is kept.
    allowGames(false);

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

it('keeps every file of posts, profiles and games from a crawler the moment guests cannot view the site', function () {
    allowGames();
    $author = User::factory()->create(['created_at' => now()->subDays(30), 'trust_level' => 10]);
    Post::factory()->published()->for($author)->create();
    Game::factory()->create(['status' => GameStatus::Live]);

    foreach (['posts-1', 'profiles-1', 'games'] as $file) {
        $this->get("/sitemaps/{$file}.xml")->assertOk();
    }

    allowGuestViewing(false);

    foreach (['posts-1', 'profiles-1', 'games'] as $file) {
        $this->get("/sitemaps/{$file}.xml")->assertNotFound();
    }
});

it('lists every page at the site\'s own address, whatever host the crawler asked', function () {
    config(['app.url' => 'https://site.example']);
    $post = Post::factory()->published()->create();

    $index = sitemapLocations($this->get('http://other.example/sitemap.xml')->assertOk()->getContent());
    $posts = sitemapLocations($this->get('http://other.example/sitemaps/posts-1.xml')->assertOk()->getContent());

    expect($index)->each->toStartWith('https://site.example/')
        ->and($posts)->toBe([canonical_post_url($post)])
        ->and($posts[0])->toStartWith('https://site.example/');
});

it('loads the posters of a file\'s videos at once, not one video at a time', function () {
    foreach (range(1, 4) as $video) {
        videoPostWithPosterVariants([], MediaVariantName::PostFeed640, MediaVariantName::PostDetail1920);
    }

    DB::enableQueryLog();
    $xml = $this->get('/sitemaps/posts-1.xml')->assertOk()->getContent();
    $variantQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'media_variants'))->count();
    DB::disableQueryLog();

    expect(substr_count($xml, '<image:image>'))->toBe(4)
        ->and($variantQueries)->toBe(1);
});

it('offers no games file while no game is live, and answers Not Found for it', function () {
    allowGames();
    Game::factory()->create(['status' => GameStatus::Draft]);

    expect(sitemapLocations($this->get('/sitemap.xml')->assertOk()->getContent()))->not->toContain(route('sitemaps.file', ['file' => 'games']));

    $this->get('/sitemaps/games.xml')->assertNotFound();
});

it('answers a numbered file past the last from the count, reading no page of rows at its offset', function () {
    Post::factory()->published()->create();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->get('/sitemaps/posts-7.xml')->assertNotFound();
    $offsetReads = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains(strtolower($query['query']), 'offset'));
    DB::disableQueryLog();

    expect($offsetReads)->toBeEmpty();

    // Kept as missing for the hour too: asked again, it reads nothing at all.
    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->get('/sitemaps/posts-7.xml')->assertNotFound();
    $posts = collect(DB::getQueryLog())->filter(fn (array $query): bool => preg_match('/from [`"]posts[`"]/', $query['query']) === 1);
    DB::disableQueryLog();

    expect($posts)->toBeEmpty();
});

it('splits posts and profiles across files by id, each address in exactly one file, none past its size', function () {
    // Two to a file, so a few rows fill three: the split is the same at the real size.
    app()->instance(SitemapQuery::class, new SitemapQuery(app(PostImagePresenter::class), 2));
    $publishedAt = now()->subDay();
    $authors = User::factory()->count(5)->create(['created_at' => now()->subDays(30), 'trust_level' => 10]);
    // Published at one and the same moment, so only the id can order them.
    $posts = $authors->map(fn (User $author): Post => Post::factory()->published()->for($author)->create(['published_at' => $publishedAt]));

    $index = sitemapLocations($this->get('/sitemap.xml')->assertOk()->getContent());

    foreach (['posts' => $posts->map(fn (Post $post): string => canonical_post_url($post)), 'profiles' => $authors->map(fn (User $author): string => route('profile.show', $author->public_username))] as $kind => $expected) {
        $files = array_map(
            fn (int $file): array => sitemapLocations($this->get("/sitemaps/{$kind}-{$file}.xml")->assertOk()->getContent()),
            [1, 2, 3],
        );

        expect($index)->toContain(route('sitemaps.file', ['file' => "{$kind}-3"]))
            ->not->toContain(route('sitemaps.file', ['file' => "{$kind}-4"]))
            ->and(array_map(count(...), $files))->toBe([2, 2, 1])
            // Every address once, in id order across the files.
            ->and(array_merge(...$files))->toBe($expected->values()->all());

        $this->get("/sitemaps/{$kind}-4.xml")->assertNotFound();
    }
});

it('builds a file the index lists even when it was kept as missing before it had rows', function () {
    app()->instance(SitemapQuery::class, new SitemapQuery(app(PostImagePresenter::class), 1));
    Post::factory()->published()->create();

    // Asked for before it exists: kept as missing for the hour.
    $this->get('/sitemaps/posts-2.xml')->assertNotFound();

    $second = Post::factory()->published()->create();
    $this->get('/sitemaps/posts-2.xml')->assertNotFound();

    // The index lists it now, so the address it gives answers.
    expect(sitemapLocations($this->get('/sitemap.xml')->getContent()))->toContain(route('sitemaps.file', ['file' => 'posts-2']))
        ->and(sitemapLocations($this->get('/sitemaps/posts-2.xml')->assertOk()->getContent()))->toBe([canonical_post_url($second)]);
});
