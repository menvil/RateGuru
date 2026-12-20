<?php

namespace App\Actions\Votes;

use App\Enums\VoteType;
use App\Exceptions\Abuse\RateLimitExceededException;
use App\Exceptions\Rating\CannotVoteForRatingOptionException;
use App\Exceptions\Votes\CannotVoteException;
use App\Models\Concerns\LocksActorForWrite;
use App\Models\Post;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\WaitingVote;
use App\Queries\Votes\WaitingVotesQuery;
use App\Support\AbuseGuards\ActionRateLimiter;
use App\Support\AbuseGuards\RateLimitKey;
use App\Support\Votes\GuestVoteSettings;
use App\Support\Votes\WaitingVoter;
use App\Support\Votes\WaitingVoters;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * A vote that waits for an account (docs/architecture/guest-votes.md): a
 * guest's, or an unconfirmed account's, while Settings → Guest votes is on.
 * It is kept apart from the post's votes and never counts in its numbers
 * until CountWaitingVotesAction makes it one. It behaves as a member's does:
 * on a post it is toggled, an answer to a question replaces the one before.
 * The voting limit is the members' one, a guest's kept by their browser.
 */
final class CastWaitingVoteAction
{
    use LocksActorForWrite;

    /** A rating answer that waits now where there was none. */
    public const string ANSWER_NEW = 'new';

    /** A rating answer waiting already, replaced by another. */
    public const string ANSWER_CHANGED = 'changed';

    /** The same answer, waiting already. */
    public const string ANSWER_SAME = 'same';

    public function __construct(
        private readonly ActionRateLimiter $rateLimiter,
        private readonly WaitingVoters $voters,
        private readonly WaitingVotesQuery $waiting,
    ) {}

    /**
     * A waiting vote on a post, toggled: one already waiting is taken back, whichever way it went, and
     * otherwise one waits.
     *
     * @return bool true when this call made a vote wait; false when it took one back, or the same vote from
     *              another tab was a moment earlier
     */
    public function onPost(WaitingVoter $voter, Post $post, VoteType $type): bool
    {
        if (! $this->voters->enabled()) {
            throw CannotVoteException::becauseGuest();
        }

        if ($voter->user !== null) {
            if (! WaitingVoters::accountWaits($voter->user)) {
                throw CannotVoteException::becauseUserIsNotAllowed();
            }

            if ((int) $post->user_id === (int) $voter->user->id) {
                throw CannotVoteException::becauseOwnPost();
            }
        }

        if (! $post->canReceiveVotes()) {
            throw CannotVoteException::becausePostIsNotPublic();
        }

        try {
            $this->hitLimit($voter);
        } catch (RateLimitExceededException $e) {
            throw CannotVoteException::becauseRateLimited($e->getMessage(), $e->retryAfterSeconds());
        }

        return DB::transaction(function () use ($voter, $post, $type): bool {
            if (! $this->accountStillWaits($voter, $post)) {
                throw CannotVoteException::becauseUserIsNotAllowed();
            }

            $waiting = WaitingVote::query()
                ->where('owner', $voter->owner)
                ->where('post_id', $post->id)
                ->where('target', WaitingVote::TARGET_POST)
                ->lockForUpdate()
                ->first();

            if ($waiting !== null) {
                $waiting->delete();

                return false;
            }

            if ($this->waitingCount($voter) >= GuestVoteSettings::MOST_WAITING) {
                throw $voter->user === null ? CannotVoteException::becauseTooManyWaiting() : CannotVoteException::becauseTooManyWaitingForConfirmation();
            }

            try {
                // A savepoint of its own: PostgreSQL aborts a transaction on a failed insert.
                DB::transaction(fn () => WaitingVote::query()->create([
                    ...$this->ownership($voter, $post),
                    'target' => WaitingVote::TARGET_POST,
                    'vote_type' => $type,
                ]));
            } catch (UniqueConstraintViolationException) {
                // The same vote from another tab, a moment before: it waits already, made by that call.
                return false;
            }

            return true;
        });
    }

