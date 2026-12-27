<?php

namespace App\Actions\Votes;

use App\Actions\Counters\RecalculatePostCountersAction;
use App\Actions\Ranking\RecalculatePostScoreAction;
use App\Enums\VoteType;
use App\Exceptions\Abuse\RateLimitExceededException;
use App\Exceptions\Votes\CannotVoteException;
use App\Models\Concerns\LocksActorForWrite;
use App\Models\Post;
use App\Models\PostVote;
use App\Models\User;
use App\Support\AbuseGuards\ActionRateLimiter;
use App\Support\AbuseGuards\RateLimitKey;
use App\Support\Cache\PostListCacheManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class VotePostAction
{
    use LocksActorForWrite;

    public function __construct(
        private readonly RecalculatePostCountersAction $recalculatePostCounters,
        private readonly RecalculatePostScoreAction $recalculatePostScore,
        private readonly ActionRateLimiter $rateLimiter,
        private readonly PostListCacheManager $postListCache,
    ) {}

    /**
     * A member's vote, toggled: a vote already there is taken back, whichever
     * way it went, and otherwise one is cast.
     *
     * @param  CarbonImmutable|null  $createdAt  the date a new vote takes as its own — Content Studio's executor only,
     *                                           for a vote it has found not cast yet; never from a screen
     * @return bool true when a vote was cast, false when one was taken back — as found under the lock
     */
    public function handle(?User $user, Post $post, VoteType $type, ?CarbonImmutable $createdAt = null): bool
    {
        if ($user === null) {
            throw CannotVoteException::becauseGuest();
        }

        if (! $user->canVote()) {
            throw CannotVoteException::becauseUserIsNotAllowed();
        }

        if (! $post->canReceiveVotes()) {
            throw CannotVoteException::becausePostIsNotPublic();
        }

        if (! $user->can('vote', $post)) {
            throw CannotVoteException::becauseOwnPost();
        }

        try {
            $this->rateLimiter->hitOrFail(
                key: RateLimitKey::userAction('vote', $user),
                maxAttempts: (int) config('rate_limits.vote.max_attempts'),
                decaySeconds: (int) config('rate_limits.vote.decay_seconds'),
                message: __('ui.rate_limit.voting'),
            );
        } catch (RateLimitExceededException $e) {
            throw CannotVoteException::becauseRateLimited($e->getMessage(), $e->retryAfterSeconds());
        }

        $cast = $this->apply($user, $post, $type, $createdAt, toggle: true);

        $this->postListCache->invalidateForPost($post);

        return $cast === true;
    }

    /**
     * A vote that waited for the account (CountWaitingVotesAction), now that it may vote: cast only where the
     * member has no vote on the post yet — never taking one back — and outside the voting limit, as each was
     * limited when it was cast, and dated when it was cast (`$castAt`): what came after a game reads votes by
     * then. Refused as a member's would be: not allowed, the post gone, their own post.
     *
     * @return bool true when the vote was cast, false when the member had voted on the post already
     */
    public function castUnlessVoted(User $user, Post $post, VoteType $type, ?CarbonImmutable $castAt = null): bool
    {
        if (! $user->canVote()) {
            throw CannotVoteException::becauseUserIsNotAllowed();
        }

        if (! $post->canReceiveVotes()) {
            throw CannotVoteException::becausePostIsNotPublic();
        }

        if (! $user->can('vote', $post)) {
            throw CannotVoteException::becauseOwnPost();
        }

        $cast = $this->apply($user, $post, $type, $castAt, toggle: false);

        if ($cast === true) {
            $this->postListCache->invalidateForPost($post);
        }

        return $cast === true;
    }

    /**
     * The vote under the locks: cast where there is none; one already there taken back when toggling, left as
     * it is otherwise.
     *
     * @return bool|null true when cast, false when taken back, null when left as it was
     */
    private function apply(User $user, Post $post, VoteType $type, ?CarbonImmutable $createdAt, bool $toggle): ?bool
    {
        return DB::transaction(function () use ($user, $post, $type, $createdAt, $toggle): ?bool {
            // Lock order: Actor User -> Post -> child rows
            // (docs/architecture/user-lifecycle.md). The pre-checks above
            // ran on possibly stale instances — an admin sanction, author
            // delete or moderation hide can land in between. Only rows
            // re-read under lock are authoritative.
            $lockedActor = $this->lockActor($user);

            if ($lockedActor === null || ! $lockedActor->canVote()) {
                throw CannotVoteException::becauseUserIsNotAllowed();
            }

            $lockedPost = Post::withTrashed()
                ->whereKey($post->id)
                ->lockForUpdate()
                ->first();

            if ($lockedPost === null || ! $lockedPost->canReceiveVotes()) {
                throw CannotVoteException::becausePostIsNotPublic();
            }

            $existingVote = PostVote::query()
                ->where('post_id', $post->id)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if ($existingVote !== null && ! $toggle) {
                return null;
            }

            if ($existingVote !== null) {
                $existingVote->delete();
            } else {
                PostVote::create([
                    'user_id' => $user->id,
                    'post_id' => $post->id,
                    'type' => $type,
                    // Dated when it was cast; `updated_at` says when it was written, which the evening's summary goes by.
                    ...($createdAt !== null ? ['created_at' => $createdAt] : []),
                ]);
            }

            // Recalculate inside the transaction so a recalc failure rolls
            // back the vote and counters never diverge from post_votes —
            // the counts and the score in one update of the post, which
            // never locks its author after it.
            //
            // The caller's post takes the row as locked above rather than reading it again, and every relation it
            // carries with it: the vote wrote only vote rows, no column of the post's.
            $post->setRawAttributes($lockedPost->getAttributes(), true);
            $this->recalculatePostCounters->fill($post);

            if ($lockedActor->locale !== null) {
                // A voter's language counts, weakly, towards the post's: worked out again in the background
                // (languages:work), marked in this one update of the post.
                $post->forceFill(['language_stale_at' => now()]);
            }

            $this->recalculatePostScore->saveWithCounts($post);

            return $existingVote === null;
        });
    }
}
