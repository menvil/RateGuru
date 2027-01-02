<?php

namespace App\Actions\Users;

use App\Actions\Analytics\ForgetMemberMomentsAction;
use App\Actions\Analytics\MarkAnalyticsDayAction;
use App\Actions\Analytics\MarkAnalyticsGameCellsAction;
use App\Actions\Analytics\MarkAnalyticsPeriodHourAction;
use App\Actions\Counters\RecalculatePostCountersAction;
use App\Actions\Engagement\ForgetAccountEngagementAction;
use App\Actions\Profile\AnonymizeUserAccountAction;
use App\Actions\Profile\ForgetAccountBrowsersAction;
use App\Actions\Ranking\RecalculatePostScoreAction;
use App\Actions\Rating\RefreshPostRatingTotalsAction;
use App\Enums\CommentStatus;
use App\Enums\GameEventType;
use App\Enums\UnconfirmedAccountPurgeOutcome;
use App\Enums\VoteType;
use App\Models\AccountAttribution;
use App\Models\AccountBrowser;
use App\Models\Comment;
use App\Models\CommentVote;
use App\Models\GameAnswer;
use App\Models\GameAssignment;
use App\Models\GameAttempt;
use App\Models\GameEmailCapture;
use App\Models\GameEvent;
use App\Models\Post;
use App\Models\PostVote;
use App\Models\PushSubscription;
use App\Models\RatingVote;
use App\Models\Report;
use App\Models\TrafficConversion;
use App\Models\TrafficVisit;
use App\Models\User;
use App\Models\UserActivityDay;
use App\Models\WaitingVote;
use App\Queries\Users\UnconfirmedAccountsQuery;
use App\Services\Comments\CommentPhysicalDeletionService;
use App\Services\Posts\PostGraphDeletionService;
use App\Support\Analytics\VisitSteps;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Removes an account that signed up with an email address and never
 * confirmed one, and everything it did (docs/architecture/user-lifecycle.md,
 * "Unconfirmed accounts"): its posts with all that hangs on them, its
 * comments, its votes, its reports, the games it played. What is left is the
 * tombstone account deletion leaves, through the same AnonymizeUserAccountAction.
 *
 * One of its comments that other people answered stays in the thread as
 * "[comment deleted]", without its text, so their replies keep their place.
 * Counts on what others wrote — votes, comments, reports, the hot score — are
 * counted again.
 *
 * The account is asked again on its locked row — locked with the accounts
 * it shares a browser with, in id order, as every deletion locks them — and
 * then the posts and comments it touched are locked in ascending id order
 * after it: the lock order every participation takes
 * (docs/architecture/user-lifecycle.md).
 * Each row another person owns is written once, so PostgreSQL never checks
 * its foreign keys out of that order.
 */
final class PurgeUnconfirmedAccountAction
{
    public function __construct(
        private readonly UnconfirmedAccountsQuery $accounts,
        private readonly PostGraphDeletionService $postGraph,
        private readonly CommentPhysicalDeletionService $commentDeletion,
        private readonly RecalculatePostCountersAction $postCounters,
        private readonly RecalculatePostScoreAction $postScore,
        private readonly AnonymizeUserAccountAction $anonymize,
        private readonly ForgetAccountBrowsersAction $forgetBrowsers,
        private readonly MarkAnalyticsDayAction $analytics,
        private readonly MarkAnalyticsPeriodHourAction $periodHours,
        private readonly MarkAnalyticsGameCellsAction $gameCells,
        private readonly RefreshPostRatingTotalsAction $ratingTotals,
    ) {}

