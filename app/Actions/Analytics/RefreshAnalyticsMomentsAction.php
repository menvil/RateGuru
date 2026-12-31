<?php

namespace App\Actions\Analytics;

use App\Enums\AnalyticsStep;
use App\Models\AnalyticsMoment;
use App\Models\User;
use App\Queries\Analytics\AnalyticsMomentsQuery;
use App\Support\Analytics\VisitSteps;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Brings the moments of each step (analytics_moments, docs/architecture/
 * analytics.md, "The moments of each step") of one day up to date with what
 * was recorded: the steps of the visits of a network day, whenever the visit
 * took them (ofVisits()), and what members' accounts did on a UTC day
 * (ofMembers()). What should be there is worked out whole and compared with
 * what is, so only what changed is written, and run again it writes nothing.
 *
 * A member's step says nothing of where it was done, so it goes on the
 * session their other steps then were in — on any device of theirs, the
 * latest of several — as long as no silence longer than a session lasts lies
 * between; done after one, it is of no session known, and counted with the
 * paid click that held their browser, if one did, as a visit's own counts
 * are. So the visits of a day are written before its members, and those of
 * the network day after it too: one can begin half a day early.
 *
 * An account deleted while a day is read changes whose its steps are: what is
 * written, is with the accounts held (held()) and found as they were read,
 * else the day is read again. Called by
 * RefreshAnalyticsVisitsAction only.
 */
final class RefreshAnalyticsMomentsAction
{
    /** Visits read at a time. */
    private const int BLOCK = 2000;

    /** Members whose steps are read at a time. */
    private const int MEMBERS = 500;

    /** Rows written in one statement: well under every engine's limit on bound values. */
    private const int WRITE = 500;

    /** How much later, in seconds, a visit can hear of a vote a guest cast than the vote itself says. */
    private const int ONE_VOTE = 60;

    public function __construct(
        private readonly AnalyticsMomentsQuery $moments,
        private readonly NumberMembersAction $numbers,
        private readonly IdentifyVisitorsAction $visitors,
    ) {}

    /**
     * One day by itself: its visits and its members, and once anything of
     * the visits changed the members of the days beside it, whose steps go on
     * the same sessions.
     *
     * @return int how many moments were written or taken away
     */
    public function handle(string $day): int
    {
        $changed = $this->ofVisits($day);
        $on = CarbonImmutable::parse($day, 'UTC');

        foreach ($changed === 0 ? [$on] : [$on->subDay(), $on, $on->addDay()] as $members) {
            $changed += $this->ofMembers($members->toDateString());
        }

        return $changed;
    }

    public function ofVisits(string $day): int
    {
        $changed = 0;
        $afterId = 0;

        do {
            $ids = $this->moments->visitsOf($day, $afterId, self::BLOCK);

            if ($ids === []) {
                break;
            }

            $afterId = $ids[count($ids) - 1];
            $changed += $this->visits($ids);
        } while (count($ids) === self::BLOCK);

        return $changed;
    }

    /**
     * The visits of earlier days a play begun on was gone on with on the UTC
     * day: what is done in it is counted with them, and nothing marks their
     * days as changed.
     */
    public function ofPlaysGoneOnWith(string $day): int
    {
        return array_sum(array_map($this->visits(...), array_chunk($this->moments->visitsPlayedOn($day), self::BLOCK)));
    }

