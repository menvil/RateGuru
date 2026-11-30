<?php

use App\Enums\ContentRating;
use App\Enums\FeedContentMode;
use App\Livewire\Profile\ProfilePage;
use App\Models\Post;
use App\Models\User;
use App\Queries\Feed\FeedQuery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * Which posts the feed and a profile show by their picture's rating: the NSFW
 * ones and those not rated yet by default (feed.content_mode), only the SFW
 * ones with ?mode=sfw, everything with ?mode=all — and an owner always every
 * post of their own on their profile.
 */
function ratedFeedPosts(?User $author = null): void
{
    foreach (['Rated SFW' => ContentRating::Sfw, 'Rated NSFW' => ContentRating::Nsfw, 'Not rated yet' => ContentRating::Unknown] as $title => $rating) {
        Post::factory()->published()->create([
            'title' => $title,
            'content_rating' => $rating,
            ...($author !== null ? ['user_id' => $author->id] : []),
        ]);
    }
}

it('reads ?mode= as a content mode, and anything else as the configured default', function () {
    expect(FeedContentMode::fromQuery('sfw'))->toBe(FeedContentMode::Sfw)
        ->and(FeedContentMode::fromQuery(' ALL '))->toBe(FeedContentMode::All)
        ->and(FeedContentMode::fromQuery('nsfw'))->toBe(FeedContentMode::Nsfw)
        ->and(FeedContentMode::fromQuery(null))->toBe(FeedContentMode::Nsfw)
        ->and(FeedContentMode::fromQuery('everything'))->toBe(FeedContentMode::Nsfw);

    config(['feed.content_mode' => 'all']);
    expect(FeedContentMode::fromQuery(''))->toBe(FeedContentMode::All);

    config(['feed.content_mode' => 'nonsense']);
    expect(FeedContentMode::fromQuery(''))->toBe(FeedContentMode::Nsfw);
});

it('shows in the feed the NSFW posts and those not rated yet by default, only the SFW ones with ?mode=sfw, and all with ?mode=all', function (string $query, array $seen, array $unseen) {
    ratedFeedPosts();

    $page = $this->get('/'.$query)->assertOk();

    foreach ($seen as $title) {
        $page->assertSee($title);
    }

    foreach ($unseen as $title) {
        $page->assertDontSee($title);
    }
})->with([
    'the default' => ['', ['Rated NSFW', 'Not rated yet'], ['Rated SFW']],
    'nsfw' => ['?mode=nsfw', ['Rated NSFW', 'Not rated yet'], ['Rated SFW']],
    'sfw' => ['?mode=sfw', ['Rated SFW'], ['Rated NSFW', 'Not rated yet']],
    'all' => ['?mode=all', ['Rated SFW', 'Rated NSFW', 'Not rated yet'], []],
    'something else' => ['?mode=whatever', ['Rated NSFW', 'Not rated yet'], ['Rated SFW']],
]);

it('picks the strong posts placed through the feed from the mode\'s posts alone', function () {
    $now = CarbonImmutable::now();

    foreach ([ContentRating::Sfw, ContentRating::Nsfw] as $rating) {
        Post::factory()->published()->create([
            'content_rating' => $rating, 'language' => 'de', 'published_at' => $now->subHour(), 'upvotes_count' => 40,
        ]);
    }

    $feed = app(FeedQuery::class);
    $sfw = Post::query()->where('content_rating', ContentRating::Sfw)->value('id');
    $nsfw = Post::query()->where('content_rating', ContentRating::Nsfw)->value('id');

    expect($feed->hitCandidates('en', null, 100, $now, contentMode: FeedContentMode::Sfw))->toBe([$sfw])
        ->and($feed->hitCandidates('en', null, 100, $now, contentMode: FeedContentMode::Nsfw))->toBe([$nsfw])
        ->and($feed->hitCandidates('en', null, 100, $now))->toEqualCanonicalizing([$sfw, $nsfw]);
});

it('shows a profile in the visitor\'s mode, but its owner every post of their own', function () {
    $author = User::factory()->create(['username' => 'mode_author']);
    ratedFeedPosts($author);

    Livewire::test(ProfilePage::class, ['username' => 'mode_author'])
        ->assertSee('Rated NSFW')->assertSee('Not rated yet')->assertDontSee('Rated SFW');
    Livewire::withQueryParams(['mode' => 'sfw'])->test(ProfilePage::class, ['username' => 'mode_author'])
        ->assertSee('Rated SFW')->assertDontSee('Rated NSFW');
    Livewire::actingAs($author)->test(ProfilePage::class, ['username' => 'mode_author'])
        ->assertSee('Rated SFW')->assertSee('Rated NSFW')->assertSee('Not rated yet');
});

it('gives each narrowing mode on PostgreSQL an index of its own posts, newest first', function () {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Partial indexes are PostgreSQL\'s.');
    }

    $indexes = collect(DB::select("SELECT indexname, indexdef FROM pg_indexes WHERE tablename = 'posts'"))->pluck('indexdef', 'indexname');

    expect($indexes['posts_rated_sfw_published_index'] ?? '')->toContain('(published_at DESC, id DESC)')->toContain("content_rating)::text = 'sfw'")
        ->and($indexes['posts_not_sfw_published_index'] ?? '')->toContain('(published_at DESC, id DESC)')->toContain("content_rating)::text <> 'sfw'");
});
