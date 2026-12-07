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

    /**
     * The votes that waited for an account, counted now that it may vote
     * (CountWaitingVotesAction): each credited as a member's would have been
     * when it was cast, to the play that sent this person on within the 30
     * minutes before — now that an account stands behind it. When it was cast
     * is its `updated_at`: a vote taken over by an account waits from then on
     * (`created_at`), but was not cast then.
     *
     * @param  list<WaitingVote>  $counted  the votes and answers that became the account's, the latest of each
     */
    public function waitingVotesCounted(User $user, array $counted): void
    {
        foreach ($counted as $vote) {
            $castAt = $vote->updated_at === null ? null : CarbonImmutable::instance($vote->updated_at);
            $attempt = $castAt === null ? null : $this->sender($user, $vote->browser_hash, $castAt);

            if ($attempt === null) {
                continue;
            }

            DB::transaction(function () use ($user, $vote, $attempt, $counted): void {
                $locked = GameAttempt::query()->whereKey($attempt->id)->lockForUpdate()->first();

                if ($locked === null) {
                    return;
                }

                $visitor = $this->visitorOf($locked, $user);
                $sentHere = $locked->onward_kind === GameOnwardKind::Post && (int) $locked->onward_post_id === (int) $vote->post_id;

                if ($vote->isPostVote()) {
                    if ($sentHere) {
                        $this->credit($locked, $visitor, GameEventType::PostVoted, GameMilestone::PostVoted);
                    }

                    if ($locked->onward_kind === GameOnwardKind::Feed && $this->feedVotes($user, $locked, $counted) >= self::FEED_VOTES) {
                        $this->credit($locked, $visitor, GameEventType::FeedVoted, GameMilestone::FeedVoted);
                    }

                    return;
                }

                if ($sentHere && $vote->rating_group_id !== null && $this->asks($locked, (int) $vote->rating_group_id)) {
                    $this->credit($locked, $visitor, GameEventType::PostRated, GameMilestone::PostRated);
                }
            });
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

    /**
     * The play that sent this visitor onto the site within the window before the moment given — now, unless a
     * vote that waited says when it was cast: theirs, or their browser's before they signed in.
     */
    private function sender(User $user, ?string $browserHash, ?CarbonImmutable $at = null): ?GameAttempt
    {
        $at ??= CarbonImmutable::now();

        return GameAttempt::query()
            ->whereIn('onward_kind', [GameOnwardKind::Post, GameOnwardKind::Feed])
            ->where('onward_at', '>=', $at->subMinutes(self::WINDOW_MINUTES))
            ->where('onward_at', '<=', $at)
            ->where(fn ($query) => $query
                ->where('user_id', $user->id)
                ->when($browserHash !== null && $browserHash !== '', fn ($query) => $query->orWhere(fn ($guest) => $guest->where('visitor_hash', $browserHash)->whereNull('user_id'))))
            ->orderByDesc('onward_at')
            ->first();
    }

    /**
     * The posts voted on within the window after the play sent this person to the feed: as a member, and among
     * the votes that waited, by when each was cast — the post vote one became a moment ago was not cast then.
     *
     * @param  list<WaitingVote>  $counted
     */
    private function feedVotes(User $user, GameAttempt $attempt, array $counted): int
    {
        $from = $attempt->onward_at;

        if ($from === null) {
            return 0;
        }

        $until = $from->addMinutes(self::WINDOW_MINUTES);
        $waited = array_values(array_filter($counted, fn (WaitingVote $vote): bool => $vote->isPostVote()));
        $posts = PostVote::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<=', $until)
            ->whereNotIn('post_id', array_map(fn (WaitingVote $vote): int => (int) $vote->post_id, $waited))
            ->pluck('post_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        foreach ($waited as $vote) {
            if ($vote->updated_at !== null && $vote->updated_at->betweenIncluded($from, $until)) {
                $posts[] = (int) $vote->post_id;
            }
        }

        return count(array_unique($posts));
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
