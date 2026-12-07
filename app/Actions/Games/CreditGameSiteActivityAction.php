<?php

namespace App\Actions\Games;

use App\Enums\GameAudience;
use App\Enums\GameEventType;
use App\Enums\GameMilestone;
use App\Enums\GameOnwardKind;
use App\Models\GameAttempt;
use App\Models\GameEvent;
use App\Models\PostVote;
use App\Models\RatingGroup;
use App\Models\RatingVote;
use App\Models\User;
use App\Models\WaitingVote;
use App\Support\Games\Flow\FlowStepDraft;
use App\Support\Games\Play\GameVisitor;
use App\Support\Votes\WaitingVoter;
use Illuminate\Support\Facades\DB;

/**
 * What a visitor does on the site after a game sent them there, credited to
 * that play within 30 minutes of leaving it (docs/architecture/games.md, "Ways
 * on"): a vote on the post the flow sent them to, an answer to a rating group
 * it asked, three votes after leaving for the feed, a sign-in or sign-up form
 * opened on the post it went on to. Called by the voting components once a vote
 * is in, and by the traffic signal once a form is shown; what counts is read
 * back from the database, never taken from the page — a vote taken back is no
 * vote. A guest's vote waiting for an account (docs/architecture/guest-votes.md)
 * counts as a member's: the person did the same, and whether it ever counts on
 * the post is the sign-up's to say, counted on its own.
 */
final class CreditGameSiteActivityAction
{
    private const int WINDOW_MINUTES = 30;

    private const int FEED_VOTES = 3;

    public function __construct(
        private readonly GameEventRecorder $events,
        private readonly GameMilestoneRecorder $milestones,
    ) {}

    public function postVoteChanged(User $user, int $postId, ?string $browserHash): void
    {
        $attempt = $this->sender($user, $browserHash);

        if ($attempt === null) {
            return;
        }

        DB::transaction(function () use ($user, $postId, $attempt): void {
            $locked = GameAttempt::query()->whereKey($attempt->id)->lockForUpdate()->first();

            if ($locked === null) {
                return;
            }

            $visitor = $this->visitorOf($locked, $user);

            if ($locked->onward_kind === GameOnwardKind::Post && (int) $locked->onward_post_id === $postId
                && PostVote::query()->where('post_id', $postId)->where('user_id', $user->id)->exists()) {
                $this->credit($locked, $visitor, GameEventType::PostVoted, GameMilestone::PostVoted);
            }

            if ($locked->onward_kind === GameOnwardKind::Feed
                && PostVote::query()->where('user_id', $user->id)->where('created_at', '>=', $locked->onward_at)->count() >= self::FEED_VOTES) {
                $this->credit($locked, $visitor, GameEventType::FeedVoted, GameMilestone::FeedVoted);
            }
        });
    }

    public function ratingAnswered(User $user, int $postId, string $groupKey, ?string $browserHash): void
    {
        $attempt = $this->sender($user, $browserHash);

        if ($attempt === null || $attempt->onward_kind !== GameOnwardKind::Post || (int) $attempt->onward_post_id !== $postId) {
            return;
        }

        DB::transaction(function () use ($user, $postId, $groupKey, $attempt): void {
            $locked = GameAttempt::query()->whereKey($attempt->id)->lockForUpdate()->first();
            $groupId = $locked === null ? null : $this->askedGroup($locked, $groupKey);

            if ($locked === null || $groupId === null
                || ! RatingVote::query()->where('post_id', $postId)->where('user_id', $user->id)->where('rating_group_id', $groupId)->exists()) {
                return;
            }

            $this->credit($locked, $this->visitorOf($locked, $user), GameEventType::PostRated, GameMilestone::PostRated);
        });
    }

    /** A waiting vote cast or taken back: credited as postVoteChanged() credits a member's, read back from the waiting votes. */
    public function waitingPostVoteChanged(WaitingVoter $voter, int $postId): void
    {
        $attempt = $this->waitingSender($voter);

        if ($attempt === null) {
            return;
        }

        DB::transaction(function () use ($voter, $postId, $attempt): void {
            $locked = GameAttempt::query()->whereKey($attempt->id)->lockForUpdate()->first();

            if ($locked === null) {
                return;
            }

            $visitor = $this->waitingVisitorOf($locked, $voter);
            $votes = fn () => WaitingVote::query()->where('owner', $voter->owner)->where('target', WaitingVote::TARGET_POST);

            if ($locked->onward_kind === GameOnwardKind::Post && (int) $locked->onward_post_id === $postId
                && $votes()->where('post_id', $postId)->exists()) {
                $this->credit($locked, $visitor, GameEventType::PostVoted, GameMilestone::PostVoted);
            }

            // When each vote was cast: taken over by an account, a vote waits from then on (`created_at`) but keeps its moment.
            if ($locked->onward_kind === GameOnwardKind::Feed
                && $votes()->where('updated_at', '>=', $locked->onward_at)->count() >= self::FEED_VOTES) {
                $this->credit($locked, $visitor, GameEventType::FeedVoted, GameMilestone::FeedVoted);
            }
        });
    }

