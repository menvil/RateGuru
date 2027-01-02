<?php

use App\Actions\Posts\DeletePostAction;
use App\Enums\PostStatus;
use App\Livewire\Feed\FeedPage;
use App\Livewire\Feed\PostFeed;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DefaultRatingConfigurationSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The endless feed (docs/architecture/performance.md, "The endless feed"):
 * asked for more, the feed answers with the cards of the posts that come
 * next, once each and none left out, however the feed changed while it was
 * looked through. Its first page, with the numbered links crawlers follow, is
 * the page it always was; Project settings can split it into pages again.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-22 12:00:00'));
    config()->set('feed.default_per_page', 3);
});

/**
 * Published posts, the newest first: `Post 1`, `Post 2`, …
 *
 * @return list<int> their ids, in that order
 */
function feedOf(int $count, array $attributes = []): array
{
    return collect(range(1, $count))
        ->map(fn (int $number): int => Post::factory()->published()->create([
            'title' => "Post {$number}",
            'published_at' => now()->subMinutes($number),
            'created_at' => now()->subMinutes($number),
            ...$attributes,
        ])->id)
        ->all();
}

/** @return list<int> the posts whose cards this markup holds, in its order */
function cardsIn(string $html): array
{
    preg_match_all('/data-post-id="(\d+)"/', $html, $matches);

    return array_map(intval(...), $matches[1]);
}

/** @return list<int> the posts the feed goes on with */
function moreOf(Testable $feed): array
{
    return cardsIn((string) ($feed->call('more')->effects['returns'][0] ?? ''));
}

it('goes on with the posts that come next until there are none, and then answers with nothing', function () {
    $posts = feedOf(8);

    $feed = Livewire::test(PostFeed::class)->assertSet('hasMore', true);

    expect(cardsIn($feed->html()))->toBe(array_slice($posts, 0, 3))
        ->and(moreOf($feed))->toBe(array_slice($posts, 3, 3))
        ->and($feed->get('hasMore'))->toBeTrue()
        ->and(moreOf($feed))->toBe(array_slice($posts, 6))
        ->and($feed->get('hasMore'))->toBeFalse()
        ->and(moreOf($feed))->toBe([]);
});

it('shows no post twice and leaves none out while posts are published, deleted and voted on', function (string $sort) {
    $posts = feedOf(9);
    // Nine different scores, so each order is its own.
    foreach ($posts as $index => $id) {
        Post::query()->whereKey($id)->update(['upvotes_count' => 90 - $index * 10, 'hot_score' => 90 - $index * 10]);
    }

    $feed = Livewire::test(PostFeed::class, ['sort' => $sort]);
    $seen = cardsIn($feed->html());

    // Above the feed's beginning: it waits for the feed to be opened again.
    $this->travel(1)->minutes();
    $new = Post::factory()->published()->create(['published_at' => now(), 'upvotes_count' => 500, 'hot_score' => 500]);
    // One shown is gone, so every place after it moves up; the last one is suddenly the strongest.
    Post::query()->whereKey($seen[0])->delete();
    Post::query()->whereKey(end($posts))->update(['upvotes_count' => 400, 'hot_score' => 400]);

    while ($next = moreOf($feed)) {
        $seen = [...$seen, ...$next];
    }

    expect($seen)->toHaveCount(9)
        ->and(array_unique($seen))->toHaveCount(9)
        ->and($seen)->toEqualCanonicalizing($posts)
        ->not->toContain($new->id);
})->with(['newest', 'top', 'hot']);

it('goes on in one order where posts are equal: the latest first', function (string $sort) {
    // As popular and as old as one another, and more of them than two pages hold.
    $posts = Post::factory()->published()->count(8)->create(['upvotes_count' => 5, 'hot_score' => 5, 'published_at' => now()->subHour(), 'created_at' => now()->subHour()])->modelKeys();

    $feed = Livewire::test(PostFeed::class, ['sort' => $sort]);

    expect([...cardsIn($feed->html()), ...moreOf($feed), ...moreOf($feed)])->toBe(array_reverse($posts));
})->with(['newest', 'top', 'hot']);

