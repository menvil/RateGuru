<?php

use App\Actions\Posts\DeletePostAction;
use App\Livewire\Feed\PostFeed;
use App\Models\Follow;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\RatingVote;
use App\Models\User;
use Database\Seeders\DefaultRatingConfigurationSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

it('shows newly published post after upload event', function () {
    $user = User::factory()->trusted()->create();

    $component = Livewire::actingAs($user)
        ->test(PostFeed::class)
        ->assertSee('No posts yet');

    Post::factory()->published()->create([
        'user_id' => $user->id,
        'title' => 'New Uploaded Dish',
    ]);

    $component
        ->dispatch('post-uploaded')
        ->assertSee('New Uploaded Dish');
});

it('drops a post its author deleted from a feed split into pages', function () {
    // The endless feed's page takes the card out itself (EndlessFeedTest).
    splitFeedIntoPages();
    $author = User::factory()->create();
    $post = Post::factory()->published()->for($author)->create(['title' => 'Soon Deleted Dish']);

    $component = Livewire::actingAs($author)
        ->test(PostFeed::class)
        ->assertSee('Soon Deleted Dish');

    app(DeletePostAction::class)->handle($author, $post);

    $component
        ->dispatch('post-deleted', postId: $post->id)
        ->assertDontSee('Soon Deleted Dish');
});

it('draws a feed split into pages again for a count of comments', function () {
    // The endless feed's page puts the count on the card itself (EndlessFeedTest).
    splitFeedIntoPages();
    $post = Post::factory()->published()->create();
    $component = Livewire::test(PostFeed::class);

    $post->forceFill(['comments_count' => 1234])->save();

    $component->dispatch('comment-created', postId: $post->id)->assertSee('1,234');
    expect($component->effects)->toHaveKey('html');
});

it('renders empty feed state when there are no published posts', function () {
    Post::factory()->pending()->create(['title' => 'Pending Dish']);

    Livewire::test(PostFeed::class)
        ->assertSee('No posts yet')
        ->assertDontSee('Pending Dish');
});

it('has loading skeleton markup in place of a page being turned', function () {
    splitFeedIntoPages();

    Livewire::test(PostFeed::class)
        ->assertSee('data-testid="post-feed-loading"', false)
        ->assertSee('transition-opacity', false);
});

it('renders post cards using the post card component', function () {
    Post::factory()->published()->create(['title' => 'Sample Post']);

    Livewire::test(PostFeed::class)
        ->assertSee('data-testid="post-card"', false)
        ->assertSee('Sample Post');
});

it('renders an arbitrary active rating group on every feed card', function () {
    $post = Post::factory()->published()->create(['title' => 'Open Question']);
    $group = RatingGroup::factory()->create([
        'key' => 'confidence',
        'label' => 'Confidence',
    ]);
    RatingOption::factory()->for($group, 'group')->create([
        'key' => 'low',
        'label' => 'Low',
        'sort_order' => 10,
    ]);
    RatingOption::factory()->for($group, 'group')->create([
        'key' => 'high',
        'label' => 'High',
        'sort_order' => 20,
    ]);

    Livewire::test(PostFeed::class)
        ->assertSee('Open Question')
        ->assertSee('data-testid="post-card-rating-confidence"', false)
        ->assertSee('data-testid="rating-voting-confidence-'.$post->id.'"', false)
        ->assertSee('Confidence');
});

it('passes bulk loaded post card vote results and permissions into feed cards', function () {
    $this->seed(DefaultRatingConfigurationSeeder::class);

    $user = User::factory()->create();
    $post = Post::factory()->published()->create([
        'title' => 'Bulk Loaded Results',
    ]);

    $type = RatingGroup::query()->where('key', 'type')->firstOrFail();
    [$typeA, $typeB] = $type->options()->ordered()->get()->all();

    RatingVote::factory()->count(2)->for($post)->for($type, 'group')->for($typeA, 'option')->create();
    RatingVote::factory()->count(2)->for($post)->for($type, 'group')->for($typeB, 'option')->create();
    // Current user's vote makes the histogram show (typeA=3, typeB=2, total=5)
    RatingVote::factory()->for($post)->for($type, 'group')->for($typeA, 'option')->create(['user_id' => $user->id]);

    Livewire::actingAs($user)
        ->test(PostFeed::class)
        ->assertSee('Bulk Loaded Results')
        ->assertSee('60% (3)')
        ->assertSee('40% (2)');
});

