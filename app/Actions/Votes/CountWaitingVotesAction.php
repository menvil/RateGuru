<?php

namespace App\Actions\Votes;

use App\Actions\Analytics\RecordUserActivityAction;
use App\Actions\Games\CreditGameSiteActivityAction;
use App\Actions\Rating\VoteRatingOptionAction;
use App\Enums\UserActivity;
use App\Exceptions\Rating\CannotVoteForRatingOptionException;
use App\Exceptions\Votes\CannotVoteException;
use App\Models\Post;
use App\Models\RatingOption;
use App\Models\User;
use App\Models\WaitingVote;
use App\Support\Engagement\SiteFacts;
use App\Support\Votes\WaitingVoter;
use App\Support\Votes\WaitingVotesCounted;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Counts the votes that waited for an account, now that it may vote
 * (docs/architecture/guest-votes.md): the account's own, and the browser's it
 * signed in from. Each becomes a post vote or a rating answer as the member's
 * own would — unless the member has one there already, which stays, or it is
 * no longer possible: their own post, a post gone, an option retired. Every
 * one of them is deleted then, counted or not — but for one a failure that
 * may pass stopped, which is reported and left to wait; it never stops the
 * others, nor the sign-in that counts them.
 */
final class CountWaitingVotesAction
{
    private const string COUNTED = 'counted';

    /** No longer possible, or the member's own vote is there: deleted. */
    private const string LET_GO = 'let_go';

    /** A failure that may pass: left to wait. */
    private const string KEPT = 'kept';

    public function __construct(
        private readonly VotePostAction $votes,
        private readonly VoteRatingOptionAction $answers,
        private readonly RecordUserActivityAction $activity,
        private readonly CreditGameSiteActivityAction $games,
        private readonly SiteFacts $facts,
    ) {}

    public function handle(User $user, ?string $browserHash = null): WaitingVotesCounted
    {
        if (! $user->canVote()) {
            return new WaitingVotesCounted(0, 0);
        }

        $owners = [WaitingVoter::ownerOfAccount((int) $user->id)];

        if ($browserHash !== null && $browserHash !== '') {
            $owners[] = WaitingVoter::ownerOfBrowser($browserHash);
        }

        $waiting = WaitingVote::query()->whereIn('owner', $owners)->orderBy('id')->get();

        if ($waiting->isEmpty()) {
            return new WaitingVotesCounted(0, 0);
        }

        // One vote for a post or a question, the latest cast, where the account and the browser both have one.
        $latest = $waiting
            ->sortBy(fn (WaitingVote $vote): string => $vote->updated_at?->format('Y-m-d H:i:s.u').'#'.str_pad((string) $vote->id, 20, '0', STR_PAD_LEFT))
            ->keyBy(fn (WaitingVote $vote): string => $vote->post_id.'|'.$vote->target)
            ->sortBy('id');

        $counted = [];
        $kept = [];

        foreach ($latest as $key => $vote) {
            match ($this->count($user, $vote)) {
                self::COUNTED => $counted[] = $vote,
                self::KEPT => $kept[$key] = true,
                default => null,
            };
        }

        // A game that sent this person on credits each vote by when it was cast, now that an account stands behind it.
        $this->games->waitingVotesCounted($user, $counted);

        // A vote kept for a failure that may pass waits on, with any older one of the same post or question.
        $settled = $waiting->reject(fn (WaitingVote $vote): bool => isset($kept[$vote->post_id.'|'.$vote->target]));
        WaitingVote::query()->whereKey($settled->modelKeys())->delete();

        return new WaitingVotesCounted(count($counted), $latest->count() - count($counted) - count($kept));
    }

    /** @return self::COUNTED|self::LET_GO|self::KEPT */
    private function count(User $user, WaitingVote $vote): string
    {
        // The question a counted answer was to; none for a vote on the post itself.
        $question = null;

        try {
            $post = Post::query()->find($vote->post_id);

            if ($post === null) {
                return self::LET_GO;
            }

            // Dated when it was cast, as what came after a game reads it by then.
            $castAt = $vote->updated_at === null ? null : CarbonImmutable::instance($vote->updated_at);

            if ($vote->isPostVote()) {
                if ($vote->vote_type === null || ! $this->votes->castUnlessVoted($user, $post, $vote->vote_type, $castAt)) {
                    return self::LET_GO;
                }
            } else {
                $option = RatingOption::query()->with('group')->find($vote->rating_option_id);

                if ($option === null || ! $this->answers->answerUnlessAnswered($user, $post, $option, $castAt)) {
                    return self::LET_GO;
                }

                $question = (int) $option->rating_group_id;
            }
        } catch (CannotVoteException|CannotVoteForRatingOptionException) {
            return self::LET_GO;
        } catch (Throwable $exception) {
            // A deadlock or a lost connection says nothing of the vote: it waits for the next sign-in, or its days.
            report($exception);

            return self::KEPT;
        }

        // The member's day; the vote counted on its visit already, when it started to wait.
        $this->activity->quietly($user, UserActivity::Voted, (int) $post->id, null, CarbonImmutable::now());

        // For Engagement, a vote is what it was when it was cast (docs/architecture/engagement.md).
        $question === null
            ? $this->facts->votedOnPost($user, $post, $castAt ?? CarbonImmutable::now())
            : $this->facts->answeredRating($user, $post, $question, $castAt ?? CarbonImmutable::now());

        return self::COUNTED;
    }
}
