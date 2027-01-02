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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * A thread shows the first few replies of each top-level comment (CommentListQuery::FIRST_REPLIES) and offers the
 * rest behind its own "Show more replies", which loads that thread alone. The viewer's own reply just posted, and
 * a reply a link points at, are shown wherever they fall.
 */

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

it('answers its button with that thread\'s replies alone, in order, and draws nothing else', function () {
    $post = Post::factory()->published()->create();
    [$first, $firstReplies] = threadWithReplies($post, 6, 'First');
    [, $secondReplies] = threadWithReplies($post, 6, 'Second');

    $section = Livewire::test(CommentsSection::class, ['postId' => $post->id])
        ->call('showAllReplies', $first->id)
        ->assertSet('wholeThreads', [$first->id]);

    $answer = repliesAnswer($section);
    $positions = $firstReplies->map(fn (Comment $reply): int|false => strpos($answer, $reply->body))->all();

    expect($positions)->not->toContain(false)
        ->and($positions)->toBe(collect($positions)->sort()->values()->all())
        // That thread alone: not the section, not its other thread, and no button, the thread being whole.
        ->and($answer)->not->toContain('data-testid="comments-section"')
        ->and($answer)->not->toContain('Second number')
        ->and($answer)->not->toContain('data-testid="show-more-replies"')
        // The section is not drawn again.
        ->and($section->effects)->not->toHaveKey('html');
});

it('draws a thread shown whole whole again when the section is drawn again', function () {
    $post = Post::factory()->published()->create();
    [$first, $firstReplies] = threadWithReplies($post, 6, 'First');
    [, $secondReplies] = threadWithReplies($post, 6, 'Second');

    $html = Livewire::test(CommentsSection::class, ['postId' => $post->id])
        ->call('showAllReplies', $first->id)
        ->call('setCommentSort', 'newest')
        ->html();

    expect($html)->toContain(...$firstReplies->pluck('body')->all())
        ->and($html)->toContain($secondReplies[CommentListQuery::FIRST_REPLIES - 1]->body)
        ->and($html)->not->toContain($secondReplies[CommentListQuery::FIRST_REPLIES]->body)
        ->and(substr_count($html, 'data-testid="show-more-replies"'))->toBe(1);
});

it('answers with the same markup the section draws a thread\'s replies in', function () {
    $post = Post::factory()->published()->create();
    [$root, $replies] = threadWithReplies($post, CommentListQuery::FIRST_REPLIES + 2);

    $section = Livewire::test(CommentsSection::class, ['postId' => $post->id])
        ->call('showAllReplies', $root->id);
    $answer = repliesAnswer($section);

    // The section drawn again draws the list as the answer has it: the script
    // puts the answer into the list as it is, and the section's own drawing
    // later finds the list as it would have drawn it.
    $drawn = $section->call('loadMore')->html();

    /** The list's own nodes, each as an element's tag and id or a morph marker — what drawing again goes by. */
    $outline = function (string $html, ?string $listId = null): array {
        $document = new DOMDocument;
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?><div id="answer">'.$html.'</div>');
        libxml_clear_errors();
        $list = $document->getElementById($listId ?? 'answer');

        return collect($list?->childNodes ?? [])
            ->map(fn (DOMNode $node): ?string => match (true) {
                $node instanceof DOMElement => $node->tagName.'#'.$node->getAttribute('id'),
                $node instanceof DOMComment => $node->data,
                default => null,
            })
            ->filter()
            ->values()
            ->all();
    };

    $answerOutline = $outline($answer);

    expect(array_values(array_filter($answerOutline, fn (string $node): bool => str_starts_with($node, 'article#'))))
        ->toBe($replies->map(fn (Comment $reply): string => 'article#comment-'.$reply->id)->all())
        ->and($answerOutline)->toContain('[if BLOCK]><![endif]')
        ->and($outline($drawn, 'comment-replies-'.$root->id))->toBe($answerOutline);
});

it('shows a thread whole under the tombstone of a comment its writer deleted', function () {
    $post = Post::factory()->published()->create();
    [$root, $replies] = threadWithReplies($post, CommentListQuery::FIRST_REPLIES + 2);
    $root->delete();

    $section = Livewire::test(CommentsSection::class, ['postId' => $post->id])
        ->assertSee('[comment deleted]')
        ->assertSee('Show 2 more replies')
        ->assertDontSee($replies->last()->body)
        ->call('showAllReplies', $root->id)
        ->assertSet('wholeThreads', [$root->id]);

    expect(repliesAnswer($section))->toContain(...$replies->pluck('body')->all());

    $html = $section->call('loadMore')->html();

    expect($html)->toContain('data-testid="comment-tombstone"', ...$replies->pluck('body')->all())
        ->and($html)->not->toContain('data-testid="show-more-replies"');
});