    public function handle(int $userId, CarbonInterface $signedUpBefore, bool $dryRun = false): UnconfirmedAccountPurgeOutcome
    {
        return DB::transaction(function () use ($userId, $signedUpBefore, $dryRun): UnconfirmedAccountPurgeOutcome {
            // The accounts it shares a browser with are locked with it before
            // anything else, in the one order every deletion takes them
            // (AnonymizeUserAccountAction): locked after it, a deletion of
            // one of them running meanwhile would wait on this account while
            // this one waited on it.
            if (! $dryRun) {
                $this->forgetBrowsers->lockWithAccountsSharingItsBrowsers($userId);
            }

            $query = User::query()->whereKey($userId);
            $user = $dryRun ? $query->first() : $query->lockForUpdate()->first();

            if ($user === null) {
                return UnconfirmedAccountPurgeOutcome::AlreadyGone;
            }

            if (! $this->accounts->isUnconfirmed($user) || $user->created_at === null || $user->created_at->gt($signedUpBefore)) {
                return UnconfirmedAccountPurgeOutcome::NotEligible;
            }

            if ($dryRun) {
                return UnconfirmedAccountPurgeOutcome::WouldPurge;
            }

            $this->erase((int) $user->id);
            $this->anonymize->execute($user);

            return UnconfirmedAccountPurgeOutcome::Purged;
        });
    }

    private function erase(int $id): void
    {
        $posts = $this->lockTouchedPosts($id);
        // Read before its votes go: the posts whose counts it moved. One it
        // only answered a question on keeps its counts; only its answers'
        // stored totals are counted again.
        $moved = Post::withTrashed()
            ->where(fn (Builder $touched) => $this->whereTouched($touched, $id))
            ->pluck('id')
            ->map(fn (mixed $postId): int => (int) $postId)
            ->all();

        foreach ($posts->where('user_id', $id) as $post) {
            $this->postGraph->deleteGraph($post);
        }

        $others = $posts->reject(fn (Post $post): bool => (int) $post->user_id === $id);
        $answered = array_values(RatingVote::query()
            ->where('user_id', $id)
            ->distinct()
            ->pluck('post_id')
            ->map(fn (mixed $postId): int => (int) $postId)
            ->all());
        $comments = $this->lockTouchedComments($id);

        $this->eraseComments($id);

        CommentVote::query()->where('user_id', $id)->delete();
        PostVote::query()->where('user_id', $id)->delete();
        RatingVote::query()->where('user_id', $id)->delete();
        Report::query()->where('reporter_id', $id)->delete();
        Report::query()->where('target_type', User::class)->where('target_id', $id)->delete();

        foreach ($comments as $comment) {
            if ((int) $comment->user_id !== $id && Comment::withTrashed()->whereKey($comment->id)->exists()) {
                $this->countComment($comment);
            }
        }

        foreach ($others->whereIn('id', $moved) as $post) {
            $this->countPost($post);
        }

        $this->eraseGames($id);

        // What the account was credited to, the browsers it was known by and
        // the days it did something on the site: an account that was never
        // confirmed was never counted, nor its activation. The visit it signed
        // up on keeps its sign-up, as one that never confirmed. Its votes
        // that waited for the confirmation never counted either, and what it
        // gathered for Engagement goes with it.
        // The moments of what it did go between the two: found by the number its attribution keeps, and what its
        // visits recorded given to whoever they are without it.
        AccountBrowser::query()->where('user_id', $id)->delete();
        app(ForgetMemberMomentsAction::class)->erase($id);
        AccountAttribution::query()->where('user_id', $id)->delete();
        UserActivityDay::query()->where('user_id', $id)->delete();
        WaitingVote::query()->where('user_id', $id)->delete();
        // A device that subscribed keeps its permission as the browser it is: only its tie to the account goes.
        PushSubscription::query()->where('user_id', $id)->update(['user_id' => null]);
        app(ForgetAccountEngagementAction::class)->handle($id);

        // The answers on every post it answered counted again without its own, each post's row locked above
        // (docs/rating/configurable-voting.md, "Stored totals"). Last: writing a total holds a key-share lock
        // on its question and option until the purge commits, and a vote locks its question before it writes,
        // so every answer to those questions, on any post, waits for whatever the purge still has to do.
        $this->ratingTotals->forPosts($answered);
    }