it('keeps to what the visitor asked for', function () {
    $kept = feedOf(5, ['title' => 'Sunset at the pier']);
    Post::factory()->published()->count(4)->create(['title' => 'Something else', 'published_at' => now()->subMinute()]);

    $feed = Livewire::test(PostFeed::class, ['search' => 'Sunset']);

    expect([...cardsIn($feed->html()), ...moreOf($feed)])->toBe($kept)
        ->and($feed->get('hasMore'))->toBeFalse();
});

it('is the page a link to a later page asks for, with the numbered links around it', function () {
    $posts = feedOf(11);

    $feed = Livewire::withQueryParams(['page' => 2])->test(PostFeed::class)->assertSet('endless', false);

    expect(cardsIn($feed->html()))->toBe(array_slice($posts, 3, 3))
        ->and(moreOf($feed))->toBe([])
        ->and(livewireDom($feed)->query("//nav//*[@aria-current='page' and normalize-space()='2']")->length)->toBe(1);
});

it('keeps the strong posts in other languages at their places, and ends with those the feed ran out before', function () {
    app()->setLocale('ru');
    ProjectSettings::factory()->create(['language_ranking' => ['enabled' => true, 'hit_every' => 4]]);
    $posts = feedOf(8, ['language' => 'ru']);
    // As strong as one another, so all three are hits, the latest first.
    $strong = collect(range(1, 3))->map(fn (): int => Post::factory()->published()->create(['language' => 'de', 'upvotes_count' => 300, 'published_at' => now()->subHours(30)])->id)->reverse()->values()->all();

    $feed = Livewire::test(PostFeed::class);

    expect($feed->get('hitIds'))->toBe($strong)
        ->and(cardsIn($feed->html()))->toBe([$posts[0], $posts[1], $posts[2]])
        ->and(moreOf($feed))->toBe([$strong[0], $posts[3], $posts[4]])
        ->and(moreOf($feed))->toBe([$posts[5], $strong[1], $posts[6]])
        ->and(moreOf($feed))->toBe([$posts[7], $strong[2]])
        ->and($feed->get('hasMore'))->toBeFalse();
});

it('reads only the strong post it places, not all that wait', function () {
    app()->setLocale('ru');
    ProjectSettings::factory()->create(['language_ranking' => ['enabled' => true, 'hit_every' => 4]]);
    feedOf(8, ['language' => 'ru']);
    Post::factory()->published()->count(3)->create(['language' => 'de', 'upvotes_count' => 300, 'published_at' => now()->subHours(30)]);
    $feed = Livewire::test(PostFeed::class);
    $read = 0;
    Post::retrieved(function () use (&$read) {
        $read++;
    });

    // The three cards drawn, and the one past them that says there are more.
    expect(moreOf($feed))->toHaveCount(3)
        ->and($read)->toBeLessThanOrEqual(5);
});

it('reads the next posts\' cards at once, however many, without counting the feed again', function () {
    $this->seed(DefaultRatingConfigurationSeeder::class);
    ProjectSettings::factory()->create(['feature_flags' => ['show_saved_posts' => true]]);
    $this->actingAs(User::factory()->create());
    foreach (range(1, 14) as $number) {
        Post::factory()->published()->withImage()->create(['published_at' => now()->subMinutes($number)]);
    }

    $read = function (int $perPage): array {
        config()->set('feed.default_per_page', $perPage);
        $feed = Livewire::test(PostFeed::class);
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $cards = count(moreOf($feed));

        return [$cards, $queries];
    };

    [$few, $forFew] = $read(2);
    [$many, $forMany] = $read(6);

    expect([$few, $many])->toBe([2, 6])
        ->and(array_filter($forMany, fn (string $sql): bool => str_contains($sql, 'count(*)') && str_contains($sql, 'from "posts"')))->toBe([])
        // One query for each thing the cards are drawn from — votes, saves, ratings, pictures — and none for each card.
        ->and(count($forMany))->toBe(count($forFew));
});

