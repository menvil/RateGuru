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
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What a visitor does on the site after a game sent them there, credited to
 * that play within 30 minutes of leaving it (docs/architecture/games.md, "Ways
 * on"): a vote on the post the flow sent them to, an answer to a rating group
 * it asked, three votes after leaving for the feed, a sign-in or sign-up form
 * opened on the post it went on to. Called by the voting components once a vote
 * is in, and by the traffic signal once a form is shown; what counts is read
 * back from the database, never taken from the page — a vote taken back is no
 * vote. A vote that waited for an account (docs/architecture/guest-votes.md)
 * counts once the account may vote and the vote counts with it, by when it was
 * cast: a guest's click alone is no moment of the play, as a bot clicks too.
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
        $attempt = $this->sender($user, array_filter([$browserHash]));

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

            if ($locked->onward_kind === GameOnwardKind::Feed && $this->feedVotes($user, $locked, CarbonImmutable::now()) >= self::FEED_VOTES) {
                $this->credit($locked, $visitor, GameEventType::FeedVoted, GameMilestone::FeedVoted);
            }
        });
    }

    public function ratingAnswered(User $user, int $postId, string $groupKey, ?string $browserHash): void
    {
        $attempt = $this->sender($user, array_filter([$browserHash]));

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

    /**
     * The votes that waited for an account, counted now that it may vote
     * (CountWaitingVotesAction): each credited as a member's would have been
     * when it was cast, to the play that sent this person on within the 30
     * minutes before — now that an account stands behind it. When it was cast
     * is its `updated_at`: a vote taken over by an account waits from then on
     * (`created_at`), but was not cast then; the post vote it became is dated
     * then too. One that fails is reported and keeps none of the others back.
     *
     * @param  list<WaitingVote>  $counted  the votes and answers that became the account's, the latest of each
     */
    public function waitingVotesCounted(User $user, array $counted): void
    {
        // The person's browsers: a vote goes to their latest play before it in any of them, as a member's does.
        $browsers = array_values(array_unique(array_filter(array_map(fn (WaitingVote $vote): string => (string) $vote->browser_hash, $counted))));

        foreach ($counted as $vote) {
            try {
                $this->waitingVoteCounted($user, $vote, $browsers);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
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

    /** @param  list<string>  $browsers */
    private function waitingVoteCounted(User $user, WaitingVote $vote, array $browsers): void
    {
        $castAt = $vote->updated_at === null ? null : CarbonImmutable::instance($vote->updated_at);
        $attempt = $castAt === null ? null : $this->sender($user, $browsers, $castAt);

        if ($castAt === null || $attempt === null) {
            return;
        }

        DB::transaction(function () use ($user, $vote, $attempt, $castAt): void {
            $locked = GameAttempt::query()->whereKey($attempt->id)->lockForUpdate()->first();

            if ($locked === null) {
                return;
            }

            $visitor = $this->visitorOf($locked, $user);
            $sentHere = $locked->onward_kind === GameOnwardKind::Post && (int) $locked->onward_post_id === (int) $vote->post_id;

            if ($vote->isPostVote()) {
                // Read back, as a member's vote is: one taken back since it was counted is no vote.
                if ($sentHere && PostVote::query()->where('post_id', $vote->post_id)->where('user_id', $user->id)->exists()) {
                    $this->credit($locked, $visitor, GameEventType::PostVoted, GameMilestone::PostVoted);
                }

                if ($locked->onward_kind === GameOnwardKind::Feed && $this->feedVotes($user, $locked, $castAt) >= self::FEED_VOTES) {
                    $this->credit($locked, $visitor, GameEventType::FeedVoted, GameMilestone::FeedVoted);
                }

                return;
            }

            if ($sentHere && $vote->rating_group_id !== null && $this->asks($locked, (int) $vote->rating_group_id)
                && RatingVote::query()->where('post_id', $vote->post_id)->where('user_id', $user->id)->where('rating_group_id', $vote->rating_group_id)->exists()) {
                $this->credit($locked, $visitor, GameEventType::PostRated, GameMilestone::PostRated);
            }
        });
    }

    /**
     * The play that sent this visitor onto the site within the window before the moment given — now, unless a
     * vote that waited says when it was cast: theirs, or one of their browsers' before they signed in.
     *
     * @param  array<int, string>  $browsers
     */
    private function sender(User $user, array $browsers, ?CarbonImmutable $at = null): ?GameAttempt
    {
        $at ??= CarbonImmutable::now();

        return GameAttempt::query()
            ->whereIn('onward_kind', [GameOnwardKind::Post, GameOnwardKind::Feed])
            ->where('onward_at', '>=', $at->subMinutes(self::WINDOW_MINUTES))
            ->where('onward_at', '<=', $at)
            ->where(fn ($query) => $query
                ->where('user_id', $user->id)
                ->when($browsers !== [], fn ($query) => $query->orWhere(fn ($guest) => $guest->whereIn('visitor_hash', array_values($browsers))->whereNull('user_id'))))
            ->orderByDesc('onward_at')
            ->first();
    }

    /**
     * The posts voted on since the play sent this person to the feed, up to the moment given: a vote's own
     * moment, as a member's vote was counted when it was cast. A vote that waited is dated when it was cast.
     */
    private function feedVotes(User $user, GameAttempt $attempt, CarbonImmutable $at): int
    {
        return $attempt->onward_at === null ? 0 : PostVote::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>=', $attempt->onward_at)
            ->where('created_at', '<=', $at)
            ->count();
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

    /** Whether a step of the play's version that sends to a post asks the rating group of this id. */
    private function asks(GameAttempt $attempt, int $groupId): bool
    {
        $key = RatingGroup::query()->whereKey($groupId)->value('key');

        return $key !== null && $this->askedGroup($attempt, (string) $key) === $groupId;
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
}