    /** @param  list<int>  $ids */
    private function visits(array $ids): int
    {
        $visits = $this->moments->visitsById($ids);
        $posts = $this->moments->posts($ids);
        $plays = $this->moments->plays($ids);
        $stays = $this->moments->stays($ids);
        $steps = $last = [];

        foreach ($visits as $id => $visit) {
            $steps[$id] = VisitSteps::of($visit, $posts[$id] ?? [], $plays[$id] ?? [], self::silence(), $stays[$id] ?? []);

            if (($at = VisitSteps::lastOf($steps[$id])) !== null) {
                $last[$id] = $at;
            }
        }

        ['persons' => $persons, 'users' => $users] = $this->visitors->handle($visits, $last);
        $written = $this->moments->writtenOfVisits($ids);
        // Told once, and after the posts are read: a click that comes to its last day meanwhile is one or the other throughout.
        $past = array_filter($visits, self::pastItsPosts(...));
        $settled = self::settled($past, $written);
        $later = $this->onLaterVisits($visits, $steps);
        // Whether a step counts as a return is known once those done on another visit are.
        $came = self::returnsWritten($past, $written) + $this->returns(array_diff_key($visits, $past), $steps, $stays, $later);
        $rows = [];

        foreach ($visits as $id => $visit) {
            array_push($steps[$id], ...$came[$id] ?? []);

            foreach ($steps[$id] as $n => $step) {
                // Of a session no visit was recorded of, the day is its own.
                [$on, $session] = $settled[self::stepOf($id, $step['step']->value, $step['subject'], $step['detail'], $step['at'])]
                    ?? ($step['own'] ? [(string) $visit['network_day'], (int) ($visit['entry_visit_id'] ?? $id)] : $later[$id][$n] ?? [gmdate('Y-m-d', $step['at']), null]);
                $rows[] = self::row($persons[$id], $step['step'], $step['at'], $step['subject'], $step['detail'], $on, $id, $session, $step['version']);
            }
        }

        $changed = $this->write($rows, $written, $users, fn (): bool => $this->visitors->handle($this->moments->visitsById($ids), $last)['persons'] === $persons);

        return $changed ?? $this->visits($ids);
    }

    /**
     * The returns of the paid clicks among the visits (VisitSteps::returns()),
     * looked at again by whatever else their browser did around them: come
     * back to another click or to the play of another visit, or still there on
     * one, the visitor did not come back to this one.
     *
     * @param  array<int, array<string, mixed>>  $visits
     * @param  array<int, list<array{step: AnalyticsStep, at: int, ...}>>  $steps
     * @param  array<int, list<array{0: int, 1: int}>>  $stays
     * @param  array<int, array<int, array{0: string, 1: int}>>  $later  onLaterVisits()
     * @return array<int, list<array{step: AnalyticsStep, at: int, subject: int, detail: string, version: int|null, by: int|null, own: bool, until: int}>> by visit, those with any
     */
    private function returns(array $visits, array $steps, array $stays, array $later): array
    {
        $came = array_filter(array_combine(array_keys($visits), array_map(fn (int $id): array => VisitSteps::returns($visits[$id], $steps[$id], $stays[$id] ?? [], self::silence(), $later[$id] ?? []), array_keys($visits))));

        if ($came === []) {
            return [];
        }

        $hashes = array_map(fn (int $id): string => (string) $visits[$id]['visitor_hash'], array_keys($came));
        $busy = $this->moments->busy(array_values(array_unique($hashes)), min(array_map(fn (array $of): int => $of[0]['at'], $came)) - self::silence(), max(array_map(fn (int $id): int => VisitSteps::seconds($visits[$id]['holds_until']), array_keys($came))));

        foreach (array_keys($came) as $id) {
            $others = array_filter($busy[(string) $visits[$id]['visitor_hash']] ?? [], fn (array $span): bool => $span[2] !== $id);
            $came[$id] = $others === [] ? $came[$id] : VisitSteps::returns($visits[$id], $steps[$id], $stays[$id] ?? [], self::silence(), $later[$id] ?? [], array_values($others));
        }

        return $came;
    }

