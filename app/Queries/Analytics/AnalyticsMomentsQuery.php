<?php

namespace App\Queries\Analytics;

use App\Enums\AnalyticsStep;
use App\Enums\EngagementSignal;
use App\Enums\GameEventType;
use App\Enums\PostStatus;
use App\Enums\UserRole;
use App\Models\AccountAttribution;
use App\Models\AccountBrowser;
use App\Models\AnalyticsMoment;
use App\Models\Comment;
use App\Models\EngagementFact;
use App\Models\EngagementMedalAward;
use App\Models\GameEvent;
use App\Models\Post;
use App\Models\PostVote;
use App\Models\RatingVote;
use App\Models\TrafficVisit;
use App\Models\TrafficVisitPost;
use App\Models\TrafficVisitStay;
use App\Models\UserActivityDay;
use App\Support\Analytics\VisitSteps;
use App\Support\Traffic\Presets\PresetSchema;
use App\Support\Traffic\Reports\TrafficReportFilter;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * What RefreshAnalyticsMomentsAction reads to keep the moments of each step
 * (analytics_moments): a network day's visits, a block at a time, with their
 * posts, the plays begun on them and their browsers' accounts; what members'
 * accounts did on a UTC day and the medals and streak days they reached,
 * and what is written of them around it; and the moments already written of
 * either. Read-only.
 */
final class AnalyticsMomentsQuery
{
    /** @var list<string> the columns of a moment, in the order a new one is written in */
    private const array COLUMNS = ['id', 'person_key', 'step', 'subject', 'detail', 'happened_at', 'day', 'visit_id', 'session_id', 'version_id'];

    /**
     * How many days before it was counted a day of a streak can be: a guest's
     * votes, and the days they were cast on, wait up to thirty for an account
     * (guest-votes.md), and the most freezes a member can hold keep fewer. A
     * day counted later than that is of no moment.
     */
    private const int STREAK_REACH = 40;

    /** How many of the days before are read first to see how long a streak was: most are short, and each time it goes on past them, four times as many. */
    private const int STREAK_DAYS_READ = 10;

    /**
     * The visits of a network day after the id given, the first recorded
     * first, at most so many.
     *
     * @return list<int>
     */
    public function visitsOf(string $day, int $afterId, int $limit): array
    {
        $window = new TrafficReportFilter($day, $day);

        return self::integers(TrafficVisit::query()
            ->where('network_day', $day)
            ->where('arrived_at', '>=', $window->arrivedFrom())
            ->where('arrived_at', '<', $window->arrivedBefore())
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->all());
    }

    /**
     * The visits a play begun on was gone on with on the UTC day, of network
     * days before the one before it: those nothing else says changed.
     *
     * @return list<int>
     */
    public function visitsPlayedOn(string $day): array
    {
        [$from, $before] = self::utcDay($day);

        return self::integers(GameEvent::query()
            ->join('game_attempts', 'game_attempts.id', '=', 'game_events.attempt_id')
            ->join('traffic_visits', 'traffic_visits.id', '=', 'game_attempts.traffic_visit_id')
            ->where('game_events.occurred_at', '>=', $from)
            ->where('game_events.occurred_at', '<', $before)
            ->whereIn('game_events.type', VisitSteps::playEvents())
            ->where('traffic_visits.network_day', '<', $from->subDay()->toDateString())
            ->distinct()
            ->orderBy('traffic_visits.id')
            ->pluck('traffic_visits.id')
            ->all());
    }

