<?php

namespace App\Actions\Votes;

use App\Actions\Counters\RecalculateCommentCountersAction;
use App\Enums\VoteType;
use App\Exceptions\Abuse\RateLimitExceededException;
use App\Exceptions\Votes\CannotVoteCommentException;
use App\Models\Comment;
use App\Models\CommentVote;
use App\Models\Concerns\LocksActorForWrite;
use App\Models\Post;
use App\Models\User;
use App\Support\AbuseGuards\ActionRateLimiter;
use App\Support\AbuseGuards\RateLimitKey;
use App\Support\Engagement\SiteFacts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class VoteCommentAction
{
    use LocksActorForWrite;

    public function __construct(
        private readonly RecalculateCommentCountersAction $recalculateCommentCounters,
        private readonly ActionRateLimiter $rateLimiter,
    ) {}

    /**
     * A member's vote on a comment, toggled: the same way again takes it back,
     * the other way turns it.
     *
     * @param  CarbonImmutable|null  $createdAt  the date a new vote takes as its own — Content Studio's executor only,
     *                                           for a vote it has found not cast yet; never from a screen
     */
    public function handle(?User $user, Comment $comment, VoteType $type, ?CarbonImmutable $createdAt = null): void
    {
        if ($user === null) {
            throw CannotVoteCommentException::becauseGuest();
        }

        if (! $user->canVote()) {
            throw CannotVoteCommentException::becauseUserIsNotAllowed();
        }

        if (! $comment->canReceiveVotes()) {
            throw CannotVoteCommentException::becauseCommentIsNotVisible();
        }

        if ((int) $comment->user_id === (int) $user->id) {
            throw CannotVoteCommentException::becauseOwnComment();
        }

        try {
            $this->rateLimiter->hitOrFail(
                key: RateLimitKey::userAction('vote', $user),
                maxAttempts: (int) config('rate_limits.vote.max_attempts'),
                decaySeconds: (int) config('rate_limits.vote.decay_seconds'),
                message: __('ui.rate_limit.voting'),
            );
        } catch (RateLimitExceededException $e) {
            throw CannotVoteCommentException::becauseRateLimited($e->getMessage(), $e->retryAfterSeconds());
        }

        DB::transaction(function () use ($user, $comment, $type, $createdAt): void {
            // Lock order: Actor User -> Post -> Comment -> vote rows; the
            // pre-checks ran on possibly stale instances. A still-Visible
            // comment beneath an author-deleted or Hidden post is not a
            // public interaction surface and must not accept votes.
            $lockedActor = $this->lockActor($user);

            if ($lockedActor === null || ! $lockedActor->canVote()) {
                throw CannotVoteCommentException::becauseUserIsNotAllowed();
            }

            $lockedPost = Post::withTrashed()
                ->whereKey($comment->post_id)
                ->lockForUpdate()
                ->first();

            if ($lockedPost === null || ! $lockedPost->canReceiveVotes()) {
                throw CannotVoteCommentException::becauseCommentIsNotVisible();
            }

            $lockedComment = Comment::query()
                ->withTrashed()
                ->whereKey($comment->id)
                ->lockForUpdate()
                ->first();

            // The pre-transaction check ran on the caller's instance, which
            // may be stale: a hide or author delete can land in between.
            // Only the row re-read under lock is authoritative.
            if ($lockedComment === null || ! $lockedComment->canReceiveVotes()) {
                throw CannotVoteCommentException::becauseCommentIsNotVisible();
            }

            // Re-check the own-comment rule on the authoritative rows.
            if ((int) $lockedComment->user_id === (int) $lockedActor->id) {
                throw CannotVoteCommentException::becauseOwnComment();
            }

            $existingVote = CommentVote::query()
                ->where('comment_id', $lockedComment->id)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            // An upvote the write leaves where there was none — a down vote turned up included — recognises the
            // comment's author, once it commits.
            $upvoted = $type === VoteType::Up && $existingVote?->type !== VoteType::Up;

            if ($existingVote !== null) {
                if ($existingVote->type === $type) {
                    $existingVote->delete();
                } else {
                    $existingVote->update(['type' => $type]);
                }
            } elseif ($createdAt !== null) {
                // Its date is no field a caller fills: given here, on the new row only. `updated_at` says when it was
                // written, which the evening's summary goes by.
                (new CommentVote)->forceFill([
                    'user_id' => $user->id,
                    'comment_id' => $lockedComment->id,
                    'type' => $type,
                    'created_at' => $createdAt,
                ])->save();
            } else {
                CommentVote::create([
                    'user_id' => $user->id,
                    'comment_id' => $lockedComment->id,
                    'type' => $type,
                ]);
            }

            // The comment as locked above: the vote wrote only vote rows, so it is read neither again nor
            // locked again to be counted.
            $this->recalculateCommentCounters->forLocked($lockedComment);

            if ($upvoted) {
                app(SiteFacts::class)->upvotedComment($lockedActor, $lockedComment, CarbonImmutable::now());
            }
        });
    }
}