    /**
     * The posts the account wrote, commented on, voted on, answered a
     * question on or reported, or whose comments it voted on or reported,
     * locked in ascending id: each in one pass, as a vote or an answer takes
     * its post's row before it writes.
     *
     * @return Collection<int, Post>
     */
    private function lockTouchedPosts(int $id): Collection
    {
        return Post::withTrashed()
            ->where(fn (Builder $posts) => $this->whereTouched($posts, $id)
                ->orWhereIn('id', RatingVote::query()->select('post_id')->where('user_id', $id)))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->toBase();
    }

    /**
     * The posts the account wrote, commented on, voted on or reported, or
     * whose comments it voted on or reported: those whose counts it moved.
     *
     * @param  Builder<Post>  $posts
     * @return Builder<Post>
     */
    private function whereTouched(Builder $posts, int $id): Builder
    {
        return $posts
            ->where('user_id', $id)
            ->orWhereIn('id', Comment::withTrashed()->select('post_id')->whereIn('id', $this->touchedComments($id)))
            ->orWhereIn('id', PostVote::query()->select('post_id')->where('user_id', $id))
            ->orWhereIn('id', Report::query()->select('target_id')->where('reporter_id', $id)->where('target_type', Post::class));
    }

    /**
     * The comments the account wrote, voted on or reported that are still
     * there once its posts are gone, locked in ascending id after the posts.
     *
     * @return Collection<int, Comment>
     */
    private function lockTouchedComments(int $id): Collection
    {
        $ids = $this->touchedComments($id)->pluck('id');

        return Comment::withTrashed()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->toBase();
    }

    /** @return Builder<Comment> */
    private function touchedComments(int $id)
    {
        return Comment::withTrashed()
            ->select('id')
            ->where(fn ($comments) => $comments
                ->where('user_id', $id)
                ->orWhereIn('id', CommentVote::query()->select('comment_id')->where('user_id', $id))
                ->orWhereIn('id', Report::query()->select('target_id')->where('reporter_id', $id)->where('target_type', Comment::class)));
    }

    /**
     * Its comments on other people's posts, leaves first: a reply, then a
     * comment nobody else answered. What remains was answered by others and
     * becomes the thread's "[comment deleted]" — removed, without its text,
     * its votes or its reports.
     */
    private function eraseComments(int $id): void
    {
        while (true) {
            $leaves = Comment::withTrashed()
                ->where('user_id', $id)
                ->whereNotIn('id', Comment::withTrashed()->whereNotNull('parent_id')->select('parent_id'))
                ->pluck('id');

            if ($leaves->isEmpty()) {
                break;
            }

            foreach ($leaves as $leafId) {
                // The physical deletion keeps open reports as evidence; the
                // comment and its author are going, so they go too.
                Report::query()->where('target_type', Comment::class)->where('target_id', $leafId)->delete();
                $this->commentDeletion->deleteLeaf(Comment::withTrashed()->findOrFail((int) $leafId));
            }
        }

        foreach (Comment::withTrashed()->where('user_id', $id)->get() as $anchor) {
            CommentVote::query()->where('comment_id', $anchor->id)->delete();
            Report::query()->where('target_type', Comment::class)->where('target_id', $anchor->id)->delete();

            $anchor->forceFill([
                'body' => '',
                'upvotes_count' => 0,
                'downvotes_count' => 0,
                'reports_count' => 0,
                'deleted_at' => $anchor->deleted_at ?? now(),
            ])->save();
        }
    }

    /** Another person's comment, counted again without the account's votes and reports. */
    private function countComment(Comment $comment): void
    {
        $votes = CommentVote::query()->where('comment_id', $comment->id);

        $comment->forceFill([
            'upvotes_count' => (clone $votes)->where('type', VoteType::Up->value)->count(),
            'downvotes_count' => (clone $votes)->where('type', VoteType::Down->value)->count(),
            'reports_count' => Report::query()->where('target_type', Comment::class)->where('target_id', $comment->id)->count(),
        ])->save();
    }

