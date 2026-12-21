<?php

namespace App\Support\Engagement;

use App\Actions\Engagement\EvaluateEngagementAction;
use App\Actions\Engagement\RecordEngagementFactAction;
use App\Enums\EngagementFilter;
use App\Enums\EngagementSignal;
use App\Enums\GameAnswerOutcome;
use App\Enums\GameRoundMode;
use App\Enums\ReportStatus;
use App\Enums\SocialProvider;
use App\Enums\UserRole;
use App\Jobs\Engagement\EvaluateEngagementJob;
use App\Models\Comment;
use App\Models\EngagementFact;
use App\Models\GameAttempt;
use App\Models\GameVersionPost;
use App\Models\Post;
use App\Models\Report;
use App\Models\User;
use App\Support\Games\Play\GameVisitor;
use App\Support\Games\Scoring\GameResult;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What the site's own actions record for Engagement (docs/architecture/engagement.md,
 * "What the site records"): one method for each thing a member does, naming
 * the facts it gives — the member's own, the author's whose post or comment
 * it was about, and the member's active day — so a screen or an action calls
 * one line and the shape of every fact lives here.
 *
 * Every fact is written once what the member did commits, and never in their
 * way (RecordEngagementFactAction::record()). A Persona or a member of staff
 * has none; nor does anybody else get one for what a Persona or staff did —
 * an author is recognised for what members do with their posts.
 */
final class SiteFacts
{
    /** The days away a return is filtered by: it counts as the longest it reached. */
    public const array AWAY_DAYS = [14, 30, 60];

    public function __construct(private readonly RecordEngagementFactAction $facts) {}

    /** A new account: signed up, and, for one made with Google or Facebook, confirmed and linked at once. */
    public function signedUp(User $user, CarbonImmutable $at): void
    {
        $this->quietly(function () use ($user, $at): void {
            $this->facts->record($user, EngagementSignal::AccountRegistered, EngagementSubject::once(), $at);

            if ($user->hasVerifiedEmail()) {
                $this->emailConfirmed($user, $at);
            }

            foreach ($user->socialAccounts()->pluck('provider') as $provider) {
                $provider = $provider instanceof SocialProvider ? $provider : SocialProvider::tryFrom((string) $provider);

                if ($provider !== null) {
                    $this->socialLinked($user, $provider, $at);
                }
            }
        });
    }

    /** The account's address confirmed: once, whichever address and however many times it is confirmed again. */
    public function emailConfirmed(User $user, CarbonImmutable $at): void
    {
        $this->quietly(function () use ($user, $at): void {
            $this->facts->record($user, EngagementSignal::AccountEmailConfirmed, EngagementSubject::once(), $at);
        });
    }

    /** A Google or Facebook account linked: once a provider. */
    public function socialLinked(User $user, SocialProvider $provider, CarbonImmutable $at): void
    {
        $this->quietly(function () use ($user, $provider, $at): void {
            $this->facts->record($user, EngagementSignal::AccountSocialLinked, EngagementSubject::of('provider', $provider->value), $at);
        });
    }

    /** A new vote on someone else's post: the voter's, and the author's for the vote on their post. */
    public function votedOnPost(User $voter, Post $post, CarbonImmutable $at): void
    {
        $this->quietly(function () use ($voter, $post, $at): void {
            $filters = $this->category($post);

            $this->facts->record($voter, EngagementSignal::VoteCast, EngagementSubject::post((int) $post->id), $at, null, $filters);
            $this->recognise($voter, $post->user, EngagementSignal::MyPostVoted, EngagementSubject::of('post', (int) $post->id, 'user', (int) $voter->id), $at, $filters);
            $this->activeDay($voter, $at);
        });
    }

    /** A first answer to a rating question on a post: once a question, however often it is changed. */
    public function answeredRating(User $voter, Post $post, int $groupId, CarbonImmutable $at): void
    {
        $this->quietly(function () use ($voter, $post, $groupId, $at): void {
            $this->facts->record($voter, EngagementSignal::RatingAnswered, EngagementSubject::of('post', (int) $post->id, 'question', $groupId), $at, null, $this->category($post));
            $this->activeDay($voter, $at);
        });
    }