    /**
     * The visits given, the first recorded first, by id (VisitSteps::COLUMNS).
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    public function visitsById(array $ids): array
    {
        $visits = [];

        foreach (TrafficVisit::query()->whereKey($ids)->orderBy('id')->select(VisitSteps::COLUMNS)->toBase()->get() as $visit) {
            $visits[(int) $visit->id] = (array) $visit;
        }

        return $visits;
    }

    /**
     * The posts of the visits given, by visit (VisitSteps::POST_COLUMNS).
     *
     * @param  list<int>  $visitIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function posts(array $visitIds): array
    {
        return self::grouped(TrafficVisitPost::query()->whereIn('visit_id', $visitIds)->select(VisitSteps::POST_COLUMNS), 'visit_id');
    }

    /**
     * The times the visitor of each of the paid clicks given was on the site
     * while it held their browser, by visit (RecordHeldBrowserStayAction).
     *
     * @param  list<int>  $visitIds
     * @return array<int, list<array{0: int, 1: int}>> VisitSteps::stays()
     */
    public function stays(array $visitIds): array
    {
        return array_map(VisitSteps::stays(...), self::grouped(TrafficVisitStay::query()->whereIn('visit_id', $visitIds)->orderBy('began_at')->select(VisitSteps::STAY_COLUMNS), 'visit_id'));
    }

    /**
     * What was done in the plays begun on the visits given, by visit, the
     * earliest first.
     *
     * @param  list<int>  $visitIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function plays(array $visitIds): array
    {
        return self::grouped(GameEvent::query()
            ->join('game_attempts', 'game_attempts.id', '=', 'game_events.attempt_id')
            ->whereIn('game_attempts.traffic_visit_id', $visitIds)
            ->whereIn('game_events.type', VisitSteps::playEvents())
            ->orderBy('game_events.occurred_at')
            ->orderBy('game_events.id')
            ->select(['game_attempts.traffic_visit_id', 'game_events.attempt_id', 'game_attempts.game_id', 'game_attempts.version_id', 'game_events.type', 'game_events.step_type', 'game_events.step_key', 'game_events.round_index', 'game_events.provider', 'game_events.occurred_at', 'game_events.user_id']), 'traffic_visit_id');
    }

    /**
     * What tells which session each of the browsers given was in from a day
     * before the first moment to the last, the earliest first, by browser
     * hash: a visit the site recorded itself, from when it came until it was
     * last seen; and of a paid click, which takes what its browser does for
     * days, each thing it recorded while its own session went on. Each with
     * the visit, its session (placed() of RefreshAnalyticsMomentsAction) and
     * its network day.
     *
     * @param  list<string>  $hashes
     * @return array<string, list<array{at: int, until: int, visit: int, session: int, day: string}>>
     */
    public function visitsAround(array $hashes, int $from, int $to, int $silence): array
    {
        $visits = [];

        foreach (array_chunk($hashes, 500) as $some) {
            array_push($visits, ...TrafficVisit::query()
                ->whereIn('visitor_hash', $some)
                ->where('arrived_at', '>=', CarbonImmutable::createFromTimestampUTC($from)->subDay())
                ->where('arrived_at', '<=', CarbonImmutable::createFromTimestampUTC($to))
                ->orderBy('arrived_at')
                ->orderBy('id')
                ->select(VisitSteps::COLUMNS)
                ->toBase()
                ->get()
                ->map(fn (object $visit): array => (array) $visit)
                ->all());
        }

        $clicks = self::integers(array_column(array_filter($visits, fn (array $visit): bool => $visit['holds_until'] !== null), 'id'));
        $posts = $this->posts($clicks);
        $plays = $this->plays($clicks);
        $stays = $this->stays($clicks);
        $around = [];

        foreach ($visits as $visit) {
            $id = (int) $visit['id'];
            $spans = $visit['holds_until'] === null
                ? [[VisitSteps::seconds($visit['arrived_at']), VisitSteps::seconds($visit['last_seen_at'])]]
                : array_map(fn (array $step): array => [$step['at'], $step['until']], array_filter(VisitSteps::of($visit, $posts[$id] ?? [], $plays[$id] ?? [], $silence, $stays[$id] ?? []), fn (array $step): bool => $step['own']));

            foreach ($spans as [$at, $until]) {
                $around[(string) $visit['visitor_hash']][] = ['at' => $at, 'until' => $until, 'visit' => $id, 'session' => (int) ($visit['entry_visit_id'] ?? $id), 'day' => (string) $visit['network_day']];
            }
        }

        return $around;
    }