    /**
     * The day and the session of what was done in plays gone on with after
     * the visit they began on: those of the visit its browser — or, of a
     * member's, any browser of theirs — was then on, where one was recorded.
     *
     * @param  array<int, array<string, mixed>>  $visits
     * @param  array<int, list<array{step: AnalyticsStep, at: int, subject: int, detail: string, version: int|null, by: int|null, own: bool}>>  $steps
     * @return array<int, array<int, array{0: string, 1: int}>> by visit and the place of the step
     */
    private function onLaterVisits(array $visits, array $steps): array
    {
        $after = $members = [];

        foreach ($steps as $id => $of) {
            foreach ($of as $n => $step) {
                if (! $step['own'] && VisitSteps::isOfPlays($step['step'])) {
                    $after[$id][(int) $step['by']][$n] = $step['at'];
                    $members[(int) $step['by']] = true;
                }
            }
        }

        if ($after === []) {
            return [];
        }

        $browsers = $this->moments->browsersOf(array_keys(array_diff_key($members, [0 => true])));
        $of = fn (int $id, int $member): array => array_values(array_unique([(string) $visits[$id]['visitor_hash'], ...$browsers[$member] ?? []]));
        $hashes = $moments = $found = [];

        foreach ($after as $id => $by) {
            foreach ($by as $member => $at) {
                array_push($hashes, ...$of($id, $member));
                array_push($moments, ...array_values($at));
            }
        }

        $hashes = array_values(array_unique($hashes));
        $around = $this->moments->visitsAround($hashes, min($moments), max($moments), self::silence());
        ['browsers' => $played, 'members' => $playedBy] = $this->moments->playedAround($hashes, array_keys(array_diff_key($members, [0 => true])), min($moments), max($moments));

        foreach ($after as $id => $by) {
            foreach ($by as $member => $at) {
                $trail = array_merge(...array_map(fn (string $hash): array => $around[$hash] ?? [], $of($id, $member)));
                $days = array_column($trail, 'day', 'visit');
                // What was done in other plays meanwhile, whatever visits those began on.
                $others = array_merge($playedBy[$member] ?? [], ...array_map(fn (string $hash): array => $played[$hash] ?? [], $of($id, $member)));
                $trail = [...$trail, ...array_map(fn (int $then): array => ['at' => $then, 'until' => $then, 'visit' => null, 'session' => null], $others)];
                usort($trail, fn (array $one, array $other): int => $one['at'] <=> $other['at']);

                foreach (array_combine(array_keys($at), self::placed(array_values($at), $trail, [])) as $n => $place) {
                    if ($place['session'] !== null) {
                        $found[$id][$n] = [$days[$place['visit']], $place['session']];
                    }
                }
            }
        }

        return $found;
    }