    /**
     * Another person's post, counted again — votes, comments, reports and
     * the hot score — in one update.
     */
    private function countPost(Post $post): void
    {
        $this->postCounters->fill($post);

        $post->forceFill([
            'comments_count' => Comment::query()->where('post_id', $post->id)->where('status', CommentStatus::Visible)->count(),
            'reports_count' => Report::query()->where('target_type', Post::class)->where('target_id', $post->id)->count(),
            // Its votes and comments count towards its language, worked out again in the background.
            'language_stale_at' => now(),
        ]);

        $this->postScore->saveWithCounts($post);
    }

    /**
     * The games it played: its attempts, their answers, emails and events,
     * and the versions it was assigned — each a part of its period's funnel,
     * which is told the hours of their assignments first, as it is of the
     * results it saw on a play that stays someone else's, and the days of the
     * visits they were played on marked for Analytics (MarkAnalyticsDayAction);
     * the days its attempts began on, its views were seen on and the attempts
     * its events were of began on told to the people of the games' days
     * (MarkAnalyticsGameCellsAction) — a guest's play it took on signing up
     * is a guest's in them, by the browser.
     * Its attribution, never confirmed, was never one of the funnel's accounts.
     */
    private function eraseGames(int $id): void
    {
        $assignments = GameAssignment::query()->where('user_id', $id)->pluck('id');
        $attempts = GameAttempt::query()
            ->where(fn ($attempt) => $attempt->where('user_id', $id)->orWhereIn('assignment_id', $assignments))
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');
        // Its events go by the account too: a result it saw on a guest's play it went on with, never taken, is that play's.
        $seen = GameEvent::query()->where('user_id', $id)->where('type', GameEventType::ResultViewed->value)->whereNotNull('attempt_id')->select('attempt_id');

        $this->periodHours->ofAssignments(GameAssignment::query()
            ->whereIn('id', $assignments)
            ->orWhereIn('id', GameAttempt::query()->whereIn('id', $attempts)->select('assignment_id'))
            ->orWhereIn('id', GameAttempt::query()->whereIn('id', $seen)->select('assignment_id')));

        $events = GameEvent::query()
            ->where(fn ($event) => $event
                ->where('user_id', $id)
                ->orWhereIn('attempt_id', $attempts)
                ->orWhereIn('assignment_id', $assignments));
        $this->gameCells->removing(GameAttempt::query()->whereIn('id', $attempts)->toBase()->pluck('started_at'));
        $this->gameCells->removingEvents($events);
        // The days of the visits these attempts were started on, or whose attempts' events go: Analytics counts the
        // attempts and the shares on each visit's row, and each step of a play as a moment, and reads those days again
        // once they are gone.
        $days = TrafficVisit::query()
            ->whereIn('id', GameAttempt::query()
                ->whereNotNull('traffic_visit_id')
                ->where(fn ($attempt) => $attempt
                    ->whereIn('id', $attempts)
                    ->orWhereIn('id', (clone $events)->whereIn('type', VisitSteps::playEvents())->select('attempt_id')))
                ->select('traffic_visit_id'))
            ->distinct()
            ->pluck('network_day');

        $events->delete();
        GameAnswer::query()->whereIn('attempt_id', $attempts)->delete();
        GameEmailCapture::query()->whereIn('attempt_id', $attempts)->delete();
        // What the tracker recorded of these attempts stays, without them: a
        // paid click's conversions are what was sent to its network, and an
        // attribution of another account names an attempt only as a pointer —
        // the game copied from it goes with it, as Retention read it.
        TrafficConversion::query()->whereIn('attempt_id', $attempts)->update(['attempt_id' => null]);
        AccountAttribution::query()->whereIn('credited_attempt_id', $attempts)->update(['credited_attempt_id' => null, 'credited_game_id' => null]);
        GameAttempt::query()->whereIn('id', $attempts)->delete();
        GameAssignment::query()->whereIn('id', $assignments)->delete();

        foreach ($days as $day) {
            $this->analytics->handle((string) $day);
        }
    }
}