it('fetches only the first card image eagerly, at high priority, and the rest lazily', function () {
    Post::factory()->published()->withImage(path: 'posts/1/first.jpg')->create(['published_at' => now()]);
    Post::factory()->published()->withImage(path: 'posts/2/second.jpg')->create(['published_at' => now()->subMinute()]);

    $images = livewireDom($this->get(route('feed', ['sort' => 'newest']))->assertOk()->getContent())
        ->query("//*[@data-testid='post-card-image-open']//img");

    expect($images)->toHaveCount(2)
        ->and($images->item(0)->hasAttribute('loading'))->toBeFalse()
        ->and($images->item(0)->getAttribute('fetchpriority'))->toBe('high')
        ->and($images->item(1)->getAttribute('loading'))->toBe('lazy')
        ->and($images->item(1)->hasAttribute('fetchpriority'))->toBeFalse();
});

it('serves the original image with no srcset while its variants have not been generated', function () {
    Post::factory()->published()->withImage(path: 'posts/1/original.jpg')->create();

    $image = livewireDom($this->get(route('feed'))->assertOk()->getContent())
        ->query("//*[@data-testid='post-card-image-open']//img")->item(0);

    expect($image?->getAttribute('src'))->toContain('posts/1/original.jpg')
        ->and($image?->hasAttribute('srcset'))->toBeFalse();
});

it('reads the viewer\'s votes and saves for the whole page at once, however many cards it shows', function () {
    ProjectSettings::factory()->create(['feature_flags' => ['show_saved_posts' => true]]);
    $viewer = User::factory()->create();

    /** @return array{votes: int, saves: int, lookups: int} */
    $queriesOn = function (int $cards) use ($viewer): array {
        Post::query()->forceDelete();
        Post::factory()->count($cards)->published()->create();
        $queries = ['votes' => 0, 'saves' => 0, 'lookups' => 0];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            // Quoting stripped: PostgreSQL quotes "post_votes", MariaDB `post_votes`.
            $sql = str_replace(['"', '`'], '', $query->sql);

            match (true) {
                str_contains($sql, 'from post_votes') => $queries['votes']++,
                str_contains($sql, 'from post_saves') => $queries['saves']++,
                preg_match('/from posts where posts.id = \?/', $sql) === 1 => $queries['lookups']++,
                default => null,
            };
        });

        Livewire::actingAs($viewer)->test(PostFeed::class);

        return $queries;
    };

    $three = $queriesOn(3);

    // Each read made, once for the page, whatever its size.
    expect($three['votes'])->toBeGreaterThan(0)
        ->and($three['saves'])->toBeGreaterThan(0)
        ->and($queriesOn(9))->toBe($three);
});

it('draws every card\'s rating questions from the groups the feed already read', function () {
    $this->seed(DefaultRatingConfigurationSeeder::class);
    $viewer = User::factory()->create();

    $queriesOn = function (int $cards) use ($viewer): int {
        Post::query()->forceDelete();
        Post::factory()->count($cards)->published()->create();
        $queries = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            if (str_contains(str_replace(['"', '`'], '', $query->sql), 'from rating_groups')) {
                $queries++;
            }
        });

        Livewire::actingAs($viewer)->test(PostFeed::class);

        return $queries;
    };

    expect($queriesOn(2))->toBe($queriesOn(6));
});

it('says a search found nothing in the authors\' feed too, not that the authors have posted nothing', function () {
    $reader = User::factory()->create();
    $author = User::factory()->create();
    Follow::factory()->create(['follower_id' => $reader->id, 'author_id' => $author->id]);
    Post::factory()->for($author)->published()->create(['title' => 'Lemon tart']);

    Livewire::actingAs($reader)
        ->test(PostFeed::class, ['followingOnly' => true, 'search' => 'pavlova'])
        ->assertSee(__('ui.feed.no_results_title'))
        ->assertDontSee(__('ui.feed.following_empty_title'));
});
