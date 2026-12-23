<?php

use App\Enums\CommentStatus;
use App\Models\Comment;
use App\Models\Post;
use App\Queries\Comments\CommentListQuery;

it('orders top-level comments by score with a stable timestamp and id fallback', function () {
    $post = Post::factory()->published()->create();
    $createdAt = now();

    $lowerScore = Comment::factory()->for($post)->create([
        'status' => CommentStatus::Visible,
        'upvotes_count' => 5,
        'downvotes_count' => 2,
        'created_at' => $createdAt,
    ]);
    $firstHigherScore = Comment::factory()->for($post)->create([
        'status' => CommentStatus::Visible,
        'upvotes_count' => 5,
        'downvotes_count' => 1,
        'created_at' => $createdAt,
    ]);
    $secondHigherScore = Comment::factory()->for($post)->create([
        'status' => CommentStatus::Visible,
        'upvotes_count' => 5,
        'downvotes_count' => 1,
        'created_at' => $createdAt,
    ]);

    $comments = app(CommentListQuery::class)->get($post->id, 'top', 5);

    expect($comments->modelKeys())->toBe([
        $secondHigherScore->id,
        $firstHigherScore->id,
        $lowerScore->id,
    ]);
});

it('orders top-level comments by total engagement', function () {
    $post = Post::factory()->published()->create();
    $quiet = Comment::factory()->for($post)->create([
        'status' => CommentStatus::Visible,
        'upvotes_count' => 2,
        'downvotes_count' => 0,
    ]);
    $active = Comment::factory()->for($post)->create([
        'status' => CommentStatus::Visible,
        'upvotes_count' => 2,
        'downvotes_count' => 3,
    ]);

    $comments = app(CommentListQuery::class)->get($post->id, 'hot', 5);

    expect($comments->modelKeys())->toBe([$active->id, $quiet->id]);
});

it('counts visible comments without loading hidden rows', function () {
    $post = Post::factory()->published()->create();
    $parent = Comment::factory()->for($post)->create(['status' => CommentStatus::Visible]);
    Comment::factory()->for($post)->create([
        'parent_id' => $parent->id,
        'status' => CommentStatus::Visible,
    ]);
    Comment::factory()->for($post)->create(['status' => CommentStatus::Hidden]);

    $query = app(CommentListQuery::class);

    expect($query->countVisible($post->id))->toBe(2)
        ->and($query->countRenderableTopLevel($post->id))->toBe(1);
});

it('lists no thread for a post that is not public, whatever id is asked for', function (Post $post) {
    $root = Comment::factory()->for($post)->create(['status' => CommentStatus::Visible]);
    Comment::factory()->for($post)->create(['status' => CommentStatus::Visible, 'parent_id' => $root->id]);

    $query = app(CommentListQuery::class);

    expect($query->get($post->id, 'top', 5))->toBeEmpty()
        ->and($query->countVisible($post->id))->toBe(0)
        ->and($query->countRenderableTopLevel($post->id))->toBe(0);
})->with([
    'hidden by a moderator' => fn (): Post => Post::factory()->hidden()->create(),
    'waiting for review' => fn (): Post => Post::factory()->pending()->create(),
    'deleted by its author' => function (): Post {
        $post = Post::factory()->published()->create();
        $post->delete();

        return $post;
    },
]);

it('lists at most a bounded page of a thread, however many are asked for', function () {
    $post = Post::factory()->published()->create();
    Comment::factory()->for($post)->count(CommentListQuery::MOST_ROOTS + 1)->create(['status' => CommentStatus::Visible]);

    expect(app(CommentListQuery::class)->get($post->id, 'newest', 100000))->toHaveCount(CommentListQuery::MOST_ROOTS);
});

/*
 * The viewer's language first: comments in it, and the viewer's own whatever language they were read as, ahead of
 * the rest — each group in the chosen order; replies stay in theirs.
 */