    /**
     * When anything was done in any play of each of the browsers and of the
     * accounts given — a play of somebody signed in names no browser — from a
     * day before the first moment to the last: whatever visit the play began
     * on, the session it is done in goes on. A goal is among it: a session is
     * the person's, and an account confirmed is something they did then.
     *
     * @param  list<string>  $hashes
     * @param  list<int>  $users
     * @return array{browsers: array<string, list<int>>, members: array<int, list<int>>} by browser hash, and by account
     */
    public function playedAround(array $hashes, array $users, int $from, int $to): array
    {
        $events = fn (): Builder => GameEvent::query()
            ->whereIn('game_events.type', VisitSteps::playEvents())
            ->where('game_events.occurred_at', '>=', CarbonImmutable::createFromTimestampUTC($from)->subDay())
            ->where('game_events.occurred_at', '<=', CarbonImmutable::createFromTimestampUTC($to));
        $played = ['browsers' => [], 'members' => []];

        foreach (array_chunk($hashes, 500) as $some) {
            foreach ($events()->join('game_attempts', 'game_attempts.id', '=', 'game_events.attempt_id')->whereIn('game_attempts.visitor_hash', $some)->toBase()->get(['game_attempts.visitor_hash', 'game_events.occurred_at']) as $event) {
                $played['browsers'][(string) $event->visitor_hash][] = VisitSteps::seconds($event->occurred_at);
            }
        }

        foreach (array_chunk($users, 500) as $some) {
            foreach ($events()->whereIn('game_events.user_id', $some)->toBase()->get(['game_events.user_id', 'game_events.occurred_at']) as $event) {
                $played['members'][(int) $event->user_id][] = VisitSteps::seconds($event->occurred_at);
            }
        }

        return $played;
    }

    /**
     * From when to when each of the browsers given was busy between the
     * moments given, and on which visit: everything its paid clicks recorded,
     * and the plays begun on any visit of it. While a click holds the browser
     * no visit of the site's own is recorded. A play a member went on with in
     * another browser of theirs counts too: by then they were back there.
     *
     * @param  list<string>  $hashes
     * @return array<string, list<array{0: int, 1: int, 2: int}>> by browser hash
     */
    public function busy(array $hashes, int $from, int $to): array
    {
        [$since, $until] = [CarbonImmutable::createFromTimestampUTC($from), CarbonImmutable::createFromTimestampUTC($to)];
        $busy = [];

        foreach (array_chunk($hashes, 500) as $some) {
            $clicks = array_map(fn (object $click): array => (array) $click, TrafficVisit::query()->whereIn('visitor_hash', $some)
                ->where('holds_until', '>=', $since)->where('arrived_at', '<=', $until)->select(VisitSteps::COLUMNS)->toBase()->get()->all());
            $ids = self::integers(array_column($clicks, 'id'));
            $posts = $this->posts($ids);
            $stays = $this->stays($ids);

            foreach ($clicks as $click) {
                [$id, $hash] = [(int) $click['id'], (string) $click['visitor_hash']];

                foreach ([...$stays[$id] ?? [], ...array_map(fn (array $step): array => [$step['at'], $step['at']], VisitSteps::of($click, $posts[$id] ?? [], [], 0))] as [$began, $still]) {
                    $busy[$hash][] = [$began, $still, $id];
                }
            }

            foreach (GameEvent::query()
                ->join('game_attempts', 'game_attempts.id', '=', 'game_events.attempt_id')
                ->join('traffic_visits', 'traffic_visits.id', '=', 'game_attempts.traffic_visit_id')
                ->whereIn('traffic_visits.visitor_hash', $some)
                // An account reaches the goal wherever it is confirmed.
                ->whereIn('game_events.type', array_diff(VisitSteps::playEvents(), [GameEventType::GoalReached->value]))
                ->whereBetween('game_events.occurred_at', [$since, $until])
                ->toBase()->get(['traffic_visits.visitor_hash', 'traffic_visits.id', 'game_events.occurred_at']) as $event) {
                $busy[(string) $event->visitor_hash][] = [$at = VisitSteps::seconds($event->occurred_at), $at, (int) $event->id];
            }
        }

        return $busy;
    }

