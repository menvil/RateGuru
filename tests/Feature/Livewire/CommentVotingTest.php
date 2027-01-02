<?php

use App\Enums\CommentStatus;
use App\Enums\VoteType;
use App\Livewire\Comments\CommentsSection;
use App\Models\Comment;
use App\Models\CommentVote;
use App\Models\Post;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The votes on a post's comments (docs/architecture/performance.md, "One voting for a post's comments"): each comment
 * draws its buttons itself, and the section takes the vote on any of them, answering with that comment's buttons
 * alone.
 */

/**
 * @return array{up: string|null, down: string|null, score: string|null, disabled: bool, unavailable: bool, error: string|null} a comment's vote buttons as drawn
 */
function drawnCommentVoting(string $html, int $commentId): array
{
    $dom = livewireDom($html);
    $within = "//*[@data-comment-voting='{$commentId}']";
    $up = $dom->query("{$within}//button[@value='up']")->item(0);
    $down = $dom->query("{$within}//button[@value='down']")->item(0);
    $score = $dom->query("{$within}/span[contains(@class, 'font-semibold')]")->item(0);
    $error = $dom->query("{$within}//*[@data-testid='comment-voting-error']")->item(0);

    return [
        'up' => $up?->getAttribute('aria-pressed'),
        'down' => $down?->getAttribute('aria-pressed'),
        'score' => $score === null ? null : trim($score->textContent),
        'disabled' => $up?->hasAttribute('disabled') === true && $down?->hasAttribute('disabled') === true,
        'unavailable' => $dom->query("{$within}//*[@data-testid='comment-voting-unavailable']")->length === 1,
        'error' => $error === null ? null : trim($error->textContent),
    ];
}

/** The section of the post a comment is on, as the viewer has it open; a guest without one. */
function sectionOf(Comment $comment, ?User $viewer = null): Testable
{
    return ($viewer === null ? Livewire::test(...) : Livewire::actingAs($viewer)->test(...))(CommentsSection::class, ['postId' => $comment->post_id]);
}

it('draws each comment\'s vote buttons with the comment, and no component for any of them', function () {
    $post = Post::factory()->published()->create();
    $comment = Comment::factory()->for($post, 'post')->create(['upvotes_count' => 3, 'downvotes_count' => 1]);
    $reply = Comment::factory()->for($post, 'post')->create(['parent_id' => $comment->id, 'upvotes_count' => 0, 'downvotes_count' => 2]);

    $section = sectionOf($comment);

    expect(drawnCommentVoting($section->html(), $comment->id))->toBe(['up' => 'false', 'down' => 'false', 'score' => '2', 'disabled' => false, 'unavailable' => false, 'error' => null])
        ->and(drawnCommentVoting($section->html(), $reply->id)['score'])->toBe('-2')
        ->and($section->html())->toContain('Vote up')->toContain('Vote down')->toContain('x-on:click="votePressed($event)"');

    // The comment's form is the one component inside the section.
    preg_match_all('/wire:name="([^"]+)"/', $section->html(), $names);
    expect($names[1])->toBe(['comments.comments-section', 'comments.comment-form']);
});

it('casts a vote, takes it back when pressed again and turns it the other way, drawing the buttons as it left them', function () {
    $member = User::factory()->create();
    $comment = Comment::factory()->for(Post::factory()->published(), 'post')->create(['upvotes_count' => 0, 'downvotes_count' => 0]);
    $drawn = fn (array $expected): Closure => fn (string $html): bool => array_intersect_key(drawnCommentVoting($html, $comment->id), $expected) === $expected;

    $section = sectionOf($comment, $member);

    $section->call('voteOnComment', $comment->id, VoteType::Up->value)
        ->assertReturned($drawn(['up' => 'true', 'down' => 'false', 'score' => '1', 'disabled' => false, 'error' => null]));
    expect(CommentVote::query()->where('user_id', $member->id)->where('comment_id', $comment->id)->value('type'))->toBe(VoteType::Up);

    $section->call('voteOnComment', $comment->id, VoteType::Up->value)
        ->assertReturned($drawn(['up' => 'false', 'down' => 'false', 'score' => '0']));
    expect(CommentVote::query()->count())->toBe(0);

    $section->call('voteOnComment', $comment->id, VoteType::Up->value);
    $section->call('voteOnComment', $comment->id, VoteType::Down->value)
        ->assertReturned($drawn(['up' => 'false', 'down' => 'true', 'score' => '-1']));

    expect($comment->fresh())->upvotes_count->toBe(0)->downvotes_count->toBe(1);
});

it('asks a guest who votes on a comment to sign in, in the authentication modal too', function () {
    $comment = Comment::factory()->for(Post::factory()->published(), 'post')->create();

    sectionOf($comment)
        ->assertNotDispatched('open-auth-modal')
        ->call('voteOnComment', $comment->id, VoteType::Up->value)
        ->assertReturned(fn (string $html): bool => drawnCommentVoting($html, $comment->id)['error'] === __('ui.voting.errors.guest_comment')
            && ! drawnCommentVoting($html, $comment->id)['disabled'])
        ->assertDispatched('open-auth-modal', mode: 'login', trigger: 'comment_vote');

    expect(CommentVote::query()->count())->toBe(0);
});

