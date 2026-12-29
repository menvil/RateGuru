<?php

namespace App\Livewire\Concerns;

use App\Actions\Analytics\RecordUserActivityAction;
use App\Actions\Games\CreditGameSiteActivityAction;
use App\Actions\Rating\VoteRatingOptionAction;
use App\Actions\Votes\CastWaitingVoteAction;
use App\Enums\AuthTrigger;
use App\Enums\UserActivity;
use App\Exceptions\Rating\CannotVoteForRatingOptionException;
use App\Livewire\Votes\WaitingVotesBar;
use App\Models\Post;
use App\Models\RatingOption;
use App\Models\RatingVote;
use App\Support\Engagement\SiteFacts;
use App\Support\Games\Play\GameVisitorResolver;
use App\Support\Observability\GuestVoteAttemptLog;
use App\Support\Rating\RatingConfigurationManager;
use App\Support\Rating\ViewerRatingScales;
use App\Support\Votes\WaitingVoters;
use Carbon\CarbonImmutable;

/**
 * An answer to a post's rating question as its options give it, wherever they are drawn: the post page's and the
 * panel's own question (RatingVoting), and a list's one voting for its cards (CardVoting). The post's other copies of
 * the question hear the answer by `rating-voted.{post}.{question}`, named so that only they do. Used beside
 * CreditsGameSiteActivity and OpensAuthModal.
 */
trait AnswersRatingQuestions
{
    /**
     * @param  int|null  $postId  the post the answer was given for, as a guest's attempt is logged: kept when the post is gone
     * @return string|null null once the answer is in; otherwise what to say under the question, '' for nothing
     */
    private function answerRatingQuestion(?int $postId, ?Post $post, string $groupKey, int $optionId): ?string
    {
        $user = auth()->user();
        $voters = app(WaitingVoters::class);

        if ($voters->waits($user)) {
            if ($user === null) {
                $this->recordGuestRatingAttempt($postId, $groupKey, $optionId);
            }

            return $this->answerRatingQuestionAndWait($post, $groupKey, $optionId, $voters);
        }

        if ($user === null) {
            $this->recordGuestRatingAttempt($postId, $groupKey, $optionId);

            // Signing in cannot bring back a post or an option that is gone:
            // that is the answer then, as a member gets it, not the dialog.
            if ($post === null || ! $post->canReceiveRatingVotes()) {
                return __('ui.post.unavailable');
            }

            if ($this->activeRatingOption($groupKey, $optionId) === null) {
                return __('ui.voting.option_unavailable');
            }

            $this->askGuestToAuthenticate(AuthTrigger::Rating);

            return __('ui.voting.sign_in_to_vote');
        }

        if ($post === null) {
            return __('ui.post.unavailable');
        }

        if (! $user->can('vote', $post)) {
            return '';
        }

        $option = $this->activeRatingOption($groupKey, $optionId);

        if ($option === null) {
            return __('ui.voting.option_unavailable');
        }

        // Whether the question had an answer of theirs already: a changed answer is no new vote.
        $answered = RatingVote::query()
            ->where('user_id', $user->id)
            ->where('post_id', $post->id)
            ->where('rating_group_id', $option->rating_group_id)
            ->exists();

        try {
            app(VoteRatingOptionAction::class)->handle($user, $post, $option);
        } catch (CannotVoteForRatingOptionException $e) {
            return $e->getMessage();
        }

        $postId = (int) $post->id;
        $this->creditGame(fn (CreditGameSiteActivityAction $credit) => $credit->ratingAnswered($user, $postId, $groupKey, app(GameVisitorResolver::class)->browserHash()));

        if (! $answered) {
            $now = CarbonImmutable::now();
            app(RecordUserActivityAction::class)->quietly($user, UserActivity::Voted, $postId, app(GameVisitorResolver::class)->browserHash(), $now);
            app(SiteFacts::class)->answeredRating($user, $post, (int) $option->rating_group_id, $now);
        }

        $this->dispatch($this->ratingAnsweredEvent($postId, $groupKey), postId: $post->id, groupKey: $groupKey);

        return null;
    }

    /**
     * A guest's answer, or an unconfirmed account's, while guest votes are on: it waits for the account, shown
     * as the viewer's beside the answers so far, never among them (docs/architecture/guest-votes.md).
     */
    private function answerRatingQuestionAndWait(?Post $post, string $groupKey, int $optionId, WaitingVoters $voters): ?string
    {
        if ($post === null || ! $post->canReceiveRatingVotes()) {
            return __('ui.post.unavailable');
        }

        $option = $this->activeRatingOption($groupKey, $optionId);

        if ($option === null) {
            return __('ui.voting.option_unavailable');
        }

        $voter = $voters->casting(auth()->user());

        if ($voter === null) {
            return '';
        }

        $postId = (int) $post->id;

        try {
            $answer = app(CastWaitingVoteAction::class)->onRating($voter, $post, $option);
        } catch (CannotVoteForRatingOptionException $e) {
            return $e->getMessage();
        }

        // A new answer, not one changed, counts on the browser's visit as a member's does.
        if ($answer === CastWaitingVoteAction::ANSWER_NEW) {
            app(RecordUserActivityAction::class)->waitingVoteQuietly($postId, $voter->browserHash, CarbonImmutable::now(), rating: true);
        }

        $this->dispatch($this->ratingAnsweredEvent($postId, $groupKey), postId: $post->id, groupKey: $groupKey);
        $this->dispatch(WaitingVotesBar::CAST);

        return null;
    }

    private function recordGuestRatingAttempt(?int $postId, string $groupKey, int $optionId): void
    {
        app(GuestVoteAttemptLog::class)->record('rating', [
            'post_id' => $postId,
            'rating_group' => $groupKey,
            'rating_option_id' => $optionId,
        ]);
    }

    /** The answer's event, named for its post and question: only their copies hear it. */
    private function ratingAnsweredEvent(int $postId, string $groupKey): string
    {
        return 'rating-voted.'.$postId.'.'.$groupKey;
    }

    /**
     * The option asked for, while it is one of the buttons this visitor sees for the question: its active options,
     * or those of the regional scale the visitor sees (ViewerRatingScales); archived counts as inactive whatever its
     * flag says, as VoteRatingOptionAction counts it.
     */
    private function activeRatingOption(string $groupKey, int $optionId): ?RatingOption
    {
        $group = app(RatingConfigurationManager::class)->activeGroupByKey($groupKey);

        return $group === null ? null : app(ViewerRatingScales::class)->buttonsOf($group, auth()->user())->firstWhere('id', $optionId);
    }
}