    /**
     * The browsers each of the accounts given is known by.
     *
     * @param  list<int>  $users
     * @return array<int, list<string>> their hashes, by account
     */
    public function browsersOf(array $users): array
    {
        $browsers = [];

        foreach (AccountBrowser::query()->whereIn('user_id', $users)->orderBy('id')->toBase()->get(['user_id', 'visitor_hash']) as $browser) {
            $browsers[(int) $browser->user_id][] = (string) $browser->visitor_hash;
        }

        return $browsers;
    }

    /**
     * The accounts each of the browsers given signed up or signed in with,
     * the first first, by browser hash.
     *
     * @param  list<string>  $hashes
     * @return array<string, list<array{user_id: int, linked: int}>>
     */
    public function accountsOf(array $hashes): array
    {
        $accounts = [];

        foreach (AccountBrowser::query()->whereIn('visitor_hash', $hashes)->orderBy('linked_at')->orderBy('id')
            ->toBase()->get(['visitor_hash', 'user_id', 'linked_at']) as $link) {
            $accounts[(string) $link->visitor_hash][] = ['user_id' => (int) $link->user_id, 'linked' => VisitSteps::seconds($link->linked_at)];
        }

        return $accounts;
    }

    /**
     * When each of the sessions given was last seen, on any of its visits, by
     * the id of the visit that began it.
     *
     * @param  list<int>  $sessionIds
     * @return array<int, int>
     */
    public function sessionsSeen(array $sessionIds): array
    {
        $seen = [];

        foreach (TrafficVisit::query()->whereIn('entry_visit_id', $sessionIds)->toBase()->get(['entry_visit_id', 'last_seen_at']) as $visit) {
            $id = (int) $visit->entry_visit_id;
            $seen[$id] = max($seen[$id] ?? 0, VisitSteps::seconds($visit->last_seen_at));
        }

        return $seen;
    }

    /**
     * What is written of the persons given in a session known, from a day
     * before the UTC day to its end, the earliest first, by their number:
     * every step before the day, those a visit recorded on it. With each, how
     * long its session is known to have gone on — a visit the site records
     * itself is seen again on every page, and of a paid click its visitor's
     * stays are kept (stays()) —, and the visit it was done on,
     * which one counted with a visit of another session doesn't tell: an
     * account's own, or one in a play gone on with later.
     *
     * @param  list<int>  $persons
     * @return array<int, list<array{at: int, until: int, visit: int|null, session: int}>>
     */
    public function trails(string $day, array $persons, int $silence): array
    {
        [$from, $before] = self::utcDay($day);
        $trails = [];
        $moments = AnalyticsMoment::query()
            ->leftJoin('traffic_visits', 'traffic_visits.id', '=', 'analytics_moments.visit_id')
            ->whereIn('analytics_moments.person_key', $persons)
            ->whereNotNull('analytics_moments.session_id')
            ->where('analytics_moments.happened_at', '>=', $from->subDay()->getTimestamp())
            ->where(fn (Builder $written) => $written
                ->where('analytics_moments.happened_at', '<', $from->getTimestamp())
                ->orWhere(fn (Builder $visits) => $visits->where('analytics_moments.happened_at', '<', $before->getTimestamp())->whereIn('analytics_moments.step', AnalyticsStep::ofVisits())))
            ->orderBy('analytics_moments.happened_at')
            ->orderBy('analytics_moments.visit_id')
            ->toBase()
            ->get(['analytics_moments.person_key', 'analytics_moments.happened_at', 'analytics_moments.visit_id', 'analytics_moments.session_id', 'traffic_visits.entry_visit_id', 'traffic_visits.last_seen_at', 'traffic_visits.holds_until']);
        $stays = $this->stays(self::integers($moments->whereNotNull('holds_until')->pluck('visit_id')->unique()->all()));

        foreach ($moments as $moment) {
            $at = (int) $moment->happened_at;
            $visit = $moment->visit_id !== null && (int) ($moment->entry_visit_id ?? $moment->visit_id) === (int) $moment->session_id ? (int) $moment->visit_id : null;
            $trails[(int) $moment->person_key][] = [
                'at' => $at,
                'until' => match (true) {
                    $visit === null => $at,
                    $moment->holds_until !== null => VisitSteps::wentOn($at, $stays[$visit] ?? [], $silence),
                    default => max($at, VisitSteps::seconds($moment->last_seen_at)),
                },
                'visit' => $visit,
                'session' => (int) $moment->session_id,
            ];
        }

        return $trails;
    }