it('puts comments in the viewer\'s language first, each group in the chosen order', function () {
    $post = Post::factory()->published()->create();
    $english = Comment::factory()->for($post)->create(['language' => 'en', 'upvotes_count' => 30, 'created_at' => now()->subMinutes(5)]);
    // The better liked of the two Russian comments is the older, so Top and Newest order them differently.
    $russian = Comment::factory()->for($post)->create(['language' => 'ru', 'upvotes_count' => 2, 'created_at' => now()->subMinutes(3)]);
    $betterRussian = Comment::factory()->for($post)->create(['language' => 'ru', 'upvotes_count' => 9, 'created_at' => now()->subMinutes(4)]);
    $emoji = Comment::factory()->for($post)->create(['language' => null, 'upvotes_count' => 50, 'created_at' => now()->subMinutes(2)]);

    expect(app(CommentListQuery::class)->get($post->id, 'top', 10, 'ru')->pluck('id')->all())
        ->toBe([$betterRussian->id, $russian->id, $emoji->id, $english->id])
        ->and(app(CommentListQuery::class)->get($post->id, 'newest', 10, 'ru')->pluck('id')->all())
        ->toBe([$russian->id, $betterRussian->id, $emoji->id, $english->id])
        ->and(app(CommentListQuery::class)->get($post->id, 'top', 10)->pluck('id')->all())
        ->toBe([$emoji->id, $english->id, $betterRussian->id, $russian->id]);
});

it('puts the viewer\'s own comment first whatever language it was read as', function () {
    $post = Post::factory()->published()->create();
    $russian = Comment::factory()->for($post)->create(['language' => 'ru', 'created_at' => now()->subMinutes(5)]);
    $own = Comment::factory()->for($post)->create(['language' => 'bg', 'created_at' => now()->subMinutes(9)]);
    $other = Comment::factory()->for($post)->create(['language' => 'de', 'created_at' => now()]);

    expect(app(CommentListQuery::class)->get($post->id, 'newest', 10, 'ru', $own->user_id)->pluck('id')->all())
        ->toBe([$russian->id, $own->id, $other->id]);
});

/*
 * Each thread's first replies, numbered within it by one window over every thread on the page: all of a thread
 * asked for whole, and a reply asked for by id wherever it falls.
 */

it('reads each thread\'s first replies in order, a whole thread, and a kept reply', function () {
    $post = Post::factory()->published()->create();
    $threads = collect(range(1, 2))->map(function (int $thread) use ($post): array {
        $root = Comment::factory()->for($post)->create(['created_at' => now()->subDays($thread)]);
        // Written newest id first, so the order is the replies' dates, not their ids.
        $replies = collect(range(6, 1))->map(fn (int $n): Comment => Comment::factory()->for($post)->create([
            'parent_id' => $root->id,
            'created_at' => now()->subHours(20)->addMinutes($n),
        ]))->sortBy('created_at')->values();

        return [$root, $replies];
    });
    [[$whole, $wholeReplies], [$capped, $cappedReplies]] = $threads->all();
    $kept = $cappedReplies[4];

    $list = app(CommentListQuery::class)->get($post->id, 'newest', 5, wholeThreads: [$whole->id], keptReplies: [$kept->id])->keyBy('id');
    $positions = fn (Comment $root): array => $root->replies->map(fn (Comment $reply): int => (int) $reply->getAttribute('reply_position'))->all();

    expect($list[$whole->id]->replies->modelKeys())->toBe($wholeReplies->pluck('id')->all())
        ->and($positions($list[$whole->id]))->toBe([1, 2, 3, 4, 5, 6])
        ->and($list[$capped->id]->replies->modelKeys())->toBe([...$cappedReplies->take(CommentListQuery::FIRST_REPLIES)->pluck('id')->all(), $kept->id])
        ->and($positions($list[$capped->id]))->toBe([1, 2, 3, 5])
        ->and($list->map(fn (Comment $root): int => (int) $root->getAttribute('visible_replies_count'))->all())->toBe([$whole->id => 6, $capped->id => 6]);
});