    /**
     * A comment or a reply. A reply to someone else's comment is a fact of its own, once a comment replied to, and
     * recognises that comment's author, once a replier: a back-and-forth between two members counts once each way.
     * A comment kept through moderation is counted later, once it has stayed up.
     */
    public function commented(User $author, Comment $comment, CarbonImmutable $at): void
    {
        $this->quietly(function () use ($author, $comment, $at): void {
            $this->facts->record($author, EngagementSignal::CommentPosted, EngagementSubject::comment((int) $comment->id), $at);

            $parent = $comment->parent_id === null ? null : $comment->parent;

            if ($parent !== null && (int) $parent->user_id !== (int) $author->id) {
                $this->facts->record($author, EngagementSignal::CommentReplied, EngagementSubject::comment((int) $parent->id), $at);
                $this->recognise($author, $parent->user, EngagementSignal::MyCommentReplied, EngagementSubject::of('comment', (int) $parent->id, 'user', (int) $author->id), $at);
            }

            $this->activeDay($author, $at);
        });
    }

    /** A new upvote on someone else's comment, for its author: once a voter, however often it is turned. */
    public function upvotedComment(User $voter, Comment $comment, CarbonImmutable $at): void
    {
        $this->quietly(function () use ($voter, $comment, $at): void {
            $this->recognise($voter, $comment->user, EngagementSignal::MyCommentUpvoted, EngagementSubject::of('comment', (int) $comment->id, 'user', (int) $voter->id), $at);
        });
    }

    /** A post made, whatever becomes of it: sent, and the author's active day. */
    public function posted(User $author, Post $post, CarbonImmutable $at): void
    {
        $this->quietly(function () use ($author, $post, $at): void {
            $this->facts->record($author, EngagementSignal::PostSubmitted, EngagementSubject::post((int) $post->id), $at, null, $this->category($post));

            $this->activeDay($author, $at);
        });
    }

    /** A post gone live for the first time — at once, approved by a moderator, or its video ready. */
    public function postPublished(Post $post, CarbonImmutable $at): void
    {
        $this->quietly(function () use ($post, $at): void {
            $author = $post->user;

            if ($author instanceof User) {
                $this->facts->record($author, EngagementSignal::PostPublished, EngagementSubject::post((int) $post->id), $at, null, $this->category($post));
            }
        });
    }

    /** A post saved: once a post, however often it is unsaved and saved again. */
    public function savedPost(User $user, Post $post, CarbonImmutable $at): void
    {
        $this->quietly(function () use ($user, $post, $at): void {
            $this->facts->record($user, EngagementSignal::PostSaved, EngagementSubject::post((int) $post->id), $at);
        });
    }

    /** A member followed: the follower's, and a new follower for the author. */
    public function followed(User $follower, User $author, CarbonImmutable $at): void
    {
        $this->quietly(function () use ($follower, $author, $at): void {
            $this->facts->record($follower, EngagementSignal::AuthorFollowed, EngagementSubject::user((int) $author->id), $at);
            $this->recognise($follower, $author, EngagementSignal::FollowerGained, EngagementSubject::user((int) $follower->id), $at);
        });
    }

    /**
     * A report a moderator agreed with, for the member who sent it: once a report, again only once reopened. Bound to
     * the decision it is for — the report's resolution as it was given — so one reopened and resolved again before
     * this runs is recorded by its own decision, never this earlier one.
     */
    public function reportUpheld(Report $report, CarbonImmutable $at): void
    {
        $resolvedAt = $report->resolved_at?->toImmutable();

        $this->quietly(function () use ($report, $at, $resolvedAt): void {
            DB::transaction(function () use ($report, $at, $resolvedAt): void {
                // The reporter, then the report as it is now, held while its fact is written (User -> Report, as the
                // moderators' own actions lock): a reopening committed meanwhile is seen, and one under way waits for
                // the fact and then takes it back.
                $reporter = User::query()->whereKey($report->reporter_id)->sharedLock()->first();
                $current = Report::query()->whereKey($report->id)->lockForUpdate()->first();

                if ($reporter instanceof User && $current?->status === ReportStatus::Resolved && $resolvedAt !== null
                    && $current->resolved_at?->equalTo($resolvedAt) === true) {
                    $this->facts->forMember($reporter, EngagementSignal::ReportUpheld, EngagementSubject::of('report', (int) $current->id), $at);
                }
            });
        });
    }

