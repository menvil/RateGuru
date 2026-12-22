<?php

use App\Enums\CommentStatus;
use App\Enums\VoteType;
use App\Livewire\Comments\CommentsSection;
use App\Models\Comment;
use App\Models\CommentVote;
use App\Models\Post;
use App\Models\User;
use App\Queries\Comments\CommentListQuery;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * A thread shows the first few replies of each top-level comment (CommentListQuery::FIRST_REPLIES) and offers the
 * rest behind its own "Show more replies", which loads that thread alone. The viewer's own reply just posted, and
 * a reply a link points at, are shown wherever they fall.
 */

/**
 * A top-level comment with as many replies, a minute apart, oldest first.
 *
 * @return array{0: Comment, 1: Collection<int, Comment>}
 */
function threadWithReplies(Post $post, int $replies, string $label = 'Reply'): array
{
    $root = Comment::factory()->for($post)->create(['created_at' => now()->subDay()]);
    $list = collect(range(1, $replies))->map(fn (int $n): Comment => Comment::factory()->for($post)->create([
        'parent_id' => $root->id,
        'body' => "{$label} number {$n}.",
        'created_at' => now()->subHours(20)->addMinutes($n),
    ]));

    return [$root, $list];
}

it('shows the first few replies of each thread, oldest first, and offers the rest of a longer one', function () {
    $post = Post::factory()->published()->create();
    [, $long] = threadWithReplies($post, CommentListQuery::FIRST_REPLIES + 4, 'Long');
    threadWithReplies($post, CommentListQuery::FIRST_REPLIES, 'Short');

    $html = Livewire::test(CommentsSection::class, ['postId' => $post->id])->html();

    $shown = $long->take(CommentListQuery::FIRST_REPLIES)->pluck('body')->all();
    expect($html)->toContain(...$shown)
        ->and($html)->not->toContain('Long number '.(CommentListQuery::FIRST_REPLIES + 1).'.')
        ->and(strpos($html, $shown[0]))->toBeLessThan(strpos($html, $shown[1]))
        // The short thread shows all it has, and offers nothing more.
        ->and($html)->toContain('Short number '.CommentListQuery::FIRST_REPLIES.'.')
        ->and(substr_count($html, 'data-testid="show-more-replies"'))->toBe(1)
        ->and($html)->toContain('Show 4 more replies');
});

it('shows the rest of one thread on its button, in order, leaving the other threads as they were', function () {
    $post = Post::factory()->published()->create();
    [$first, $firstReplies] = threadWithReplies($post, 6, 'First');
    [, $secondReplies] = threadWithReplies($post, 6, 'Second');

    $section = Livewire::test(CommentsSection::class, ['postId' => $post->id])
        ->call('showAllReplies', $first->id)
        ->assertSet('wholeThreads', [$first->id]);

    $html = $section->html();
    $positions = $firstReplies->map(fn (Comment $reply): int|false => strpos($html, $reply->body))->all();

    expect($positions)->not->toContain(false)
        ->and($positions)->toBe(collect($positions)->sort()->values()->all())
        ->and($html)->toContain($secondReplies[CommentListQuery::FIRST_REPLIES - 1]->body)
        ->and($html)->not->toContain($secondReplies[CommentListQuery::FIRST_REPLIES]->body)
        ->and(substr_count($html, 'data-testid="show-more-replies"'))->toBe(1);
});

it('grows the list of whole threads only by a top-level comment of its own post', function () {
    $post = Post::factory()->published()->create();
    [$root, $replies] = threadWithReplies($post, 5);
    [$elsewhere] = threadWithReplies(Post::factory()->published()->create(), 5);

    Livewire::test(CommentsSection::class, ['postId' => $post->id])
        ->call('showAllReplies', $replies->first()->id)
        ->call('showAllReplies', $elsewhere->id)
        ->call('showAllReplies', 999999)
        ->assertSet('wholeThreads', [])
        ->call('showAllReplies', $root->id)
        ->call('showAllReplies', $root->id)
        ->assertSet('wholeThreads', [$root->id]);
});

it('does not let a client choose the replies it is shown', function (string $property) {
    Livewire::test(CommentsSection::class, ['postId' => Post::factory()->published()->create()->id])
        ->set($property, [1, 2, 3]);
})->with(['wholeThreads', 'keptReplies'])->throws(CannotUpdateLockedPropertyException::class);

it('counts the replies a thread can show, hidden and author-deleted ones aside', function () {
    $post = Post::factory()->published()->create();
    [$root, $replies] = threadWithReplies($post, 6);
    $replies[4]->update(['status' => CommentStatus::Hidden]);
    $replies[5]->delete();

    $thread = app(CommentListQuery::class)->get($post->id, 'newest', 5)->sole();

    expect($thread->getAttribute('visible_replies_count'))->toBe(4)
        ->and($thread->replies->pluck('id')->all())->toBe($replies->take(CommentListQuery::FIRST_REPLIES)->pluck('id')->all())
        ->and($thread->replies->pluck('reply_position')->map(fn ($position): int => (int) $position)->all())->toBe([1, 2, 3]);

    Livewire::test(CommentsSection::class, ['postId' => $post->id])
        ->assertSee('Show 1 more reply');
});