    public function ofMembers(string $day): int
    {
        $changed = 0;
        // Past the days they are kept (traffic:purge-expired) nothing is written, though the account that did it stays, and whatever is left goes.
        $kept = $day >= CarbonImmutable::now('UTC')->subDays((int) config('traffic.retention_days.visits'))->toDateString();
        $members = $kept ? $this->moments->members($day) : [];
        $gone = array_fill_keys($this->moments->membersWritten($day), true);

        foreach (array_chunk($members, self::MEMBERS, true) as $block) {
            $users = array_keys($block);
            $steps = $this->stepsOf($day, $block);
            $persons = $this->numbers->handle($users);
            $around = fn (): array => [$this->moments->trails($day, array_values($persons), self::silence()), $this->moments->clicksHolding($day, array_values($persons))];
            [$trails, $clicks] = $around();
            ['votes' => $cast, 'signIns' => $signIns] = $this->moments->castAsGuests($day, array_values($persons));
            $rows = [];

            foreach ($steps as $user => $did) {
                $person = $persons[$user];

                // A guest's vote counted since is the one the visit recorded as it was first cast, dated by when it was last changed.
                // What they cast once the account was theirs to vote with — confirmed, for a new one — is one of their own.
                $signedIn = [...$signIns[$person] ?? [], ...array_column(array_filter($did, fn (array $step): bool => $step['step'] === AnalyticsStep::Confirmed), 'at')];
                $did = array_values(array_filter($did, function (array $step) use ($cast, $signedIn, $person): bool {
                    $asGuest = $cast[$person.'|'.$step['step']->value.'|'.$step['subject']] ?? null;

                    return $asGuest === null || $step['at'] < $asGuest - self::ONE_VOTE
                        || array_filter($signedIn, fn (int $at): bool => $at >= $asGuest && $at < $step['at']) !== [];
                }));
                usort($did, fn (array $one, array $other): int => $one['at'] <=> $other['at']);
                $places = self::placed(array_column($did, 'at'), $trails[$person] ?? [], $clicks[$person] ?? []);

                foreach ($did as $n => $step) {
                    // An account's own steps are counted with the visit it is credited to, as everywhere.
                    $rows[] = self::row($person, $step['step'], $step['at'], $step['subject'], $step['detail'], $day, $step['step']->isAccounts() ? $step['visit'] : $places[$n]['visit'], $places[$n]['session']);
                }

                unset($gone[$person]);
            }

            $written = $this->moments->writtenOfMembers($day, array_values($persons));
            $wrote = $this->write($rows, $written, $users, function (array $deleted) use ($day, $users, $persons, $around, $trails, $clicks, $steps): bool {
                // One that never confirmed goes with what it did, and leaves its number no trace of it: what the deleted ones did is read again.
                $deleted = array_flip($deleted);
                // Nor does what was earned come back once forgotten or taken back, with the account itself staying.
                $earned = array_filter(array_map(self::earned(...), $steps));

                return $this->numbers->handle($users) === $persons && $around() === [$trails, $clicks]
                    && ($earned === [] || $this->earnedNow($day, array_keys($earned)) === $earned)
                    && ($deleted === [] || $this->stepsOf($day, array_intersect_key($this->moments->members($day), $deleted)) === array_intersect_key($steps, $deleted));
            });

            if ($wrote === null) {
                return $changed + $this->ofMembers($day);
            }

            $changed += $wrote;
        }

        // Whoever did nothing that still counts on the day: a vote taken back since, an account erased.
        foreach (array_chunk(array_keys($gone), self::MEMBERS) as $persons) {
            $changed += (int) $this->write([], $this->moments->writtenOfMembers($day, $persons), [], fn (): bool => true);
        }

        return $changed;
    }

    /**
     * The medals and the streaks among what a member did.
     *
     * @param  list<array{step: AnalyticsStep, at: int, subject: int, detail: string, visit: int|null}>  $steps
     * @return list<array{step: AnalyticsStep, at: int, subject: int, detail: string, visit: int|null}>
     */
    private static function earned(array $steps): array
    {
        return array_values(array_filter($steps, fn (array $step): bool => in_array($step['step']->value, AnalyticsStep::ofEngagement(), true)));
    }

    /**
     * The medals and the streaks of the day of the members given, read again.
     *
     * @param  list<int>  $users  those who had any
     * @return array<int, list<array{step: AnalyticsStep, at: int, subject: int, detail: string, visit: int|null}>>
     */
    private function earnedNow(string $day, array $users): array
    {
        $earned = array_fill_keys($users, []);

        foreach ($this->moments->engagement($day, $users) as [$user, $step]) {
            $earned[$user][] = $step;
        }

        return $earned;
    }

    /**
     * What the members given did on the day, by member.
     *
     * @param  array<int, array{steps: list<array{step: AnalyticsStep, at: int, subject: int, detail: string, visit: int|null}>, voted: bool, commented: bool}>  $members
     * @return array<int, list<array{step: AnalyticsStep, at: int, subject: int, detail: string, visit: int|null}>>
     */
    private function stepsOf(string $day, array $members): array
    {
        $done = $this->moments->votesAndComments(
            $day,
            array_keys(array_filter($members, fn (array $member): bool => $member['voted'])),
            array_keys(array_filter($members, fn (array $member): bool => $member['commented'])),
        );
        $steps = [];

        foreach ($members as $user => $member) {
            $steps[$user] = [...$member['steps'], ...$done[$user] ?? []];
        }

        return $steps;
    }