    /**
     * A report reopened by a moderator: the decision is taken back, and its fact with it — a correction, unlike a
     * member undoing what they did, which keeps its fact. Inside the reopening's own transaction.
     */
    public function reportReopened(Report $report): void
    {
        $deleted = EngagementFact::query()
            ->where('signal', EngagementSignal::ReportUpheld->value)
            ->where('subject', EngagementSubject::of('report', (int) $report->id)->key)
            ->delete();

        // Its XP went with it: the reporter's total is counted again once the reopening commits — at once where the
        // queue cannot be reached, the failure reported, never the reopening's.
        if ($deleted > 0) {
            $reporter = (int) $report->reporter_id;

            DB::afterCommit(function () use ($reporter): void {
                try {
                    EvaluateEngagementJob::dispatch($reporter);
                } catch (Throwable $exception) {
                    report($exception);
                    $this->quietly(fn () => app(EvaluateEngagementAction::class)->settle($reporter));
                }
            });
        }
    }

    /**
     * An account the owner of its address has just taken back, its creator's facts gone: from now on it is the
     * owner's, signed up as far as Engagement counts.
     */
    public function accountTakenBack(User $user, CarbonImmutable $at): void
    {
        $this->quietly(function () use ($user, $at): void {
            $this->facts->record($user, EngagementSignal::AccountRegistered, EngagementSubject::once(), $at);
            // The creator's XP went with their facts: the total is counted again.
            EvaluateEngagementJob::dispatch((int) $user->id);
        });
    }

    /** The member's day counted as active: once a day of their own, the day worked out as the fact is written. */
    public function activeDay(User $user, CarbonImmutable $at): void
    {
        $this->quietly(function () use ($user, $at): void {
            $this->facts->record($user, EngagementSignal::DayActive, EngagementSubject::theDay(), $at);
        });
    }

    /** A profile saved: once it has an avatar, a display name and a few words about the member, completed — once. */
    public function profileSaved(User $user, CarbonImmutable $at): void
    {
        $this->quietly(function () use ($user, $at): void {
            if ($user->avatar_asset_id !== null && $user->avatarAsset()->exists() && filled($user->display_name) && filled($user->bio)) {
                $this->facts->record($user, EngagementSignal::AccountProfileCompleted, EngagementSubject::once(), $at);
            }
        });
    }

    /**
     * A member back after days away, as their new visit starts: once a visit, with how long they were gone — the
     * longest of 14, 30 and 60 days it reached — to filter by.
     */
    public function cameBack(User $user, CarbonImmutable $lastSeen, CarbonImmutable $at): void
    {
        $this->quietly(function () use ($user, $lastSeen, $at): void {
            $away = (int) floor($lastSeen->diffInDays($at, true));
            $reached = collect(self::AWAY_DAYS)->filter(fn (int $days): bool => $away >= $days)->last();

            if ($reached !== null) {
                $this->facts->record($user, EngagementSignal::AccountReturned, EngagementSubject::of('visit', $at->getTimestamp()), $at, $away, [EngagementFilter::DaysAway->value => (string) $reached]);
            }
        });
    }