    /** A waiting answer to a rating: credited as ratingAnswered() credits a member's, read back from the waiting votes. */
    public function waitingRatingAnswered(WaitingVoter $voter, int $postId, string $groupKey): void
    {
        $attempt = $this->waitingSender($voter);

        if ($attempt === null || $attempt->onward_kind !== GameOnwardKind::Post || (int) $attempt->onward_post_id !== $postId) {
            return;
        }

        DB::transaction(function () use ($voter, $postId, $groupKey, $attempt): void {
            $locked = GameAttempt::query()->whereKey($attempt->id)->lockForUpdate()->first();
            $groupId = $locked === null ? null : $this->askedGroup($locked, $groupKey);

            if ($locked === null || $groupId === null
                || ! WaitingVote::query()->where('owner', $voter->owner)->where('post_id', $postId)->where('target', WaitingVote::ratingTarget($groupId))->exists()) {
                return;
            }

            $this->credit($locked, $this->waitingVisitorOf($locked, $voter), GameEventType::PostRated, GameMilestone::PostRated);
        });
    }

    /**
     * A sign-in or sign-up form was shown in this browser (the traffic
     * signal `signup_form`) on the page of `$postId`: credited once to the
     * latest guest play of the browser that went on to that post within the
     * window. A form shown anywhere else — the feed, another post, the
     * sign-in and sign-up pages, which name no post — is credited to none.
     * The cookie is the games' own: recorded whether or not visits are.
     */
    public function signInFormShown(string $browserHash, ?int $postId): void
    {
        if ($postId === null) {
            return;
        }

        $attempt = GameAttempt::query()
            ->where('audience', GameAudience::Anonymous)
            ->where('visitor_hash', $browserHash)
            ->where('onward_kind', GameOnwardKind::Post)
            ->where('onward_post_id', $postId)
            ->where('onward_at', '>=', now()->subMinutes(self::WINDOW_MINUTES))
            ->orderByDesc('onward_at')
            ->first();

        if ($attempt === null) {
            return;
        }

        DB::transaction(function () use ($attempt, $browserHash): void {
            $locked = GameAttempt::query()->whereKey($attempt->id)->lockForUpdate()->first();

            if ($locked !== null) {
                $this->credit($locked, new GameVisitor(GameAudience::Anonymous, null, $locked->visitor_hash, $browserHash), GameEventType::PostSignInForm);
            }
        });
    }

    /** The play that sent this visitor onto the site within the window: theirs, or their browser's before they signed in. */
    private function sender(User $user, ?string $browserHash): ?GameAttempt
    {
        return GameAttempt::query()
            ->whereIn('onward_kind', [GameOnwardKind::Post, GameOnwardKind::Feed])
            ->where('onward_at', '>=', now()->subMinutes(self::WINDOW_MINUTES))
            ->where(fn ($query) => $query
                ->where('user_id', $user->id)
                ->when($browserHash !== null, fn ($query) => $query->orWhere(fn ($guest) => $guest->where('visitor_hash', $browserHash)->whereNull('user_id'))))
            ->orderByDesc('onward_at')
            ->first();
    }

    /** The play that sent the waiting voter onto the site within the window: the account's or its browser's, a guest's browser's. */
    private function waitingSender(WaitingVoter $voter): ?GameAttempt
    {
        if ($voter->user !== null) {
            return $this->sender($voter->user, $voter->browserHash === '' ? null : $voter->browserHash);
        }

        return GameAttempt::query()
            ->whereIn('onward_kind', [GameOnwardKind::Post, GameOnwardKind::Feed])
            ->where('onward_at', '>=', now()->subMinutes(self::WINDOW_MINUTES))
            ->where('visitor_hash', $voter->browserHash)
            ->whereNull('user_id')
            ->orderByDesc('onward_at')
            ->first();
    }

    /** The id of the rating group of this key, when a step of the play's version that sends to a post asks it; null otherwise. */
    private function askedGroup(GameAttempt $attempt, string $groupKey): ?int
    {
        $asked = array_merge(...array_map(
            fn (FlowStepDraft $step): array => $step->sendsToPost() ? $step->askGroups() : [],
            $attempt->version->read()->flowSteps(),
        ) ?: [[]]);

        if (! in_array($groupKey, $asked, true)) {
            return null;
        }

        $id = RatingGroup::query()->where('key', $groupKey)->value('id');

        return $id === null ? null : (int) $id;
    }

    /** Records the moment on the play once, and reaches the milestone it is, if it is one. */
    private function credit(GameAttempt $attempt, GameVisitor $visitor, GameEventType $type, ?GameMilestone $milestone = null): void
    {
        if (GameEvent::query()->where('attempt_id', $attempt->id)->where('type', $type)->exists()) {
            return;
        }

        $this->events->record($type, (int) $attempt->game_id, $visitor, attempt: $attempt);

        if ($milestone !== null) {
            $this->milestones->reach($milestone, $attempt, $visitor);
        }
    }

    private function visitorOf(GameAttempt $attempt, User $user): GameVisitor
    {
        return new GameVisitor(GameAudience::Authenticated, (int) $user->id, null, $attempt->visitor_hash);
    }

    private function waitingVisitorOf(GameAttempt $attempt, WaitingVoter $voter): GameVisitor
    {
        return $voter->user !== null
            ? $this->visitorOf($attempt, $voter->user)
            : new GameVisitor(GameAudience::Anonymous, null, $attempt->visitor_hash, $voter->browserHash);
    }
}