    /**
     * The paid clicks of the persons given that held their browser at some
     * moment of the UTC day, the first recorded first, by their number.
     *
     * @param  list<int>  $persons
     * @return array<int, list<array{visit: int, from: int, until: int}>>
     */
    public function clicksHolding(string $day, array $persons): array
    {
        [$from, $before] = self::utcDay($day);
        $clicks = [];

        foreach (AnalyticsMoment::query()
            ->join('traffic_visits', 'traffic_visits.id', '=', 'analytics_moments.visit_id')
            ->whereIn('analytics_moments.person_key', $persons)
            ->where('analytics_moments.step', AnalyticsStep::Arrived->value)
            ->where('analytics_moments.happened_at', '>=', $from->subDays(max(PresetSchema::ATTRIBUTION_DAYS))->getTimestamp())
            ->where('analytics_moments.happened_at', '<', $before->getTimestamp())
            ->where('traffic_visits.holds_until', '>=', $from)
            ->orderBy('analytics_moments.visit_id')
            ->toBase()
            ->get(['analytics_moments.person_key', 'analytics_moments.happened_at', 'analytics_moments.visit_id', 'traffic_visits.holds_until']) as $click) {
            $clicks[(int) $click->person_key][] = ['visit' => (int) $click->visit_id, 'from' => (int) $click->happened_at, 'until' => VisitSteps::seconds($click->holds_until)];
        }

        return $clicks;
    }

    /**
     * The members whose accounts reached a step on the UTC day, or who did
     * something the day's activity names, by id: what each account's own
     * steps of the day are, and whether to look for its votes and comments.
     *
     * @return array<int, array{steps: list<array{step: AnalyticsStep, at: int, subject: int, detail: string, visit: int|null}>, voted: bool, commented: bool}>
     */
    public function members(string $day): array
    {
        [$from, $before] = self::utcDay($day);
        $columns = ['signed_up_at' => AnalyticsStep::SignedUp, 'confirmed_at' => AnalyticsStep::Confirmed, 'activated_at' => AnalyticsStep::Activated, 'first_post_at' => AnalyticsStep::FirstPost, 'returned_at' => AnalyticsStep::Returned];
        $members = [];
        $member = ['steps' => [], 'voted' => false, 'commented' => false];

        $accounts = AccountAttribution::query()
            ->join('users', 'users.id', '=', 'account_attributions.user_id')
            ->where('users.role', UserRole::User->value)
            ->where(function (Builder $reached) use ($columns, $from, $before): void {
                foreach (array_keys($columns) as $column) {
                    $reached->orWhere(fn (Builder $on) => $on->where('account_attributions.'.$column, '>=', $from)->where('account_attributions.'.$column, '<', $before));
                }
            })
            ->toBase()
            ->get(['account_attributions.user_id', 'account_attributions.credited_visit_id', ...array_map(fn (string $column): string => 'account_attributions.'.$column, array_keys($columns))]);

        foreach ($accounts as $account) {
            foreach ($columns as $column => $step) {
                $at = $account->{$column} === null ? null : VisitSteps::seconds($account->{$column});

                if ($at !== null && $at >= $from->getTimestamp() && $at < $before->getTimestamp()) {
                    $members[(int) $account->user_id] ??= $member;
                    $members[(int) $account->user_id]['steps'][] = ['step' => $step, 'at' => $at, 'subject' => 0, 'detail' => '', 'visit' => $account->credited_visit_id === null ? null : (int) $account->credited_visit_id];
                }
            }
        }

        // A post is a member's when its author has a day of activity it made one on: a Persona's never has, whatever its role is now.
        $posts = Post::withTrashed()
            ->whereIn('status', array_column(PostStatus::cases(), 'value'))
            ->where('published_at', '>=', $from)
            ->where('published_at', '<', $before)
            ->whereIn('user_id', UserActivityDay::query()->where('posted', true)->select('user_id'))
            ->orderBy('id')
            ->toBase()
            ->get(['id', 'user_id', 'published_at']);

        foreach ($posts as $post) {
            $members[(int) $post->user_id] ??= $member;
            $members[(int) $post->user_id]['steps'][] = ['step' => AnalyticsStep::PostPublished, 'at' => VisitSteps::seconds($post->published_at), 'subject' => (int) $post->id, 'detail' => '', 'visit' => null];
        }

        foreach ($this->engagement($day) as [$user, $step]) {
            $members[$user] ??= $member;
            $members[$user]['steps'][] = $step;
        }

        $active = UserActivityDay::query()->where('day', $day)
            ->where(fn (Builder $did) => $did->where('voted', true)->orWhere('commented', true))
            ->get(['user_id', 'voted', 'commented']);

        foreach ($active as $activity) {
            $members[$activity->user_id] = [...$members[$activity->user_id] ?? $member, 'voted' => $activity->voted, 'commented' => $activity->commented];
        }

        ksort($members);

        return $members;
    }

