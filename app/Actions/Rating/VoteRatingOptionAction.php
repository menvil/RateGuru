<?php

namespace App\Actions\Rating;

use App\Exceptions\Abuse\RateLimitExceededException;
use App\Exceptions\Rating\CannotVoteForRatingOptionException;
use App\Models\Concerns\LocksActorForWrite;
use App\Models\Post;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\RatingVote;
use App\Models\User;
use App\Support\AbuseGuards\ActionRateLimiter;
use App\Support\AbuseGuards\RateLimitKey;
use App\Support\Cache\PostListCacheManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class VoteRatingOptionAction
{
    use LocksActorForWrite;

    public function __construct(
        private readonly ActionRateLimiter $rateLimiter,
        private readonly PostListCacheManager $postListCache,
        private readonly RefreshPostRatingTotalsAction $totals,
    ) {}

    /**
     * A member's answer to a rating question: the option chosen, in place of
     * one chosen before.
     *
     * @param  CarbonImmutable|null  $createdAt  the date a new answer takes as its own — Content Studio's executor only,
     *                                           for an answer it has found not given yet; never from a screen. An answer
     *                                           changed keeps its own `created_at` whatever is given.
     */
    public function handle(?User $user, Post $post, RatingOption $option, ?CarbonImmutable $createdAt = null): void
    {
        if ($user === null) {
            throw CannotVoteForRatingOptionException::becauseGuest();
        }

        if (! $user->canVote()) {
            throw CannotVoteForRatingOptionException::becauseUserIsNotAllowed();
        }

        if (! $post->canReceiveRatingVotes()) {
            throw CannotVoteForRatingOptionException::becausePostIsNotPublic();
        }

        if (! $user->can('vote', $post)) {
            throw CannotVoteForRatingOptionException::becauseOwnPost();
        }

        try {
            $this->rateLimiter->hitOrFail(
                key: RateLimitKey::userAction('vote', $user),
                maxAttempts: (int) config('rate_limits.vote.max_attempts'),
                decaySeconds: (int) config('rate_limits.vote.decay_seconds'),
                message: __('ui.rate_limit.voting'),
            );
        } catch (RateLimitExceededException $e) {
            throw CannotVoteForRatingOptionException::becauseRateLimited($e->getMessage(), $e->retryAfterSeconds());
        }

        $changed = $this->apply($user, $post, $option, $createdAt, replace: true) === true;

        if ($changed) {
            $this->postListCache->invalidateForPost($post);
        }
    }

    /**
     * An answer that waited for the account (CountWaitingVotesAction), now that it may vote: given only where
     * the member has not answered the question on the post yet — never replacing their answer — and outside
     * the voting limit, as each was limited when it was given, and dated when it was given (`$givenAt`).
     * Refused as a member's would be.
     *
     * @return bool true when the answer was given, false when the member had answered already
     */
    public function answerUnlessAnswered(User $user, Post $post, RatingOption $option, ?CarbonImmutable $givenAt = null): bool
    {
        if (! $user->canVote()) {
            throw CannotVoteForRatingOptionException::becauseUserIsNotAllowed();
        }

        if (! $post->canReceiveRatingVotes()) {
            throw CannotVoteForRatingOptionException::becausePostIsNotPublic();
        }

        if (! $user->can('vote', $post)) {
            throw CannotVoteForRatingOptionException::becauseOwnPost();
        }

        $given = $this->apply($user, $post, $option, $givenAt, replace: false) === true;

        if ($given) {
            $this->postListCache->invalidateForPost($post);
        }

        return $given;
    }

    /**
     * The answer under the locks: given where there is none; one already there replaced when replacing, left
     * as it is otherwise.
     *
     * @return bool|null true when the answer changed, false when it was this one already, null when left as it was
     */
    private function apply(User $user, Post $post, RatingOption $option, ?CarbonImmutable $createdAt, bool $replace): ?bool
    {
        return DB::transaction(function () use ($user, $post, $option, $createdAt, $replace): ?bool {
            // Lock order: Actor User -> Post -> rating group -> option
            // (docs/architecture/user-lifecycle.md). Pre-checks ran on
            // possibly stale instances; the locked rows decide.
            $lockedActor = $this->lockActor($user);

            if ($lockedActor === null || ! $lockedActor->canVote()) {
                throw CannotVoteForRatingOptionException::becauseUserIsNotAllowed();
            }

            $lockedPost = Post::withTrashed()
                ->whereKey($post->id)
                ->lockForUpdate()
                ->first();

            if ($lockedPost === null || ! $lockedPost->canReceiveRatingVotes()) {
                throw CannotVoteForRatingOptionException::becausePostIsNotPublic();
            }

            // The option, or its question, deleted since it was read, or the
            // option moved to another question: none to vote for here, and no
            // other option in its place.
            $group = RatingGroup::query()
                ->lockForUpdate()
                ->find($option->rating_group_id);

            if ($group === null) {
                throw CannotVoteForRatingOptionException::becauseOptionIsUnavailable();
            }

            // One of the question's own answers or of one of its regional scales: a vote is the option pressed,
            // whichever scale it is in (docs/rating/configurable-voting.md, "Regional scales").
            $lockedOption = $group->allOptions()
                ->lockForUpdate()
                ->find($option->id);

            if ($lockedOption === null) {
                throw CannotVoteForRatingOptionException::becauseOptionIsUnavailable();
            }

            // Archived counts as inactive whatever its flag says: archiving is
            // how an option is retired, and it takes no new votes. Nor does
            // an option of a scale turned off, whose buttons nobody sees: the
            // question's lock, held, is the one turning a scale off takes.
            if (! $lockedOption->takesVotes()) {
                throw CannotVoteForRatingOptionException::becauseOptionIsInactive();
            }

            if (! $group->is_active) {
                throw CannotVoteForRatingOptionException::becauseGroupIsInactive();
            }

            $existingOptionId = RatingVote::query()
                ->where('user_id', $user->id)
                ->where('post_id', $post->id)
                ->where('rating_group_id', $group->id)
                ->value('rating_option_id');

            if ($existingOptionId !== null && ! $replace) {
                return null;
            }

            RatingVote::query()->upsert(
                [[
                    'user_id' => $user->id,
                    'post_id' => $post->id,
                    'rating_group_id' => $group->id,
                    'rating_option_id' => $lockedOption->id,
                    'created_at' => $createdAt ?? now(),
                    'updated_at' => $createdAt ?? now(),
                ]],
                ['user_id', 'post_id', 'rating_group_id'],
                ['rating_option_id', 'updated_at'],
            );

            $changed = (int) $existingOptionId !== (int) $lockedOption->id;

            // The question's stored totals on the post counted again from its votes, under the post's lock: the
            // cards read them in place of the votes (docs/rating/configurable-voting.md, "Stored totals").
            if ($changed) {
                $this->totals->forPostAndGroup((int) $lockedPost->id, (int) $group->id);
            }

            return $changed;
        });
    }
}