    /**
     * A waiting answer to a rating question, in place of one given before.
     *
     * @return self::ANSWER_* whether this call gave a new answer, replaced one, or found this one waiting already
     */
    public function onRating(WaitingVoter $voter, Post $post, RatingOption $option): string
    {
        if (! $this->voters->enabled()) {
            throw CannotVoteForRatingOptionException::becauseGuest();
        }

        if ($voter->user !== null) {
            if (! WaitingVoters::accountWaits($voter->user)) {
                throw CannotVoteForRatingOptionException::becauseUserIsNotAllowed();
            }

            if ((int) $post->user_id === (int) $voter->user->id) {
                throw CannotVoteForRatingOptionException::becauseOwnPost();
            }
        }

        if (! $post->canReceiveRatingVotes()) {
            throw CannotVoteForRatingOptionException::becausePostIsNotPublic();
        }

        // The option and its question as they are now: archived counts as inactive whatever its flag says.
        // One of its own answers or of a regional scale switched on, as a member's vote may be.
        $group = RatingGroup::query()->find($option->rating_group_id);
        $current = $group?->allOptions()->find($option->id);

        if ($group === null || $current === null) {
            throw CannotVoteForRatingOptionException::becauseOptionIsUnavailable();
        }

        if (! $current->takesVotes()) {
            throw CannotVoteForRatingOptionException::becauseOptionIsInactive();
        }

        if (! $group->is_active) {
            throw CannotVoteForRatingOptionException::becauseGroupIsInactive();
        }

        try {
            $this->hitLimit($voter);
        } catch (RateLimitExceededException $e) {
            throw CannotVoteForRatingOptionException::becauseRateLimited($e->getMessage(), $e->retryAfterSeconds());
        }

        $target = WaitingVote::ratingTarget((int) $group->id);

        return DB::transaction(function () use ($voter, $post, $group, $current, $target): string {
            if (! $this->accountStillWaits($voter, $post)) {
                throw CannotVoteForRatingOptionException::becauseUserIsNotAllowed();
            }

            $waiting = WaitingVote::query()
                ->where('owner', $voter->owner)
                ->where('post_id', $post->id)
                ->where('target', $target)
                ->lockForUpdate()
                ->first();

            if ($waiting !== null) {
                if ((int) $waiting->rating_option_id === (int) $current->id) {
                    return self::ANSWER_SAME;
                }

                // Answered again now, in this browser: when and where it was cast go together.
                $waiting->update(['rating_option_id' => $current->id, 'browser_hash' => $voter->browserHash]);

                return self::ANSWER_CHANGED;
            }

            if ($this->waitingCount($voter) >= GuestVoteSettings::MOST_WAITING) {
                throw $voter->user === null ? CannotVoteForRatingOptionException::becauseTooManyWaiting() : CannotVoteForRatingOptionException::becauseTooManyWaitingForConfirmation();
            }

            try {
                DB::transaction(fn () => WaitingVote::query()->create([
                    ...$this->ownership($voter, $post),
                    'target' => $target,
                    'rating_group_id' => $group->id,
                    'rating_option_id' => $current->id,
                ]));
            } catch (UniqueConstraintViolationException) {
                // An answer from another tab, a moment before: this one, the later, takes its place.
                $winner = WaitingVote::query()
                    ->where('owner', $voter->owner)
                    ->where('post_id', $post->id)
                    ->where('target', $target)
                    ->lockForUpdate()
                    ->first();

                if ($winner === null || (int) $winner->rating_option_id === (int) $current->id) {
                    return self::ANSWER_SAME;
                }

                $winner->update(['rating_option_id' => $current->id, 'browser_hash' => $voter->browserHash]);

                return self::ANSWER_CHANGED;
            }

            return self::ANSWER_NEW;
        });
    }

    /**
     * An account's vote, under the lock on its row taken first, as every write about an account takes it
     * (docs/architecture/user-lifecycle.md), and allowed by PostPolicy::voteWhileWaiting on that row: an account
     * confirmed, claimed, anonymised or removed meanwhile has none to cast, and none is left behind the deletion
     * of its waiting votes. A guest has no row to lock.
     */
    private function accountStillWaits(WaitingVoter $voter, Post $post): bool
    {
        if ($voter->user === null) {
            return true;
        }

        $locked = $this->lockActor($voter->user);

        return $locked !== null && Gate::forUser($locked)->allows('voteWhileWaiting', $post);
    }

    /** @return array{owner: string, browser_hash: string, user_id: int|null, post_id: int} */
    private function ownership(WaitingVoter $voter, Post $post): array
    {
        return [
            'owner' => $voter->owner,
            'browser_hash' => $voter->browserHash,
            'user_id' => $voter->user?->id,
            'post_id' => (int) $post->id,
        ];
    }

    /** Counted as the bar counts them: a vote on a post hidden since takes no place in the voter's limit. */
    private function waitingCount(WaitingVoter $voter): int
    {
        return $this->waiting->count($voter->owner);
    }

    private function hitLimit(WaitingVoter $voter): void
    {
        $this->rateLimiter->hitOrFail(
            key: $voter->user !== null ? RateLimitKey::userAction('vote', $voter->user) : RateLimitKey::browserAction('vote', $voter->browserHash),
            maxAttempts: (int) config('rate_limits.vote.max_attempts'),
            decaySeconds: (int) config('rate_limits.vote.decay_seconds'),
            message: __('ui.rate_limit.voting'),
        );

        // A browser that drops its cookie gets a new one, and a new limit with it: its network's limit stays.
        if ($voter->user === null && $voter->ip !== null) {
            $this->rateLimiter->hitOrFail(
                key: RateLimitKey::networkAction('waiting-vote', $voter->ip),
                maxAttempts: (int) config('rate_limits.guest_vote_network.max_attempts'),
                decaySeconds: (int) config('rate_limits.guest_vote_network.decay_seconds'),
                message: __('ui.rate_limit.voting'),
            );
        }
    }
}