it('leaves the authentication modal closed when a member\'s comment vote is refused', function () {
    $member = User::factory()->create();
    $comment = Comment::factory()->for(Post::factory()->published(), 'post')->for($member, 'user')->create();

    sectionOf($comment, $member)
        ->call('voteOnComment', $comment->id, VoteType::Up->value)
        ->assertReturned(fn (string $html): bool => drawnCommentVoting($html, $comment->id)['error'] === __('ui.voting.errors.own_comment'))
        ->assertNotDispatched('open-auth-modal');
});

it('casts nothing for a vote that is neither up nor down', function () {
    $comment = Comment::factory()->for(Post::factory()->published(), 'post')->create();

    sectionOf($comment, User::factory()->create())
        ->call('voteOnComment', $comment->id, 'sideways')
        ->assertReturned(fn (string $html): bool => drawnCommentVoting($html, $comment->id)['error'] === null);

    expect(CommentVote::query()->count())->toBe(0);
});

it('takes no vote on another post\'s comment', function () {
    $comment = Comment::factory()->for(Post::factory()->published(), 'post')->create();
    $elsewhere = Comment::factory()->for(Post::factory()->published(), 'post')->create();

    sectionOf($comment, User::factory()->create())
        ->call('voteOnComment', $elsewhere->id, VoteType::Up->value)
        ->assertReturned(fn (string $html): bool => drawnCommentVoting($html, $elsewhere->id)['unavailable']);

    expect(CommentVote::query()->count())->toBe(0);
});

it('draws the viewer\'s own vote with the comment, and with a reply', function () {
    $member = User::factory()->create();
    $post = Post::factory()->published()->create();
    $comment = Comment::factory()->for($post, 'post')->create();
    $reply = Comment::factory()->for($post, 'post')->create(['parent_id' => $comment->id]);
    CommentVote::factory()->create(['user_id' => $member->id, 'comment_id' => $comment->id, 'type' => VoteType::Up]);
    CommentVote::factory()->create(['user_id' => $member->id, 'comment_id' => $reply->id, 'type' => VoteType::Down]);
    // Someone else's vote is not the viewer's.
    CommentVote::factory()->create(['comment_id' => $reply->id, 'type' => VoteType::Up]);

    $html = sectionOf($comment, $member)->html();

    expect(drawnCommentVoting($html, $comment->id))->toMatchArray(['up' => 'true', 'down' => 'false'])
        ->and(drawnCommentVoting($html, $reply->id))->toMatchArray(['up' => 'false', 'down' => 'true'])
        ->and($html)->toContain('data-state="active"')->toContain('text-rg-good');
});

it('says a comment deleted since the page was drawn is gone, beside no buttons, and asks a guest to sign in for none', function (Closure $viewer) {
    $comment = Comment::factory()->for(Post::factory()->published(), 'post')->create(['status' => CommentStatus::Visible]);
    $section = sectionOf($comment, $viewer());

    $comment->delete();

    $section->call('voteOnComment', $comment->id, VoteType::Up->value)
        ->assertNotDispatched('open-auth-modal')
        ->assertReturned(fn (string $html): bool => drawnCommentVoting($html, $comment->id) === [
            'up' => null, 'down' => null, 'score' => null, 'disabled' => false, 'unavailable' => true, 'error' => __('ui.comments.unavailable'),
        ]);
})->with([
    'a member' => [fn () => User::factory()->create()],
    'a guest' => [fn () => null],
]);

it('reads one comment for a vote on it, not the thread again', function () {
    $post = Post::factory()->published()->create();
    $comment = Comment::factory()->for($post, 'post')->create();
    Comment::factory()->count(4)->for($post, 'post')->create();
    $section = sectionOf($comment, User::factory()->create());
    $lists = 0;
    DB::listen(function (QueryExecuted $query) use (&$lists): void {
        $sql = str_replace(['"', '`'], '', $query->sql);

        if (str_contains($sql, 'from comments') && str_contains($sql, 'parent_id')) {
            $lists++;
        }
    });

    $section->call('voteOnComment', $comment->id, VoteType::Up->value);

    expect($lists)->toBe(0);
});

it('offers no vote to an account that has lost voting, nor to a comment\'s own author, whose every vote would be refused', function (Closure $viewer, bool $disabled) {
    $comment = Comment::factory()->for(Post::factory()->published(), 'post')->create();

    expect(drawnCommentVoting(sectionOf($comment, $viewer($comment))->html(), $comment->id)['disabled'])->toBe($disabled);
})->with([
    'limited' => [fn () => User::factory()->limited()->create(), true],
    'banned' => [fn () => User::factory()->banned()->create(), true],
    'shadowbanned' => [fn () => User::factory()->shadowbanned()->create(), true],
    'its author' => [fn (Comment $comment) => $comment->user, true],
    'an account in good standing' => [fn () => User::factory()->create(), false],
    'a guest, who is asked to sign in' => [fn () => null, false],
]);