    /**
     * The votes on posts, the rating answers and the comments the members
     * given made on the UTC day, by member: a vote or an answer still there,
     * a comment since deleted too.
     *
     * @param  list<int>  $voters
     * @param  list<int>  $commenters
     * @return array<int, list<array{step: AnalyticsStep, at: int, subject: int, detail: string, visit: null}>>
     */
    public function votesAndComments(string $day, array $voters, array $commenters): array
    {
        [$from, $before] = self::utcDay($day);
        $done = [];
        $reads = [
            [AnalyticsStep::PostVoted, PostVote::query(), $voters],
            [AnalyticsStep::PostRated, RatingVote::query(), $voters],
            [AnalyticsStep::Commented, Comment::withTrashed(), $commenters],
        ];

        foreach ($reads as [$step, $rows, $userIds]) {
            if ($userIds === []) {
                continue;
            }

            foreach ($rows->whereIn('user_id', $userIds)->where('created_at', '>=', $from)->where('created_at', '<', $before)
                ->orderBy('id')
                ->toBase()->get(['user_id', 'post_id', 'created_at']) as $row) {
                $done[(int) $row->user_id][] = ['step' => $step, 'at' => VisitSteps::seconds($row->created_at), 'subject' => (int) $row->post_id, 'detail' => '', 'visit' => null];
            }
        }

        return $done;
    }

    /**
     * The moments written of what the visits given recorded.
     *
     * @param  list<int>  $visitIds
     * @return list<array<string, mixed>>
     */
    public function writtenOfVisits(array $visitIds): array
    {
        return self::rows(AnalyticsMoment::query()->whereIn('visit_id', $visitIds)->whereIn('step', AnalyticsStep::ofVisits()));
    }

    /**
     * The moments written of what the members given did on the UTC day.
     *
     * @param  list<int>  $persons
     * @return list<array<string, mixed>>
     */
    public function writtenOfMembers(string $day, array $persons): array
    {
        [$from, $before] = self::utcDay($day);

        return self::rows(AnalyticsMoment::query()
            ->whereIn('person_key', $persons)
            ->whereIn('step', AnalyticsStep::ofMembers())
            ->where('happened_at', '>=', $from->getTimestamp())
            ->where('happened_at', '<', $before->getTimestamp()));
    }