it('draws only the first of its own pictures at once, and those it goes on with as they come near', function () {
    foreach (range(1, 6) as $number) {
        Post::factory()->published()->withImage()->create(['published_at' => now()->subMinutes($number)]);
    }

    $html = (string) Livewire::test(PostFeed::class)->call('more')->effects['returns'][0];

    expect(substr_count($html, '<img'))->toBeGreaterThanOrEqual(3)
        ->and($html)->not->toContain('fetchpriority="high"');
});

it('keeps the numbered links in the page for crawlers', function () {
    feedOf(7);

    $page = $this->get(route('feed'))->assertOk()->getContent();
    $links = livewireDom($page)->query("//*[@data-testid='endless-feed-pages' and @x-show='false']//a[contains(@href, 'page=')]");

    expect(collect($links)->map(fn (DOMElement $link): string => $link->getAttribute('href'))->unique()->values()->all())->toBe([url('/?page=2'), url('/?page=3')])
        ->and(cardsIn($this->get('/?page=3')->getContent()))->toHaveCount(1);
});

it('is split into pages again by Project settings, at any address of the feed', function () {
    splitFeedIntoPages();
    $posts = feedOf(5);

    $feed = Livewire::test(PostFeed::class)
        ->assertSet('endless', false)
        ->assertDontSee('data-testid="endless-feed"', false)
        ->assertSee('data-testid="post-feed-loading"', false);

    expect(moreOf($feed))->toBe([])
        ->and(cardsIn($feed->call('nextPage')->html()))->toBe(array_slice($posts, 3));
});

it('is taken from a component whose posts shown nobody but it can change', function (string $property, mixed $value) {
    feedOf(4);

    expect(fn () => Livewire::test(PostFeed::class)->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class);
})->with([
    'the posts shown' => ['shown', []],
    'whether there are more' => ['hasMore', true],
    'when it was opened' => ['openedAt', '2030-01-01'],
    'whether it is endless' => ['endless', false],
]);

it('goes back to its beginning for a post just uploaded', function () {
    $author = User::factory()->trusted()->create();
    $posts = feedOf(7);
    $feed = Livewire::actingAs($author)->test(PostFeed::class);
    moreOf($feed);
    $this->travel(1)->minutes();
    $new = Post::factory()->published()->for($author)->create(['published_at' => now()]);

    $feed->dispatch('post-uploaded')->assertDispatched('feed-started-over');

    expect(cardsIn($feed->html()))->toBe([$new->id, $posts[0], $posts[1]])
        ->and(moreOf($feed))->toBe([$posts[2], $posts[3], $posts[4]]);
});

/**
 * Sends the feed these in one request, as the page does with what it asked for while an answer was on its way: a post
 * deleted as one is uploaded, or the next posts asked for meanwhile.
 *
 * @param  list<string>  $names  the calls in the order they are sent: `more`, or one of `$events`
 * @param  array<string, array{0: string, 1: array<string, mixed>}>  $events  by name, an event the feed hears and what it carries
 * @return list<mixed> what each call answered, in that order
 */
function inOneRequest(Testable $feed, array $names, array $events): array
{
    $feed->update(calls: array_map(fn (string $name): array => $name === 'more'
        ? ['method' => 'more', 'params' => [], 'path' => '']
        : ['method' => '__dispatch', 'params' => $events[$name], 'path' => ''], $names));

    return $feed->effects['returns'];
}