it('answers nothing, and keeps nothing whole, for what is no thread of the post the list can show', function () {
    $post = Post::factory()->published()->create();
    [$root, $replies] = threadWithReplies($post, CommentListQuery::FIRST_REPLIES + 2);
    [$elsewhere] = threadWithReplies(Post::factory()->published()->create(), CommentListQuery::FIRST_REPLIES + 2);
    $hidden = Comment::factory()->for($post)->create(['status' => CommentStatus::Hidden]);

    $section = Livewire::test(CommentsSection::class, ['postId' => $post->id]);

    foreach ([$replies->first()->id, $elsewhere->id, $hidden->id, 999999] as $notAThread) {
        expect(repliesAnswer($section->call('showAllReplies', $notAThread)))->toBe('');
    }

    $section->assertSet('wholeThreads', [])
        ->call('showAllReplies', $root->id)
        ->call('showAllReplies', $root->id)
        ->assertSet('wholeThreads', [$root->id]);
});

it('answers a thread\'s button after comments posted since have moved it past the threads listed', function () {
    $post = Post::factory()->published()->create();
    [$root, $replies] = threadWithReplies($post, CommentListQuery::FIRST_REPLIES + 2);
    foreach (range(1, 4) as $hoursAgo) {
        Comment::factory()->for($post)->create(['created_at' => now()->subHours($hoursAgo)]);
    }

    $section = Livewire::test(CommentsSection::class, ['postId' => $post->id])
        ->assertSee('Show 2 more replies');

    // Someone else's comment, after the page was drawn: the thread is the sixth now, past the five listed.
    Comment::factory()->for($post)->create();

    $section->call('showAllReplies', $root->id)->assertSet('wholeThreads', [$root->id]);

    expect(repliesAnswer($section))->toContain(...$replies->pluck('body')->all());
});

it('answers a thread\'s button without reading the other threads on the page, or the viewer\'s votes on them', function () {
    $viewer = User::factory()->create();

    /** @return array{comments: int, models: int} */
    $answeredOn = function (int $threads) use ($viewer): array {
        $post = Post::factory()->published()->create();
        [$root, $replies] = threadWithReplies($post, 6);
        foreach (range(2, $threads) as $thread) {
            threadWithReplies($post, 6);
        }

        $section = Livewire::actingAs($viewer)->test(CommentsSection::class, ['postId' => $post->id]);
        $read = ['comments' => 0, 'votes' => [], 'models' => 0];
        Event::listen('eloquent.retrieved: '.Comment::class, function () use (&$read): void {
            $read['models']++;
        });
        DB::listen(function (QueryExecuted $query) use (&$read): void {
            $sql = str_replace(['"', '`'], '', $query->sql);

            match (true) {
                str_contains($sql, 'from comment_votes') => $read['votes'] = array_map(intval(...), array_slice($query->bindings, 1)),
                str_contains($sql, 'from comments') => $read['comments']++,
                default => null,
            };
        });

        $section->call('showAllReplies', $root->id);

        expect($read['votes'])->toEqualCanonicalizing([$root->id, ...$replies->pluck('id')->all()]);

        return ['comments' => $read['comments'], 'models' => $read['models']];
    };

    expect($answeredOn(5))->toBe($answeredOn(2));
});

it('keeps the threads shown whole to a bounded list, the one opened longest ago going first', function () {
    $post = Post::factory()->published()->create();
    [$root] = threadWithReplies($post, CommentListQuery::FIRST_REPLIES + 1);
    $earlier = range(1_000_001, 1_000_000 + CommentsSection::MOST_WHOLE_THREADS);

    $section = Livewire::test(CommentsSection::class, ['postId' => $post->id])->instance();
    $section->wholeThreads = $earlier;
    $section->showAllReplies($root->id);

    expect($section->wholeThreads)->toHaveCount(CommentsSection::MOST_WHOLE_THREADS)
        ->and($section->wholeThreads)->toBe([...array_slice($earlier, 1), $root->id]);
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

    // The page asks for it from the address's fragment, which never reaches the server
    // (rgCommentsSection, resources/js/comment-threads.js).
    expect($section->html())->toContain('x-data="rgCommentsSection"');
});

it('keeps a reply a link points at only while its thread does not show it', function () {
    $post = Post::factory()->published()->create();
    [$root, $replies] = threadWithReplies($post, CommentListQuery::FIRST_REPLIES + 2);
    $pastFirst = $replies[CommentListQuery::FIRST_REPLIES];

    Livewire::test(CommentsSection::class, ['postId' => $post->id])
        // Among the first few, it is shown already.
        ->call('revealComment', $replies->first()->id)
        ->assertSet('keptReplies', [])
        ->call('showAllReplies', $root->id)
        // Its thread is shown whole.
        ->call('revealComment', $pastFirst->id)
        ->assertSet('keptReplies', []);
});

it('lists the threads up to one a link points at, past those listed, in the order the section is in', function () {
    $post = Post::factory()->published()->create();
    [$linkedRoot] = threadWithReplies($post, 1, 'Far');
    $linkedRoot->update(['created_at' => now()->subWeeks(2)]);
    foreach (range(1, 7) as $thread) {
        Comment::factory()->for($post)->create(['body' => "Newer thread {$thread}.", 'created_at' => now()->subDays($thread)]);
    }

    // Eighth of eight under "newest": the five first listed leave it out.
    $section = Livewire::test(CommentsSection::class, ['postId' => $post->id])
        ->call('setCommentSort', 'newest')
        ->assertDontSee('id="comment-'.$linkedRoot->id.'"', false)
        ->call('revealComment', $linkedRoot->id)
        ->assertSet('visibleCount', 8)
        ->assertSee('id="comment-'.$linkedRoot->id.'"', false);

    // Listed now: asked for again, nothing grows.
    $section->call('revealComment', $linkedRoot->id)
        ->assertSet('visibleCount', 8);
});