    /**
     * When the members given first voted and answered as guests on the UTC
     * day, waiting for an account: by member, the member's step it is once it
     * counts, and the post, as "person|step|post"; and when they signed in
     * that day, by member.
     *
     * @param  list<int>  $persons
     * @return array{votes: array<string, int>, signIns: array<int, list<int>>}
     */
    public function castAsGuests(string $day, array $persons): array
    {
        [$from, $before] = self::utcDay($day);
        $asMember = [AnalyticsStep::GuestVoted->value => AnalyticsStep::PostVoted->value, AnalyticsStep::GuestRated->value => AnalyticsStep::PostRated->value];
        $votes = $signIns = [];

        foreach (AnalyticsMoment::query()
            ->whereIn('person_key', $persons)
            ->whereIn('step', [...array_keys($asMember), AnalyticsStep::LoggedIn->value])
            ->where('happened_at', '>=', $from->getTimestamp())
            ->where('happened_at', '<', $before->getTimestamp())
            ->orderByDesc('happened_at')->orderByDesc('id')
            ->toBase()->get(['person_key', 'step', 'subject', 'happened_at']) as $moment) {
            isset($asMember[$moment->step])
                ? $votes[$moment->person_key.'|'.$asMember[$moment->step].'|'.$moment->subject] = (int) $moment->happened_at
                : $signIns[(int) $moment->person_key][] = (int) $moment->happened_at;
        }

        return ['votes' => $votes, 'signIns' => $signIns];
    }

    /**
     * Everyone a moment of something a member did on the UTC day is written of.
     *
     * @return list<int>
     */
    public function membersWritten(string $day): array
    {
        return AnalyticsMoment::query()->whereIn('step', AnalyticsStep::ofMembers())->where('day', $day)->distinct()->pluck('person_key')->map(fn (mixed $key): int => (int) $key)->all();
    }

    /**
     * What members earned on the day: the medals given and the streaks
     * reached, of everyone or of the accounts given.
     *
     * @param  list<int>|null  $users
     * @return list<array{0: int, 1: array{step: AnalyticsStep, at: int, subject: int, detail: string, visit: null}}>
     */
    public function engagement(string $day, ?array $users = null): array
    {
        [$from, $before] = self::utcDay($day);

        return [...$this->medals($from, $before, $users), ...$this->streaks($from, $before, $users)];
    }

    /**
     * The medals given to members between the moments given and not taken
     * back, each with its tier (0 of one without tiers): but for those given
     * for what came before the medal, whose moment is when it was switched on.
     *
     * @param  list<int>|null  $users
     * @return list<array{0: int, 1: array{step: AnalyticsStep, at: int, subject: int, detail: string, visit: null}}>
     */
    private function medals(CarbonImmutable $from, CarbonImmutable $before, ?array $users): array
    {
        return array_values(EngagementMedalAward::query()
            ->join('users', 'users.id', '=', 'engagement_medal_awards.user_id')
            ->where('users.role', UserRole::User->value)
            ->when($users !== null, fn (Builder $awards): Builder => $awards->whereIn('engagement_medal_awards.user_id', $users))
            ->where('engagement_medal_awards.awarded_at', '>=', $from)
            ->where('engagement_medal_awards.awarded_at', '<', $before)
            ->whereNull('engagement_medal_awards.revoked_at')
            ->where('engagement_medal_awards.source', '!=', EngagementMedalAward::FROM_HISTORY)
            ->orderBy('engagement_medal_awards.id')
            ->toBase()
            ->get(['engagement_medal_awards.user_id', 'engagement_medal_awards.medal_id', 'engagement_medal_awards.tier', 'engagement_medal_awards.awarded_at'])
            ->map(fn (object $award): array => [(int) $award->user_id, ['step' => AnalyticsStep::MedalEarned, 'at' => VisitSteps::seconds($award->awarded_at), 'subject' => (int) $award->medal_id, 'detail' => (string) $award->tier, 'visit' => null]])
            ->all());
    }