    /** A top-level comment that stayed up through moderation for 48 hours, for its author: once a comment. */
    /**
     * A comment kept, for its author: written at once, outside any transaction — the scheduled scan's.
     *
     * @return bool whether its fact is there now — written, there already, or not one to write; false where it could
     *              not be written, so the scan does not move past it
     */
    public function commentKept(Comment $comment, CarbonImmutable $at): bool
    {
        $author = $comment->user;
        $post = $comment->post;

        if (! $author instanceof User || ! $post instanceof Post) {
            return true;
        }

        try {
            $this->facts->forMember($author, EngagementSignal::CommentKept, EngagementSubject::comment((int) $comment->id), $at, null, $this->category($post));

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /** A post on the first page of Hot for the first time, for its author: once a post. */
    public function postWentHot(Post $post, CarbonImmutable $at): void
    {
        $this->quietly(function () use ($post, $at): void {
            $author = $post->user;

            if ($author instanceof User) {
                $this->facts->record($author, EngagementSignal::MyPostHot, EngagementSubject::post((int) $post->id), $at, null, $this->category($post));
            }
        });
    }

    /**
     * The pictures of members' posts a published game version uses, for each post's author: once a post and game,
     * however many versions use it.
     */
    public function picturesInGame(int $gameId, int $versionId, CarbonImmutable $at): void
    {
        $this->quietly(function () use ($gameId, $versionId, $at): void {
            $postIds = GameVersionPost::query()->where('version_id', $versionId)->pluck('post_id')->map(fn (mixed $id): int => (int) $id)->all();

            foreach (array_chunk($postIds, 200) as $chunk) {
                foreach (Post::query()->whereKey($chunk)->with('user')->get() as $post) {
                    if ($post->user instanceof User) {
                        $this->facts->record($post->user, EngagementSignal::MyPostInGame, EngagementSubject::of('post', (int) $post->id, 'game', $gameId), $at, null, [EngagementFilter::Game->value => (string) $gameId]);
                    }
                }
            }
        });
    }

    /** A year since signing up, every year: the year it is to filter by and to count. */
    public function anniversary(User $user, int $years, CarbonImmutable $at): void
    {
        $this->quietly(function () use ($user, $years, $at): void {
            $this->facts->record($user, EngagementSignal::AccountAnniversary, EngagementSubject::of('year', $years), $at, $years);
        });
    }

    /**
     * A page of the site opened by a signed-in member: once a day of their own. Outside any transaction, at once.
     *
     * @return bool whether the day's fact is there now — written, or there already; false for an account whose facts
     *              are not kept — a Persona, staff, a deleted one — and where it could not be written
     */
    public function siteOpened(User $user, CarbonImmutable $at): bool
    {
        // An account that is not a member's keeps no fact: its day is never recorded, so its visits are looked at
        // again — as a member's, once it becomes one.
        if ($user->role !== UserRole::User || $user->anonymized_at !== null) {
            return false;
        }

        try {
            $this->facts->forMember($user, EngagementSignal::SiteOpened, EngagementSubject::theDay(), $at);

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /** A game started, by a member — their day active too — or by a guest's browser. */
    public function gameStarted(GameVisitor $visitor, GameAttempt $attempt, CarbonImmutable $at): void
    {
        $this->quietly(function () use ($visitor, $attempt, $at): void {
            $member = $this->member($visitor);
            $this->player($visitor, $member, EngagementSignal::GameStarted, EngagementSubject::of('attempt', (int) $attempt->id), $at, null, $this->game($attempt));

            if ($member !== null) {
                $this->facts->record($member, EngagementSignal::DayActive, EngagementSubject::theDay(), $at);
            }
        });
    }

    /**
     * A round answered: what kind of round — a right answer or the crowd's pick — and, when it scored, whether it
     * came out right. Against the crowd is a crowd round that came out wrong.
     */
    public function roundAnswered(GameVisitor $visitor, GameAttempt $attempt, int $roundIndex, GameRoundMode $mode, GameAnswerOutcome $outcome, CarbonImmutable $at): void
    {
        $this->quietly(function () use ($visitor, $attempt, $roundIndex, $mode, $outcome, $at): void {
            $filters = [...$this->game($attempt), EngagementFilter::RoundType->value => $mode->value];

            if ($outcome !== GameAnswerOutcome::Neutral) {
                $filters[EngagementFilter::Outcome->value] = $outcome === GameAnswerOutcome::Correct ? 'right' : 'wrong';
            }

            $this->player($visitor, $this->member($visitor), EngagementSignal::RoundAnswered, EngagementSubject::of('attempt', (int) $attempt->id, 'round', $roundIndex), $at, null, $filters);
        });
    }

    /**
     * A game played through to its result: completed, carrying the score as a share of the best possible — 0 to
     * 100, whatever the game counts — its points, and perfect when every scored round came out right.
     */
    public function gameCompleted(GameVisitor $visitor, GameAttempt $attempt, GameResult $result, CarbonImmutable $at): void
    {
        $this->quietly(function () use ($visitor, $attempt, $result, $at): void {
            $member = $this->member($visitor);
            $subject = EngagementSubject::of('attempt', (int) $attempt->id);
            $game = $this->game($attempt);

            $this->player($visitor, $member, EngagementSignal::GameCompleted, $subject, $at, self::share($result->score, $result->maxScore), $game);
            $this->player($visitor, $member, EngagementSignal::GamePoints, $subject, $at, $result->score, $game);

            if ($result->scored > 0 && $result->matches === $result->scored) {
                $this->player($visitor, $member, EngagementSignal::GamePerfect, $subject, $at, $result->score, $game);
            }
        });
    }

    /**
     * The player's own finished game shared: once a play. Someone sharing a result they opened from another player's
     * link shares that player's game, not a game of theirs, and gets nothing for it.
     */
    public function resultShared(GameVisitor $visitor, GameAttempt $attempt, CarbonImmutable $at): void
    {
        $this->quietly(function () use ($visitor, $attempt, $at): void {
            // A member's own, or one played in this browser that no account has taken yet — a guest's, or theirs from
            // before they signed in, which a sign-in does not take once a day has passed.
            $browser = $visitor->visitorHash ?? $visitor->browserHash;
            $theirs = ($visitor->userId !== null && (int) $attempt->user_id === $visitor->userId)
                || ($attempt->user_id === null && $browser !== null && $attempt->visitor_hash === $browser);

            if ($theirs) {
                $this->player($visitor, $this->member($visitor), EngagementSignal::GameResultShared, EngagementSubject::of('attempt', (int) $attempt->id), $at, null, $this->game($attempt));
            }
        });
    }

    /** A duel fought to its end: won or lost, and the game's ladder completed with its last win. */
    public function duelFinished(GameVisitor $visitor, GameAttempt $attempt, int $duelId, bool $won, bool $ladderCompleted, CarbonImmutable $at): void
    {
        $this->quietly(function () use ($visitor, $attempt, $duelId, $won, $ladderCompleted, $at): void {
            $member = $this->member($visitor);
            $game = $this->game($attempt);

            $this->player($visitor, $member, $won ? EngagementSignal::DuelWon : EngagementSignal::DuelLost, EngagementSubject::of('duel', $duelId), $at, null, $game);

            if ($ladderCompleted) {
                $this->player($visitor, $member, EngagementSignal::DuelLadderCompleted, EngagementSubject::of('attempt', (int) $attempt->id), $at, null, $game);
            }
        });
    }

    /** A score as a share of the best possible, 0 to 100: what every game's result is measured by. */
    public static function share(int $score, int $maxScore): int
    {
        return $maxScore > 0 ? (int) max(0, min(100, round($score * 100 / $maxScore))) : 0;
    }

    /** The member who plays, read once for all the facts of one moment; none for a guest. */
    private function member(GameVisitor $visitor): ?User
    {
        return $visitor->userId === null ? null : User::query()->find($visitor->userId);
    }

    /**
     * A fact of whoever plays: a member's, or, for a guest, their browser's until an account takes it.
     *
     * @param  array<string, string>  $filters
     */
    private function player(GameVisitor $visitor, ?User $member, EngagementSignal $signal, EngagementSubject $subject, CarbonImmutable $at, ?int $value, array $filters): void
    {
        if ($member !== null) {
            $this->facts->record($member, $signal, $subject, $at, $value, $filters);
        } elseif ($visitor->userId === null && $visitor->visitorHash !== null) {
            $this->facts->recordForGuest($visitor->visitorHash, $signal, $subject, $at, $value, $filters);
        }
    }

    /** @return array<string, string> */
    private function game(GameAttempt $attempt): array
    {
        return [EngagementFilter::Game->value => (string) $attempt->game_id];
    }

    /**
     * A fact for the author of what a member did: never for what a Persona or staff did, never for their own.
     *
     * @param  array<string, string>  $filters
     */
    private function recognise(User $actor, ?User $author, EngagementSignal $signal, EngagementSubject $subject, CarbonImmutable $at, array $filters = []): void
    {
        if ($author === null || $actor->role !== UserRole::User || (int) $author->id === (int) $actor->id) {
            return;
        }

        $this->facts->record($author, $signal, $subject, $at, null, $filters);
    }

    /**
     * What a fact needs from the site — a post's author, a comment's parent, the member playing — read once what the
     * member did commits, outside its transaction, and never in the way: a read that fails there cannot spoil the
     * transaction, nor anything the member did.
     */
    private function quietly(Closure $record): void
    {
        DB::afterCommit(function () use ($record): void {
            try {
                $record();
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    /** @return array<string, string> */
    private function category(Post $post): array
    {
        return $post->category_id === null ? [] : [EngagementFilter::Category->value => (string) $post->category_id];
    }
}