    /**
     * The session each of the moments given was in, and the visit it was on.
     *
     * @param  list<int>  $moments  the earliest first
     * @param  list<array{at: int, until: int, visit: int|null, session: int|null, ...}>  $trail  what is known of the person until then, the earliest first; of no session, that they were still in the one they were in
     * @param  list<array{visit: int, from: int, until: int}>  $clicks  the paid clicks that held their browser
     * @return list<array{session: int, visit: int}|array{session: null, visit: int|null}> in the same order: of a session, the visit it was on
     */
    private static function placed(array $moments, array $trail, array $clicks): array
    {
        $placed = [];
        /** @var array<int, array{until: int, visit: int}> $live the sessions no silence ended yet, the one something was done in last at the end */
        $live = [];
        $next = 0;

        foreach ($moments as $at) {
            for (; $next < count($trail) && $trail[$next]['at'] <= $at; $next++) {
                ['until' => $until, 'visit' => $visit, 'session' => $session] = $trail[$next];

                if ($session === null) {
                    // Of the sessions no silence has ended by then, the one something was done in last.
                    $last = array_key_last(array_filter($live, fn (array $going): bool => self::silence() >= $trail[$next]['at'] - $going['until']));

                    if ($last !== null) {
                        $live[$last] = ['until' => max($live[$last]['until'], $until), 'visit' => $live[$last]['visit']];
                    }

                    continue;
                }

                $before = $live[$session] ?? ['until' => $until, 'visit' => $session];
                unset($live[$session]);
                $live[$session] = ['until' => max($until, $before['until']), 'visit' => $visit ?? $before['visit']];
            }

            $live = array_filter($live, fn (array $going): bool => self::silence() >= $at - $going['until']);
            $session = array_key_last($live);

            if ($session !== null) {
                $live[$session] = ['until' => max($live[$session]['until'], $at), 'visit' => $live[$session]['visit']];
                $placed[] = ['session' => $session, 'visit' => $live[$session]['visit']];

                continue;
            }

            $holding = array_values(array_filter($clicks, fn (array $click): bool => $click['from'] <= $at && $click['until'] >= $at));
            $placed[] = ['session' => null, 'visit' => $holding === [] ? null : $holding[count($holding) - 1]['visit']];
        }

        return $placed;
    }

    /**
     * The day and the session of what is written of the paid clicks whose
     * posts may be past the days they are kept (traffic.retention_days.
     * visit_details): with a post gone, a silence shows that was none. The
     * other steps stay where they were while it was there.
     *
     * @param  array<int, array<string, mixed>>  $past  those clicks
     * @param  list<array<string, mixed>>  $written
     * @return array<string, array{0: string, 1: int|null}>
     */
    private static function settled(array $past, array $written): array
    {
        $settled = [];

        foreach ($written as $moment) {
            if (isset($past[(int) $moment['visit_id']])) {
                $settled[self::stepOf((int) $moment['visit_id'], (string) $moment['step'], (int) $moment['subject'], (string) $moment['detail'], (int) $moment['happened_at'])]
                    = [(string) $moment['day'], $moment['session_id'] === null ? null : (int) $moment['session_id']];
            }
        }

        return $settled;
    }

    /**
     * The returns written of the paid clicks whose posts may be past their
     * days, by visit, none of one without: by what is left another would be
     * told, or one no longer. Those of the rest are worked out.
     *
     * @param  array<int, array<string, mixed>>  $past  those clicks
     * @param  list<array<string, mixed>>  $written
     * @return array<int, list<array{step: AnalyticsStep, at: int, subject: int, detail: string, version: int|null, by: int|null, own: bool, until: int}>>
     */
    private static function returnsWritten(array $past, array $written): array
    {
        $returns = array_map(fn (): array => [], $past);

        foreach ($written as $moment) {
            if ($moment['step'] === AnalyticsStep::CameBack->value && isset($returns[(int) $moment['visit_id']])) {
                $at = (int) $moment['happened_at'];
                $returns[(int) $moment['visit_id']][] = ['step' => AnalyticsStep::CameBack, 'at' => $at, 'subject' => 0, 'detail' => '', 'version' => null, 'by' => null, 'own' => false, 'until' => $at];
            }
        }

        return $returns;
    }

