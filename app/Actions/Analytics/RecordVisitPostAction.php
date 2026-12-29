<?php

namespace App\Actions\Analytics;

use App\Enums\UserActivity;
use App\Models\TrafficSetting;
use App\Models\TrafficVisit;
use App\Models\TrafficVisitPost;
use App\Queries\Posts\PublishedPostDetailsQuery;
use App\Queries\Traffic\VisitorVisitQuery;
use App\Support\Traffic\Capture\BotSignals;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * A post a browser opened or shared, on the visit it belongs to: the paid
 * click holding the browser, else the visit it was seen on last within
 * `analytics.session_minutes` (VisitorVisitQuery::current()). With no such
 * visit, while visits aren't recorded, or for a crawler's visit, nothing is
 * written; a visit to the rest of the site it goes on is seen again, so its
 * session lasts while the visitor reads without loading a page, and so does
 * the visitor's stay kept beside a paid click (RecordHeldBrowserStayAction).
 * A post is opened through its own page (OpenTrafficVisitAction, from the
 * arrival token), the feed's detail column and the overlays (CountsPostViews);
 * shared through a provider's redirect (SharePostController) or the page's
 * script (`post_shared`).
 *
 * The visit's row of the post (`traffic_visit_posts`) is made once,
 * whichever request makes it first, on every engine: an insert that skips a
 * row already there, then a change of that row alone — each view adds one,
 * the first share sets `shared_at` and later ones leave it, a vote or a
 * comment sets its flag (RecordUserActivityAction). The row begins
 * (`first_at`) when it is made, and again at the first view of a row a
 * vote, comment or share made: the moment the post was first opened, which
 * decides the post a session opened first (AnalyticsContentQuery).
 *
 * A row opened or shared is of a visit Analytics keeps the posts of
 * (AnalyticsVisitRow): its day is marked to be read again once the row is
 * written (MarkAnalyticsDayAction) — the visit can be a paid click days old.
 * A vote or a comment is marked by the activity it comes with
 * (RecordUserActivityAction). A post first opened on a visit can be the first
 * its session opened, which each visit of the session credited with an
 * account keeps (AnalyticsVisitRow::sessionPost()): their days are marked too.
 */
final class RecordVisitPostAction
{
    /** The most a count of the row or of the visit goes to: what a small integer holds on every engine. */
    public const int MOST = 32767;

    public function __construct(
        private readonly VisitorVisitQuery $visits,
        private readonly PublishedPostDetailsQuery $posts,
        private readonly MarkAnalyticsDayAction $analytics,
        private readonly RecordHeldBrowserStayAction $stays,
    ) {}

    /** The browser opened the post, which its own page would show. */
    public function viewed(string $browserHash, int $postId, CarbonImmutable $now): void
    {
        $visit = $this->visitFor($browserHash, $now);

        if ($visit !== null && $this->posts->isPublished($postId)) {
            $this->view((int) $visit->id, $postId, $now);
            $this->analytics->handle($visit->network_day, $now);
        }
    }

    /**
     * The browser opened the post's own page, whose run was credited to the
     * given visit — the visit is the browser's and its page was drawn, so
     * the post was published.
     */
    public function viewedOn(int $visitId, int $postId, CarbonImmutable $now): void
    {
        $visit = TrafficVisit::query()->whereKey($visitId)->toBase()->first(['bot_flags', 'network_day']);

        if ($visit !== null && ! BotSignals::isCrawler((int) $visit->bot_flags)) {
            $this->view($visitId, $postId, $now);
            $this->analytics->handle((string) $visit->network_day, $now);
        }
    }

    /** The browser shared the post, which its own page would show; a second share on the visit changes nothing. */
    public function shared(string $browserHash, int $postId, CarbonImmutable $now): void
    {
        $visit = $this->visitFor($browserHash, $now);

        if ($visit === null) {
            return;
        }

        $this->row((int) $visit->id, $postId, $now);
        $this->rowOf((int) $visit->id, $postId)->whereNull('shared_at')->update(['shared_at' => $now]);
        $this->analytics->handle($visit->network_day, $now);
    }