it('goes back to its beginning for a post just uploaded, whatever comes in the same request', function (array $names) {
    $author = User::factory()->trusted()->create();
    $posts = feedOf(9);
    $feed = Livewire::actingAs($author)->test(PostFeed::class);
    moreOf($feed);
    $this->travel(1)->minutes();
    $new = Post::factory()->published()->for($author)->create(['published_at' => now()]);
    Post::query()->whereKey($posts[1])->delete();

    inOneRequest($feed, $names, [
        'uploaded' => ['post-uploaded', ['postId' => $new->id]],
        'deleted' => ['post-deleted', ['postId' => $posts[1]]],
        'commented' => ['comment-created', ['postId' => $posts[0]]],
    ]);

    // Drawn again from the new post, without the one deleted, and going on from there.
    $feed->assertDispatched('feed-started-over');
    expect($feed->effects)->toHaveKey('html')
        ->and(cardsIn($feed->html()))->toBe([$new->id, $posts[0], $posts[2]])
        ->and($feed->get('shown'))->toBe([$new->id, $posts[0], $posts[2]])
        ->and(moreOf($feed))->toBe([$posts[3], $posts[4], $posts[5]]);
})->with([
    'and a post deleted' => [['uploaded', 'deleted']],
    'after a post deleted' => [['deleted', 'uploaded']],
    'after a count of comments' => [['commented', 'uploaded']],
    'and the next posts asked for' => [['uploaded', 'more']],
    'after the next posts asked for' => [['more', 'uploaded']],
    'and a post deleted and the next posts asked for' => [['uploaded', 'deleted', 'more']],
    'after a post deleted and the next posts asked for' => [['deleted', 'more', 'uploaded']],
]);

it('answers no next posts once a post just uploaded is heard in the same request', function () {
    $author = User::factory()->trusted()->create();
    feedOf(9);
    $feed = Livewire::actingAs($author)->test(PostFeed::class);
    $this->travel(1)->minutes();
    $new = Post::factory()->published()->for($author)->create(['published_at' => now()]);

    expect(inOneRequest($feed, ['uploaded', 'more'], ['uploaded' => ['post-uploaded', ['postId' => $new->id]]])[1])->toBe('')
        ->and(cardsIn($feed->html())[0])->toBe($new->id);
});

it('draws every post it shows once it goes back to its beginning, for the page to know the next posts asked for before', function () {
    $author = User::factory()->trusted()->create();
    $posts = feedOf(9);
    $feed = Livewire::actingAs($author)->test(PostFeed::class);
    $this->travel(1)->minutes();
    $new = Post::factory()->published()->for($author)->create(['published_at' => now()]);
    Post::query()->whereKey([$posts[0], $posts[1]])->delete();

    $brought = cardsIn((string) inOneRequest($feed, ['deleted', 'more', 'uploaded'], [
        'deleted' => ['post-deleted', ['postId' => $posts[0]]],
        'uploaded' => ['post-uploaded', ['postId' => $new->id]],
    ])[1]);

    // The next posts were read before the upload was heard, and one of them has moved up into the first page, drawn
    // again: the page puts after its last card only those among the posts shown and not on it already (rgEndlessFeed's
    // put()). Every post shown is on it, so none of these is put, and the rest are still to come.
    expect($brought)->toBe([$posts[3], $posts[4], $posts[5]])
        ->and(cardsIn($feed->html()))->toBe([$new->id, $posts[2], $posts[3]])
        ->and($feed->get('shown'))->toBe(cardsIn($feed->html()))
        ->and(moreOf($feed))->toBe([$posts[4], $posts[5], $posts[6]]);
});

it('is not drawn again for a post deleted as the next posts are asked for', function (array $names) {
    $posts = feedOf(9);
    $feed = Livewire::test(PostFeed::class);
    Post::query()->whereKey($posts[1])->delete();

    $returns = inOneRequest($feed, $names, ['deleted' => ['post-deleted', ['postId' => $posts[1]]]]);

    $feed->assertNotDispatched('feed-started-over');
    expect($feed->effects)->not->toHaveKey('html')
        ->and(cardsIn((string) $returns[array_search('more', $names, true)]))->toBe([$posts[3], $posts[4], $posts[5]])
        ->and($feed->get('shown'))->toBe([$posts[0], $posts[2], $posts[3], $posts[4], $posts[5]])
        ->and(moreOf($feed))->toBe([$posts[6], $posts[7], $posts[8]]);
})->with([
    'deleted first' => [['deleted', 'more']],
    'asked for first' => [['more', 'deleted']],
]);