    /**
     * The days members' streaks reached between the moments given, each with
     * how many in a row it made — those a freeze kept counted, as the streak
     * counts them.
     *
     * @param  list<int>|null  $users
     * @return list<array{0: int, 1: array{step: AnalyticsStep, at: int, subject: int, detail: string, visit: null}}>
     */
    private function streaks(CarbonImmutable $from, CarbonImmutable $before, ?array $users): array
    {
        $streakDays = fn (): Builder => EngagementFact::query()->where('engagement_facts.signal', EngagementSignal::StreakDay->value);
        $reached = $streakDays()
            ->join('users', 'users.id', '=', 'engagement_facts.user_id')
            ->where('users.role', UserRole::User->value)
            ->when($users !== null, fn (Builder $facts): Builder => $facts->whereIn('engagement_facts.user_id', $users))
            ->whereBetween('engagement_facts.local_day', [$from->subDays(self::STREAK_REACH)->toDateString(), $before->toDateString()])
            ->where('engagement_facts.occurred_at', '>=', $from)
            ->where('engagement_facts.occurred_at', '<', $before)
            ->orderBy('engagement_facts.id')
            ->toBase()
            ->get(['engagement_facts.user_id', 'engagement_facts.local_day', 'engagement_facts.occurred_at']);
        $steps = $going = [];

        foreach ($reached as $day) {
            $going[] = ['user' => (int) $day->user_id, 'on' => CarbonImmutable::parse((string) $day->local_day, 'UTC'), 'row' => 1, 'at' => VisitSteps::seconds($day->occurred_at)];
        }

        // Back from each day reached to the first missed, as many days at a time as most take.
        for ($read = self::STREAK_DAYS_READ; $going !== []; $read *= 4) {
            $days = [];

            foreach (array_chunk($going, 500) as $some) {
                $furthest = fn (array $streak): string => $streak['on']->subDays($streak['row'])->toDateString();

                foreach ($streakDays()
                    ->whereIn('engagement_facts.user_id', array_values(array_unique(array_column($some, 'user'))))
                    ->where('engagement_facts.local_day', '<=', max(array_map($furthest, $some)))
                    ->where('engagement_facts.local_day', '>=', CarbonImmutable::parse(min(array_map($furthest, $some)), 'UTC')->subDays($read)->toDateString())
                    ->toBase()->get(['engagement_facts.user_id', 'engagement_facts.local_day']) as $day) {
                    $days[(int) $day->user_id][(string) $day->local_day] = true;
                }
            }

            $further = [];

            foreach ($going as $streak) {
                $end = $streak['row'] + $read;

                while ($streak['row'] < $end && isset($days[$streak['user']][$streak['on']->subDays($streak['row'])->toDateString()])) {
                    $streak['row']++;
                }

                if ($streak['row'] === $end) {
                    $further[] = $streak;
                } else {
                    $steps[] = [$streak['user'], ['step' => AnalyticsStep::StreakReached, 'at' => $streak['at'], 'subject' => $streak['row'], 'detail' => '', 'visit' => null]];
                }
            }

            $going = $further;
        }

        return $steps;
    }

    /**
     * @param  array<array-key, mixed>  $ids
     * @return list<int>
     */
    private static function integers(array $ids): array
    {
        return array_values(array_map(fn (mixed $id): int => (int) $id, $ids));
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} its first moment, and the first after it */
    private static function utcDay(string $day): array
    {
        $from = CarbonImmutable::parse($day, 'UTC')->startOfDay();

        return [$from, $from->addDay()];
    }

    /**
     * @param  Builder<AnalyticsMoment>  $moments
     * @return list<array<string, mixed>>
     */
    private static function rows(Builder $moments): array
    {
        return array_values($moments->orderBy('id')->toBase()->get(self::COLUMNS)->map(fn (object $row): array => (array) $row)->all());
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $rows
     * @return array<int, list<array<string, mixed>>>
     */
    private static function grouped(Builder $rows, string $key): array
    {
        $grouped = [];

        foreach ($rows->toBase()->get() as $row) {
            $grouped[(int) $row->{$key}][] = (array) $row;
        }

        return $grouped;
    }
}