    /** A member voted on the post or commented on it on the given visit: the flag of its row. */
    public function actedOn(int $visitId, int $postId, UserActivity $activity, CarbonImmutable $now): void
    {
        $flag = $activity->postFlag();

        if ($flag === null) {
            return;
        }

        $this->row($visitId, $postId, $now);
        $this->rowOf($visitId, $postId)->where($flag, false)->update([$flag => true]);
    }

    /**
     * A vote on the post, or an answer to one of its rating questions, that
     * waits for an account was cast on the given visit: the moment of the
     * first of each. The waiting vote itself goes once it counts, or once its
     * days are over (docs/architecture/guest-votes.md).
     */
    public function waitedOn(int $visitId, int $postId, bool $rating, CarbonImmutable $now): void
    {
        $column = $rating ? 'waiting_rating_at' : 'waiting_vote_at';

        $this->row($visitId, $postId, $now);
        $this->rowOf($visitId, $postId)->whereNull($column)->update([$column => $now->utc()]);
    }

    /**
     * The visit what the browser does now belongs to, while visits are
     * recorded and it is no crawler's; null when there is none.
     */
    public function visitFor(string $browserHash, CarbonImmutable $now): ?TrafficVisit
    {
        if (! TrafficSetting::captureFlags()['capture']) {
            return null;
        }

        $visit = $this->visits->current($browserHash, $now, $now->subMinutes((int) config('analytics.session_minutes')));

        if ($visit === null || BotSignals::isCrawler($visit->bot_flags)) {
            return null;
        }

        // What the browser does on a page of the rest of the site keeps that visit seen, so its session goes on while
        // the visitor reads without loading another page. A visit the tracker counts — a paid click settling, a game
        // visit a later arrival may come back to — is seen only as it always was.
        if (! $visit->isTracked()) {
            TrafficVisit::query()->whereKey($visit->id)->where('last_seen_at', '<', $now)->update(['last_seen_at' => $now]);
        }

        // Of the paid click holding the browser, that is kept beside it.
        $this->stays->handle($visit, $now);

        return $visit;
    }

    /**
     * One view more of the visit's row of the post: the first begins the row
     * then, the row of a post voted on, commented on or shared before it was
     * opened too. Of two first views at once, the one that finds the row
     * opened already adds one instead. A first view marks the days of the
     * session's visits credited with an account.
     */
    private function view(int $visitId, int $postId, CarbonImmutable $now): void
    {
        $this->row($visitId, $postId, $now);
        $opened = $this->rowOf($visitId, $postId)->where('views', 0)->update(['views' => 1, 'first_at' => $now->utc()]);

        if ($opened === 0) {
            $this->rowOf($visitId, $postId)->where('views', '>', 0)->where('views', '<', self::MOST)->increment('views');

            return;
        }

        // The visits of the session credited with an account keep the post it opened first, now perhaps this one.
        foreach (TrafficVisit::query()
            ->where('entry_visit_id', TrafficVisit::query()->whereKey($visitId)->select('entry_visit_id'))
            ->whereNotNull('account_at')
            ->distinct()
            ->pluck('network_day') as $day) {
            $this->analytics->handle((string) $day, $now);
        }
    }

    /** The visit's row of the post, made with nothing counted yet unless a request made it first. */
    private function row(int $visitId, int $postId, CarbonImmutable $now): void
    {
        TrafficVisitPost::query()->insertOrIgnore([[
            'visit_id' => $visitId,
            'post_id' => $postId,
            'views' => 0,
            'shared_at' => null,
            'voted' => false,
            'commented' => false,
            'first_at' => $now->utc(),
        ]]);
    }

    /** @return Builder<TrafficVisitPost> */
    private function rowOf(int $visitId, int $postId): Builder
    {
        return TrafficVisitPost::query()->where('visit_id', $visitId)->where('post_id', $postId);
    }
}