it('lists the thread of a reply a link points at past those listed, and keeps the reply past its first few', function () {
    $post = Post::factory()->published()->create();
    [$linkedRoot, $replies] = threadWithReplies($post, CommentListQuery::FIRST_REPLIES + 2, 'Far');
    $linkedRoot->update(['created_at' => now()->subWeeks(2)]);
    foreach (range(1, 6) as $thread) {
        Comment::factory()->for($post)->create(['created_at' => now()->subDays($thread)]);
    }
    $linked = $replies[CommentListQuery::FIRST_REPLIES];

    $html = Livewire::test(CommentsSection::class, ['postId' => $post->id])
        ->call('setCommentSort', 'newest')
        ->call('revealComment', $linked->id)
        ->assertSet('visibleCount', 7)
        ->assertSet('keptReplies', [$linked->id])
        ->html();

    expect($html)->toContain('id="comment-'.$linked->id.'"')
        // The one past it still waits behind the button.
        ->and($html)->not->toContain($replies->last()->body)
        ->and($html)->toContain('Show 1 more reply');
});

it('lists a linked thread that a comment posted between its two reads moved further down', function () {
    $post = Post::factory()->published()->create();
    [$linked] = threadWithReplies($post, 1);
    foreach (range(1, 6) as $hoursAgo) {
        Comment::factory()->for($post)->create(['created_at' => now()->subHours($hoursAgo)]);
    }

    $section = Livewire::test(CommentsSection::class, ['postId' => $post->id]);

    // Someone else's comment, just after the linked thread's place is read: it is the eighth now, not the seventh.
    $posted = false;
    DB::listen(function (QueryExecuted $query) use (&$posted, $post): void {
        if ($posted || ! str_contains($query->sql, 'limit 200')) {
            return;
        }

        $posted = true;
        Comment::factory()->for($post)->create();
    });

    $section->call('revealComment', $linked->id);

    expect($posted)->toBeTrue()
        ->and($section->get('visibleCount'))->toBe(8)
        ->and($section->html())->toContain('id="comment-'.$linked->id.'"');
});

it('lists nothing more for a link to a thread further down than the section ever lists', function () {
    $post = Post::factory()->published()->create();
    [$farRoot, $farReplies] = threadWithReplies($post, 1);
    $farRoot->update(['created_at' => now()->subYear()]);
    Comment::factory()->for($post)->count(CommentListQuery::MOST_ROOTS)->create();

    Livewire::test(CommentsSection::class, ['postId' => $post->id])
        ->call('setCommentSort', 'newest')
        ->call('revealComment', $farRoot->id)
        ->call('revealComment', $farReplies->first()->id)
        ->assertSet('visibleCount', 5)
        ->assertSet('keptReplies', []);

    expect(app(CommentListQuery::class)->placeOf($post->id, $farRoot->id, 'newest'))->toBeNull();
});

it('keeps the replies it keeps to a bounded list, the one kept longest ago going first', function () {
    $post = Post::factory()->published()->create();
    [, $replies] = threadWithReplies($post, CommentListQuery::FIRST_REPLIES + 1);
    $earlier = range(1_000_001, 1_000_000 + CommentsSection::MOST_KEPT_REPLIES);

    $section = Livewire::test(CommentsSection::class, ['postId' => $post->id])->instance();
    $section->keptReplies = $earlier;
    $section->revealComment($replies->last()->id);

    expect($section->keptReplies)->toHaveCount(CommentsSection::MOST_KEPT_REPLIES)
        ->and($section->keptReplies)->toBe([...array_slice($earlier, 1), $replies->last()->id]);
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

    $active = '/aria-pressed="true"\s+data-state="active"/';
    $articleOf = fn (string $html, Comment $reply): string => preg_match('/<article\s+id="comment-'.$reply->id.'".*?<\/article>/s', $html, $article) === 1 ? $article[0] : '';
    $section = Livewire::actingAs($viewer)->test(CommentsSection::class, ['postId' => $post->id]);
    $opened = $section->html();

    expect(preg_match_all($active, $opened))->toBe(1)
        ->and(preg_match($active, $articleOf($opened, $loaded)))->toBe(1)
        ->and($articleOf($opened, $later))->toBe('');

    $shown = repliesAnswer($section->call('showAllReplies', $root->id));

    // The thread whole, the reply the page has among its replies: both votes, and nobody else's.
    expect(preg_match_all($active, $shown))->toBe(2)
        ->and(preg_match($active, $articleOf($shown, $loaded)))->toBe(1)
        ->and(preg_match($active, $articleOf($shown, $later)))->toBe(1);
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