    /** @param  array<string, mixed>  $visit  a paid click of before the posts of visits are kept from */
    private static function pastItsPosts(array $visit): bool
    {
        return $visit['holds_until'] !== null
            && VisitSteps::seconds($visit['arrived_at']) < CarbonImmutable::now('UTC')->subDays((int) config('traffic.retention_days.visit_details'))->getTimestamp();
    }

    private static function stepOf(int $visit, string $step, int $subject, string $detail, int $at): string
    {
        return implode('|', [$visit, $step, $subject, $detail, $at]);
    }

    /** How long a session lasts with nothing done in it, in seconds. */
    private static function silence(): int
    {
        return 60 * (int) config('analytics.session_minutes');
    }

    /** @return array<string, int|string|null> */
    private static function row(int $person, AnalyticsStep $step, int $at, int $subject, string $detail, string $day, ?int $visit, ?int $session, ?int $version = null): array
    {
        return ['person_key' => $person, 'step' => $step->value, 'subject' => $subject, 'detail' => $detail, 'happened_at' => $at, 'day' => $day, 'visit_id' => $visit, 'session_id' => $session, 'version_id' => $version];
    }

    /**
     * Makes the moments written those that should be: writes the ones
     * missing, takes away the ones that shouldn't be, together, and leaves
     * the rest. Nothing when the accounts they are of changed since they were
     * read.
     *
     * @param  list<array<string, int|string|null>>  $rows
     * @param  list<array<string, mixed>>  $written
     * @param  list<int>  $users  the accounts the rows are of
     * @param  Closure(list<int>): bool  $same  whether whose they are, read again with those accounts held, is what it was; given the deleted ones among them
     * @return int|null how many moments changed; null when they are to be read again
     */
    private function write(array $rows, array $written, array $users, Closure $same): ?int
    {
        $missing = [];

        foreach ($rows as $row) {
            $missing[implode('|', $row)] = $row;
        }

        $extra = [];

        foreach ($written as $moment) {
            $id = (int) $moment['id'];
            unset($moment['id']);
            $as = implode('|', $moment);

            if (isset($missing[$as])) {
                unset($missing[$as]);
            } else {
                $extra[] = $id;
            }
        }

        if ($extra === [] && $missing === []) {
            return 0;
        }

        return DB::transaction(function () use ($extra, $missing, $users, $same): ?int {
            if ($missing !== [] && ! $same(self::held($users))) {
                return null;
            }

            foreach (array_chunk($extra, self::WRITE) as $ids) {
                AnalyticsMoment::query()->whereIn('id', $ids)->delete();
            }

            foreach (array_chunk(array_values($missing), self::WRITE) as $block) {
                AnalyticsMoment::query()->insert($block);
            }

            return count($extra) + count($missing);
        });
    }

    /**
     * Holds the accounts given as they are until the transaction ends. One
     * being deleted, locked by that deletion before anything else
     * (ForgetAccountBrowsersAction), is waited for, and one to be deleted
     * waits. On PostgreSQL every other change to them goes on meanwhile.
     *
     * @param  list<int>  $userIds
     * @return list<int> those of them deleted
     */
    private static function held(array $userIds): array
    {
        $deleted = [];
        // One order for all of them, as a deletion of accounts that share a browser holds them.
        sort($userIds);

        foreach (array_chunk($userIds, self::WRITE) as $ids) {
            $users = User::query()->whereKey($ids)->orderBy('id');
            $accounts = (DB::getDriverName() === 'pgsql' ? $users->lock('for key share') : $users->sharedLock())->toBase()->get(['id', 'anonymized_at']);

            foreach ($accounts->whereNotNull('anonymized_at') as $account) {
                $deleted[] = (int) $account->id;
            }
        }

        return $deleted;
    }
}