it('is not drawn again for a post deleted or hidden, whose card the page takes out itself', function (string $event) {
    $author = User::factory()->create();
    feedOf(7);
    $gone = Post::factory()->published()->for($author)->create(['published_at' => now()]);
    $feed = Livewire::actingAs($author)->test(PostFeed::class);

    $event === 'post-deleted'
        ? app(DeletePostAction::class)->handle($author, $gone)
        : $gone->forceFill(['status' => PostStatus::Hidden])->save();
    $feed->dispatch($event, postId: $gone->id, action: 'hidden');

    expect($feed->effects)->not->toHaveKey('html')
        ->and($feed->html())->toContain('x-on:post-deleted.window="take($event.detail.postId)"')
        ->and(count(moreOf($feed)))->toBe(3);
})->with(['post-deleted', 'post-moderated']);

it('is drawn again when its last post is gone, to say so', function () {
    $author = User::factory()->create();
    $post = Post::factory()->published()->for($author)->create();
    $feed = Livewire::actingAs($author)->test(PostFeed::class)->assertDontSee(__('ui.feed.no_posts_title'));

    app(DeletePostAction::class)->handle($author, $post);

    $feed->dispatch('post-deleted', postId: $post->id)->assertSee(__('ui.feed.no_posts_title'));
});

it('brings a hidden post put back with its next posts', function () {
    $moderator = User::factory()->moderator()->create();
    $posts = feedOf(4);
    $feed = Livewire::actingAs($moderator)->test(PostFeed::class);
    moreOf($feed);
    expect($feed->get('hasMore'))->toBeFalse();

    Post::query()->whereKey($posts[1])->update(['status' => PostStatus::Hidden]);
    $feed->dispatch('post-moderated', postId: $posts[1], action: 'hidden');
    expect(moreOf($feed))->toBe([]);

    Post::query()->whereKey($posts[1])->update(['status' => PostStatus::Published]);
    $feed->dispatch('post-moderated', postId: $posts[1], action: 'restored');

    expect($feed->get('hasMore'))->toBeTrue()
        ->and(moreOf($feed))->toBe([$posts[1]])
        ->and($feed->get('hasMore'))->toBeFalse();
});

it('tells the page a post\'s count of comments, for its card alone', function () {
    $posts = feedOf(5);
    $feed = Livewire::test(PostFeed::class);
    Post::query()->whereKey($posts[1])->update(['comments_count' => 1234]);

    // As the card writes it, in the reader's language.
    $feed->dispatch('comment-created', postId: $posts[1])
        ->assertDispatched('post-comments-counted', postId: $posts[1], shown: '1,234', label: '1,234 comments');

    expect($feed->effects)->not->toHaveKey('html');

    // One the feed has not come to yet is counted when it does.
    $feed->dispatch('comment-created', postId: $posts[4])->assertNotDispatched('post-comments-counted');
});

it('hears which post the panel opens and closes, for the cards it brings back near the screen', function () {
    feedOf(4);

    // A card far from the screen waits in a box and hears nothing meanwhile (resources/js/feed-window.js): the feed
    // keeps the open post for it, as each card hears it.
    expect(Livewire::test(PostFeed::class)->html())
        ->toContain('x-on:post-selected.window="selection = $event.detail.postId"')
        ->toContain('x-on:clear-selected-post.window="selection = null"');
});

it('carries a member\'s own controls on the cards it goes on with', function () {
    ProjectSettings::factory()->create(['feature_flags' => ['show_saved_posts' => true]]);
    $member = User::factory()->create();
    $posts = feedOf(5);

    $html = (string) Livewire::actingAs($member)->test(PostFeed::class)->call('more')->effects['returns'][0];

    expect(substr_count($html, 'wire:name="posts.save-post-button"'))->toBe(2)
        ->and($html)->toContain('data-testid="post-upvote-button-'.$posts[3].'"');
});

it('is the SFW feed\'s way on too', function () {
    config()->set('feed.default_per_page', 2);
    $safe = feedOf(3, ['content_rating' => 'sfw']);
    feedOf(3, ['content_rating' => 'nsfw']);

    $feed = Livewire::test(PostFeed::class, ['mode' => 'sfw']);

    expect([...cardsIn($feed->html()), ...moreOf($feed)])->toBe($safe);

    Livewire::test(FeedPage::class, ['sfw' => true])->assertSee('data-testid="endless-feed"', false);
});