/*
 * A thread on its own: where it comes in the list (placeOf()), for a link to it, and the whole of it
 * (wholeThread()), for its "Show more replies".
 */

it('finds a top-level comment\'s place in the order the list is drawn in', function () {
    $post = Post::factory()->published()->create();
    $liked = Comment::factory()->for($post)->create(['language' => 'en', 'upvotes_count' => 9, 'created_at' => now()->subDay()]);
    Comment::factory()->for($post)->create(['language' => 'en', 'created_at' => now()->subHour()]);
    $russian = Comment::factory()->for($post)->create(['language' => 'ru', 'created_at' => now()]);
    $query = app(CommentListQuery::class);

    expect($query->placeOf($post->id, $liked->id, 'top'))->toBe(1)
        ->and($query->placeOf($post->id, $liked->id, 'newest'))->toBe(3)
        ->and($query->placeOf($post->id, $russian->id, 'top'))->toBe(2)
        ->and($query->placeOf($post->id, $russian->id, 'top', 'ru'))->toBe(1)
        ->and($query->placeOf($post->id, $liked->id, 'top', 'ru'))->toBe(2);
});

it('finds no place for a comment the list cannot show', function () {
    $post = Post::factory()->published()->create();
    $roots = Comment::factory()->for($post)->count(CommentListQuery::MOST_ROOTS + 1)
        ->sequence(fn ($sequence): array => ['created_at' => now()->subMinutes($sequence->index)])
        ->create(['status' => CommentStatus::Visible]);
    $hidden = Comment::factory()->for($post)->create(['status' => CommentStatus::Hidden, 'created_at' => now()->addMinute()]);
    $reply = Comment::factory()->for($post)->create(['parent_id' => $roots->first()->id]);
    $elsewhere = Comment::factory()->for(Post::factory()->published())->create();
    $query = app(CommentListQuery::class);

    expect($query->placeOf($post->id, $roots[CommentListQuery::MOST_ROOTS - 1]->id, 'newest'))->toBe(CommentListQuery::MOST_ROOTS)
        ->and($query->placeOf($post->id, $roots->last()->id, 'newest'))->toBeNull()
        ->and($query->placeOf($post->id, $hidden->id, 'newest'))->toBeNull()
        ->and($query->placeOf($post->id, $reply->id, 'newest'))->toBeNull()
        ->and($query->placeOf($post->id, $elsewhere->id, 'newest'))->toBeNull();
});

it('reads one thread whole, counted as the list counts it, and nothing that is no thread of the post', function () {
    $post = Post::factory()->published()->create();
    [$root, $replies] = threadWithReplies($post, CommentListQuery::FIRST_REPLIES + 2);
    $replies->last()->update(['status' => CommentStatus::Hidden]);
    $hidden = Comment::factory()->for($post)->create(['status' => CommentStatus::Hidden]);
    [$elsewhere] = threadWithReplies(Post::factory()->published()->create(), 1);
    $query = app(CommentListQuery::class);

    $thread = $query->wholeThread($post->id, $root->id);

    expect($thread?->getAttribute('visible_replies_count'))->toBe(CommentListQuery::FIRST_REPLIES + 1)
        ->and($thread?->replies->pluck('id')->all())->toBe($replies->take(CommentListQuery::FIRST_REPLIES + 1)->pluck('id')->all())
        ->and($thread?->replies->pluck('reply_position')->map(fn ($position): int => (int) $position)->all())->toBe(range(1, CommentListQuery::FIRST_REPLIES + 1))
        ->and($query->wholeThread($post->id, $replies->first()->id))->toBeNull()
        ->and($query->wholeThread($post->id, $hidden->id))->toBeNull()
        ->and($query->wholeThread($post->id, $elsewhere->id))->toBeNull();
});
