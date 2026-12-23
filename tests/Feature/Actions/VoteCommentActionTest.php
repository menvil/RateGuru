<?php

use App\Actions\Votes\VoteCommentAction;
use App\Enums\CommentStatus;
use App\Enums\VoteType;
use App\Exceptions\Votes\CannotVoteCommentException;
use App\Models\Comment;
use App\Models\CommentVote;
use App\Models\Post;
use App\Models\User;
use Illuminate\Support\Facades\DB;

it('records an upvote on a comment', function () {
    $user = User::factory()->create();
    $comment = Comment::factory()->for(Post::factory()->published(), 'post')->create(['upvotes_count' => 0, 'downvotes_count' => 0]);

    app(VoteCommentAction::class)->handle($user, $comment, VoteType::Up);

    $this->assertDatabaseHas('comment_votes', [
        'user_id' => $user->id,
        'comment_id' => $comment->id,
        'type' => VoteType::Up->value,
    ]);

    expect($comment->fresh())
        ->upvotes_count->toBe(1)
        ->downvotes_count->toBe(0);
});

it('switches an existing comment vote', function () {
    $user = User::factory()->create();
    $comment = Comment::factory()->for(Post::factory()->published(), 'post')->create(['upvotes_count' => 0, 'downvotes_count' => 0]);

    app(VoteCommentAction::class)->handle($user, $comment, VoteType::Up);
    app(VoteCommentAction::class)->handle($user, $comment->fresh(), VoteType::Down);

    $this->assertDatabaseHas('comment_votes', [
        'user_id' => $user->id,
        'comment_id' => $comment->id,
        'type' => VoteType::Down->value,
    ]);

    expect($comment->fresh())
        ->upvotes_count->toBe(0)
        ->downvotes_count->toBe(1);
});

it('removes a matching comment vote', function () {
    $user = User::factory()->create();
    $comment = Comment::factory()->for(Post::factory()->published(), 'post')->create(['upvotes_count' => 0, 'downvotes_count' => 0]);

    app(VoteCommentAction::class)->handle($user, $comment, VoteType::Up);
    app(VoteCommentAction::class)->handle($user, $comment->fresh(), VoteType::Up);

    $this->assertDatabaseMissing('comment_votes', [
        'user_id' => $user->id,
        'comment_id' => $comment->id,
    ]);

    expect($comment->fresh())
        ->upvotes_count->toBe(0)
        ->downvotes_count->toBe(0);
});

it('does not let guests vote on comments', function () {
    $comment = Comment::factory()->for(Post::factory()->published(), 'post')->create();

    expect(fn () => app(VoteCommentAction::class)->handle(null, $comment, VoteType::Up))
        ->toThrow(CannotVoteCommentException::class, 'Guests cannot vote on comments.');
});

it('does not let users vote on their own comments', function () {
    $user = User::factory()->create();
    $comment = Comment::factory()->for($user)->create();

    expect(fn () => app(VoteCommentAction::class)->handle($user, $comment, VoteType::Up))
        ->toThrow(CannotVoteCommentException::class, 'You cannot vote on your own comment.');
});

it('does not let users vote on hidden comments', function () {
    $user = User::factory()->create();
    $comment = Comment::factory()->for(Post::factory()->published(), 'post')->create(['status' => CommentStatus::Hidden]);

    expect(fn () => app(VoteCommentAction::class)->handle($user, $comment, VoteType::Up))
        ->toThrow(CannotVoteCommentException::class, 'This comment cannot be voted on.');
});

it('rejects a vote made with a stale instance after the comment was hidden', function () {
    $user = User::factory()->create();
    $staleComment = Comment::factory()->for(Post::factory()->published(), 'post')->create(['status' => CommentStatus::Visible]);

    // Hide the row behind the instance's back: the in-memory model still
    // says Visible, so the pre-transaction check alone would let it through.
    Comment::query()->whereKey($staleComment->id)->update(['status' => CommentStatus::Hidden]);

    expect($staleComment->status)->toBe(CommentStatus::Visible);

    expect(fn () => app(VoteCommentAction::class)->handle($user, $staleComment, VoteType::Up))
        ->toThrow(CannotVoteCommentException::class, 'This comment cannot be voted on.');

    $this->assertDatabaseMissing('comment_votes', [
        'user_id' => $user->id,
        'comment_id' => $staleComment->id,
    ]);
});

it('rejects a vote made with a stale instance after the author deleted the comment', function () {
    $user = User::factory()->create();
    $staleComment = Comment::factory()->for(Post::factory()->published(), 'post')->create(['status' => CommentStatus::Visible]);

    Comment::query()->whereKey($staleComment->id)->update(['deleted_at' => now()]);

    expect(fn () => app(VoteCommentAction::class)->handle($user, $staleComment, VoteType::Up))
        ->toThrow(CannotVoteCommentException::class, 'This comment cannot be voted on.');

    $this->assertDatabaseMissing('comment_votes', [
        'user_id' => $user->id,
        'comment_id' => $staleComment->id,
    ]);
});

it('reads and locks the comment once and counts its votes in one pass when a vote is cast, changed or taken back', function () {
    $comment = Comment::factory()->for(Post::factory()->published(), 'post')->create();
    $voter = User::factory()->create();
    CommentVote::factory()->count(2)->for($comment)->create(['type' => VoteType::Down]);

    foreach ([VoteType::Up, VoteType::Down, VoteType::Down] as $type) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(VoteCommentAction::class)->handle($voter, $comment, $type);
        DB::disableQueryLog();

        $sql = array_column(DB::getQueryLog(), 'query');
        $commentReads = array_filter($sql, fn (string $query): bool => preg_match('/^select\b.*\bfrom\W+comments\W/i', $query) === 1);
        $voteCounts = array_filter($sql, fn (string $query): bool => preg_match('/^select\b.*count\(\*\).*\bfrom\W+comment_votes\W/i', $query) === 1);

        expect($commentReads)->toHaveCount(1)
            ->and($voteCounts)->toHaveCount(1);
    }

    // Up, then changed to down, then the down taken back: the two it had.
    expect($comment->fresh())->upvotes_count->toBe(0)->downvotes_count->toBe(2);
});
