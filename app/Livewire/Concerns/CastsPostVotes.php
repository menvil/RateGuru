<?php

namespace App\Livewire\Concerns;

use App\Actions\Analytics\RecordUserActivityAction;
use App\Actions\Games\CreditGameSiteActivityAction;
use App\Actions\Votes\CastWaitingVoteAction;
use App\Actions\Votes\VotePostAction;
use App\Enums\AuthTrigger;
use App\Enums\UserActivity;
use App\Enums\VoteType;
use App\Exceptions\Votes\CannotVoteException;
use App\Livewire\Votes\WaitingVotesBar;
use App\Models\Post;
use App\Models\User;
use App\Queries\Votes\WaitingVotesQuery;
use App\Support\Engagement\SiteFacts;
use App\Support\Games\Play\GameVisitorResolver;
use App\Support\Observability\GuestVoteAttemptLog;
use App\Support\Votes\WaitingVoters;
use Carbon\CarbonImmutable;

/**
 * A post's up and down vote as its arrows cast it, wherever they are drawn: the post page's and the panel's own
 * buttons (PostVoting), and a list's one voting for its cards (CardVoting). What came of a vote reaches the page by
 * events: `post-voted` for the page's own scripts, `post-voted.{id}` for the post's other copies, and
 * `post-vote-error` for the message a card shows. Used beside CreditsGameSiteActivity and OpensAuthModal.
 */
trait CastsPostVotes
{
    /**
     * @param  Post|null  $post  the post as it is now, while it is published
     * @return string|null null once the vote is in; otherwise what to say beside the arrows, '' for nothing
     */
    private function castPostVote(int $postId, ?Post $post, VoteType $type): ?string
    {
        $user = auth()->user();
        $voters = app(WaitingVoters::class);
        $guestVoteAttempts = app(GuestVoteAttemptLog::class);

        if ($voters->waits($user)) {
            if ($user === null) {
                $guestVoteAttempts->record('post', ['post_id' => $postId, 'vote' => $type->value]);
            }

            return $this->castWaitingPostVote($postId, $post, $type, $voters);
        }

        if ($user === null) {
            $guestVoteAttempts->record('post', ['post_id' => $postId, 'vote' => $type->value]);

            // Signing in cannot bring back a post that is gone: that is the
            // answer then, as a member gets it, not the sign-in dialog.
            if ($post === null) {
                return __('ui.post.unavailable');
            }

            $error = __('ui.voting.sign_in_to_vote');
            $this->dispatch('post-vote-error', postId: $postId, message: $error);
            $this->askGuestToAuthenticate(AuthTrigger::Vote);

            return $error;
        }

        if ($post === null) {
            return __('ui.post.unavailable');
        }

        if (! $user->can('vote', $post)) {
            return '';
        }

        if ($this->memberPostVote($post, $user) === $type) {
            return '';
        }

        try {
            $cast = app(VotePostAction::class)->handle($user, $post, $type);
        } catch (CannotVoteException $e) {
            $this->dispatch('post-vote-error', postId: $postId, message: $e->getMessage());

            return $e->getMessage();
        }

        $this->creditGame(fn (CreditGameSiteActivityAction $credit) => $credit->postVoteChanged($user, $postId, app(GameVisitorResolver::class)->browserHash()));

        // A vote cast where there was none, as the action found it under its lock — not as read above,
        // which a concurrent vote can have changed; one taken back or turned the other way is no new vote.
        if ($cast) {
            $now = CarbonImmutable::now();
            app(RecordUserActivityAction::class)->quietly($user, UserActivity::Voted, $postId, app(GameVisitorResolver::class)->browserHash(), $now);
            app(SiteFacts::class)->votedOnPost($user, $post, $now);
        }

        $this->dispatch('post-voted', postId: $postId);
        $this->dispatch('post-voted.'.$postId, postId: $postId);

        return null;
    }

    /**
     * A guest's vote, or an unconfirmed account's, while guest votes are on: it waits for the account, shown as
     * the viewer's, never in the post's counts (docs/architecture/guest-votes.md). The same arrow again changes
     * nothing, as for a member; the other takes the vote back.
     */
    private function castWaitingPostVote(int $postId, ?Post $post, VoteType $type, WaitingVoters $voters): ?string
    {
        if ($post === null) {
            return __('ui.post.unavailable');
        }

        $voter = $voters->casting(auth()->user());

        if ($voter === null || $this->waitingPostVote($voter->owner, $postId) === $type) {
            return '';
        }

        try {
            $waits = app(CastWaitingVoteAction::class)->onPost($voter, $post, $type);
        } catch (CannotVoteException $e) {
            $this->dispatch('post-vote-error', postId: $postId, message: $e->getMessage());

            return $e->getMessage();
        }

        // A new vote, not one taken back, counts on the browser's visit as a member's does.
        if ($waits) {
            app(RecordUserActivityAction::class)->waitingVoteQuietly($postId, $voter->browserHash, CarbonImmutable::now(), rating: false);
        }

        $this->dispatch('post-voted', postId: $postId);
        $this->dispatch('post-voted.'.$postId, postId: $postId);
        $this->dispatch(WaitingVotesBar::CAST);

        return null;
    }

    /** The viewer's vote on the post waiting for an account, under their owner key. */
    private function waitingPostVote(string $owner, int $postId): ?VoteType
    {
        $vote = app(WaitingVotesQuery::class)->postVotes($owner, [$postId])[$postId] ?? null;

        return $vote === null ? null : VoteType::tryFrom($vote);
    }

    /** The member's own vote on the post, as it counts. */
    private function memberPostVote(Post $post, User $user): ?VoteType
    {
        return $post->postVotes()
            ->where('user_id', $user->id)
            ->first()
            ?->type;
    }
}