it('keeps the reply the viewer just posted in sight under a long thread, past its button', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create();
    [$root] = threadWithReplies($post, 5);

    $section = Livewire::actingAs($user)
        ->test(CommentsSection::class, ['postId' => $post->id])
        ->call('startReply', $root->id)
        ->set('replyBody', 'My fresh reply')
        ->call('submitReply');

    $html = $section->html();
    $reply = Comment::query()->where('body', 'My fresh reply')->sole();

    expect($section->get('keptReplies'))->toBe([$reply->id])
        ->and($html)->toContain('My fresh reply')
        // The two between the first few and the new one still wait behind the button, which comes before it.
        ->and($html)->toContain('Show 2 more replies')
        ->and(strpos($html, 'data-testid="show-more-replies"'))->toBeLessThan(strpos($html, 'My fresh reply'));
});

it('keeps a reply a link points at, of its own post only', function () {
    $post = Post::factory()->published()->create();
    [, $replies] = threadWithReplies($post, 6);
    [, $elsewhere] = threadWithReplies(Post::factory()->published()->create(), 1);
    $linked = $replies[4];
    $hidden = $replies[5];
    $hidden->update(['status' => CommentStatus::Hidden]);

    $section = Livewire::test(CommentsSection::class, ['postId' => $post->id])
        ->assertDontSee($linked->body)
        ->call('revealComment', $elsewhere->first()->id)
        ->call('revealComment', $hidden->id)
        ->assertSet('keptReplies', [])
        ->call('revealComment', $linked->id)
        ->assertSet('keptReplies', [$linked->id])
        ->assertSee($linked->body)
        ->assertSee('id="comment-'.$linked->id.'"', false);

    // The page asks for it from the address's fragment, which never reaches the server.
    expect($section->html())->toContain('$wire.revealComment(');
});

it('reads the viewer\'s votes on the replies a thread has loaded, and on the rest once they are shown', function () {
    $viewer = User::factory()->create();
    $post = Post::factory()->published()->create();
    [$root, $replies] = threadWithReplies($post, 6);
    $loaded = $replies[1];
    $later = $replies[4];

    foreach ([$loaded, $later] as $voted) {
        CommentVote::factory()->create(['user_id' => $viewer->id, 'comment_id' => $voted->id, 'type' => VoteType::Up]);
    }

    // A voting button is drawn once, by the response that first shows its
    // comment; later ones keep it as it is.
    $active = '/aria-pressed="true"\s+data-state="active"/';
    $section = Livewire::actingAs($viewer)->test(CommentsSection::class, ['postId' => $post->id]);
    $opened = $section->html();

    expect(preg_match_all($active, $opened))->toBe(1)
        ->and($opened)->not->toContain($later->body);

    $shown = $section->call('showAllReplies', $root->id)->html();

    expect(preg_match_all($active, $shown))->toBe(1)
        ->and($shown)->toContain($later->body);
});

it('reads a thread\'s replies and their counts in as many queries however many threads it has', function () {
    $viewer = User::factory()->create();

    /** @return array{comments: int, votes: int} */
    $queriesOn = function (int $threads) use ($viewer): array {
        $post = Post::factory()->published()->create();
        foreach (range(1, $threads) as $thread) {
            threadWithReplies($post, 6);
        }

        $queries = ['comments' => 0, 'votes' => 0];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $sql = str_replace(['"', '`'], '', $query->sql);

            match (true) {
                str_contains($sql, 'from comment_votes') => $queries['votes']++,
                str_contains($sql, 'from comments') => $queries['comments']++,
                default => null,
            };
        });

        $html = Livewire::actingAs($viewer)->test(CommentsSection::class, ['postId' => $post->id])->html();

        expect(substr_count($html, 'data-testid="show-more-replies"'))->toBe($threads);

        return $queries;
    };

    expect($queriesOn(5))->toBe($queriesOn(2));
});

it('draws a comment\'s menu into the page only once it is opened', function () {
    $post = Post::factory()->published()->create();
    $comment = Comment::factory()->for($post)->create();

    $html = Livewire::actingAs(User::factory()->moderator()->create())
        ->test(CommentsSection::class, ['postId' => $post->id])
        ->html();

    expect($html)->toMatch('/<template x-if="actionsOpen">\s*<div\s+id="comment-actions-'.$comment->id.'"/')
        ->and($html)->toContain('wire:click="hideComment('.$comment->id.')"');
});
