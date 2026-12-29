<?php

namespace App\Queries\Analytics;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Enums\UserRole;
use App\Models\AccountAttribution;
use App\Models\AccountBrowser;
use App\Models\AnalyticsMoment;
use App\Models\AnalyticsVisit;
use App\Models\TrafficVisit;
use App\Models\User;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\AnalyticsVisitRow;
use App\Support\Analytics\Funnels\FunnelAudience;
use App\Support\Analytics\Funnels\FunnelCrowd;
use App\Support\Analytics\Funnels\FunnelCrowdList;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelSplit;
use App\Support\Analytics\JourneyTimeline;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use stdClass;

/**
 * The people of a step of a funnel (Growth → Analytics → Funnels → a step):
 *
 *  - split()  who they are: how many of each source, device, country and
 *             landing page got to every step, and how many went no further —
 *             in one read, for every step at once;
 *  - crowd()  the list: which people, the latest first, no more than MOST —
 *             a number and a moment each, so it can be kept whole;
 *  - page()   what one page of the list shows, read for those people alone;
 *  - find()   whoever a visitor_… or user_… ID names, when they are among
 *             them.
 *
 * A person is one row of FunnelQuery::people(), so the list and the figures
 * can't tell a different story. Read-only; every value bound.
 */
final class FunnelPeopleQuery implements RawSqlPersistenceBoundary
{
    /** The most people a list holds, the latest: a page further than that is asked for by a day, a source or a country. */
    public const int MOST = 100_000;

    /** The most people an ID finds, and accounts it is looked for as: the first digits of a browser's can be several's, one browser several members'. */
    private const int MOST_FOUND = 10;

    /** @var list<string> what a split and a list are told apart by, as Analytics' own rows of the visits name it */
    private const array BY = ['source_key', 'device', 'country', 'landing_key'];

    public function __construct(private readonly FunnelQuery $funnels, private readonly AnalyticsRollupGate $gate) {}

    /** Null until the moments can be read. */
    public function split(FunnelDefinition $funnel, AnalyticsPeriod $period): ?FunnelSplit
    {
        if (! $this->gate->readsMoments()) {
            return null;
        }

        $steps = range(1, count($funnel->steps));
        $counts = array_map(fn (int $step): string => "SUM(CASE WHEN a.depth >= {$step} THEN 1 ELSE 0 END) AS people_{$step}, SUM(CASE WHEN a.settled >= {$step} THEN 1 ELSE 0 END) AS settled_{$step}, SUM(CASE WHEN a.depth = {$step} AND a.still_open = 0 THEN 1 ELSE 0 END) AS stopped_{$step}", $steps);
        $columns = array_map(fn (string $column): string => 'a.'.$column, self::BY);
        $rows = AnalyticsMoment::query()
            ->fromSub($this->funnels->people($funnel, $period, self::BY), 'a')
            ->groupBy($columns)
            ->select($columns)
            ->selectRaw(implode(', ', $counts), [])
            ->toBase()
            ->cursor();

        return FunnelSplit::of(count($funnel->steps), $rows->map(fn (object $row): array => (array) $row));
    }

    /**
     * Null until the moments can be read.
     *
     * @param  int  $most  the most it holds, MOST at most
     */
    public function crowd(FunnelDefinition $funnel, AnalyticsPeriod $period, FunnelCrowd $crowd, int $most = self::MOST): ?FunnelCrowdList
    {
        if (! $this->gate->readsMoments()) {
            return null;
        }

        $most = min($most, self::MOST);
        $people = $this->of($this->funnels->people($funnel, $period, self::BY), $crowd)
            ->select('c.id', 'c.last_at')
            ->orderByDesc('c.last_at')
            ->orderByDesc('c.id')
            ->limit($most + 1)
            ->toBase()
            ->cursor();

        return FunnelCrowdList::of($people->map(fn (object $person): array => [(int) $person->id, (int) $person->last_at]), $most);
    }

    /**
     * @param  int  $page  from 1
     * @return list<array{journey: string|null, visitor: string|null, user: int|null, visit: array<string, mixed>|null, started: CarbonImmutable, last: CarbonImmutable}>
     */
    public function page(FunnelCrowdList $list, int $page): array
    {
        return $this->read($list->page($page));
    }

    /**
     * @param  array{kind: 'visitor', value: string}|array{kind: 'user', value: int}  $id  as JourneyTimeline::read() reads it
     * @return list<array{journey: string|null, visitor: string|null, user: int|null, visit: array<string, mixed>|null, started: CarbonImmutable, last: CarbonImmutable}>
     */
    public function find(FunnelDefinition $funnel, AnalyticsPeriod $period, FunnelCrowd $crowd, array $id): array
    {
        if (! $this->gate->readsMoments()) {
            return [];
        }

        $numbers = $this->numbersOf($id['kind'] === 'user' ? $this->standing([(int) $id['value']]) : $this->membersOf((string) $id['value']));
        $persons = [...array_map(fn (int $number): array => [$number, $number], array_values($numbers)), ...($id['kind'] === 'visitor' ? [self::browsers((string) $id['value'])] : [])];

        if ($persons === []) {
            return [];
        }

        $people = $this->of($this->funnels->people($funnel, $period, self::BY, $persons), $crowd)
            ->select('c.id', 'c.last_at')->orderByDesc('c.last_at')->orderByDesc('c.id')->limit(self::MOST_FOUND)->toBase()->get();

        return $this->read(array_values($people->map(fn (object $person): array => [(int) $person->id, (int) $person->last_at])->all()), $numbers);
    }

    /**
     * Those of the people who are of the crowd.
     *
     * @param  Builder<AnalyticsMoment>  $people
     * @return Builder<AnalyticsMoment>
     */
    private function of(Builder $people, FunnelCrowd $crowd): Builder
    {
        // Whoever is on the way again, by an attempt that still has time, stopped nowhere: the figures count them among who may still go on.
        $crowd->stopped
            ? $people->where('c.depth', $crowd->step)->where('c.still_open', 0)
            : $people->where('c.depth', '>=', $crowd->step);

        foreach (['source_key' => $crowd->source, 'device' => $crowd->device, 'country' => $crowd->country] as $column => $value) {
            match ($value) {
                null => $people,
                FunnelCrowd::UNKNOWN => $people->whereNull('c.'.$column),
                default => $people->where('c.'.$column, $value),
            };
        }

        if ($crowd->landing !== null) {
            FunnelAudience::landedOn($people, 'c.landing_key', $crowd->landing);
        }

        if ($crowd->day !== null) {
            $day = CarbonImmutable::parse($crowd->day, 'UTC')->startOfDay();
            $people->whereBetween('c.last_at', [$day->getTimestamp(), $day->endOfDay()->getTimestamp()]);
        }

        return $people;
    }

    /**
     * The numbers of all the browsers whose hash begins as given, from the
     * first to the last: a range, which every engine's index serves, where a
     * pattern would not.
     *
     * @return array{0: int, 1: int}
     */
    private static function browsers(string $digits): array
    {
        $digits = substr($digits, 0, 16);

        return [AnalyticsVisitRow::key(str_pad($digits, 16, '0')), AnalyticsVisitRow::key(str_pad($digits, 16, 'f'))];
    }

    /**
     * The members who signed in with a browser whose hash begins as given,
     * the latest to.
     *
     * @return list<int>
     */
    private function membersOf(string $digits): array
    {
        return array_values(AccountBrowser::query()->where('visitor_hash', '>=', str_pad($digits, 64, '0'))->where('visitor_hash', '<=', str_pad($digits, 64, 'f'))
            ->groupBy('user_id')->select('user_id')->selectRaw('MAX(linked_at) AS last_linked_at', [])
            ->orderByDesc('last_linked_at')->orderByDesc('user_id')->limit(self::MOST_FOUND)->toBase()->pluck('user_id')->map(fn (mixed $user): int => (int) $user)->all());
    }

    /**
     * Those of the accounts nobody deleted: a deleted one's ID leads to
     * nothing it did.
     *
     * @param  list<int>  $users
     * @return list<int>
     */
    private function standing(array $users): array
    {
        return array_values(User::query()->withoutTombstoned()->whereKey($users)->pluck('id')->map(fn (mixed $user): int => (int) $user)->all());
    }

    /**
     * @param  list<int>  $users
     * @return array<int, int> the number each is known by, by the account's ID
     */
    private function numbersOf(array $users): array
    {
        $kept = $users === [] ? [] : AccountAttribution::query()->whereIn('user_id', $users)->whereNotNull('person_key')->pluck('person_key', 'user_id')->all();
        $numbers = [];

        foreach ($users as $user) {
            $numbers[$user] = (int) ($kept[$user] ?? AnalyticsVisitRow::keyOfAccount($user));
        }

        return $numbers;
    }

    /**
     * What a row of the list shows of each: the ID their journey opens by —
     * the member's, or the browser's; none of who can't be told —, both, the
     * visit their attempt began on, when it began and the last step of it
     * (FunnelQuery::people()). In the order given, whoever is no longer there
     * left out.
     *
     * @param  list<array{0: int, 1: int}>  $people  the moment each attempt began with, and the last step's
     * @param  array<int, int>  $known  the number of each account already known to be among them, by its ID
     * @return list<array{journey: string|null, visitor: string|null, user: int|null, visit: array<string, mixed>|null, started: CarbonImmutable, last: CarbonImmutable}>
     */
    private function read(array $people, array $known = []): array
    {
        $moments = AnalyticsMoment::query()->whereKey(array_column($people, 0))->toBase()->get(['id', 'person_key', 'visit_id', 'happened_at'])->keyBy('id');
        $on = $this->visitsOf($moments);
        $visits = AnalyticsVisit::query()->whereKey(array_values(array_unique([...$moments->pluck('visit_id')->filter()->all(), ...$on])))->toBase()
            ->get(['id', 'visitor_key', 'source_key', 'campaign_key', 'device', 'country', 'city', 'landing_key', 'landing_post_id'])->keyBy('id');
        $names = $this->names(array_map(fn (int $visit): ?object => $visits->get($visit), $on) + array_fill_keys($moments->pluck('person_key')->map(fn (mixed $person): int => (int) $person)->all(), null), $known);
        $rows = [];

        foreach ($people as [$id, $last]) {
            $moment = $moments->get($id);

            if ($moment === null) {
                continue;
            }

            $visit = $visits->get($moment->visit_id);
            $rows[] = [
                ...$names[(int) $moment->person_key],
                'visit' => $visit === null ? null : array_diff_key((array) $visit, ['visitor_key' => true]),
                'started' => CarbonImmutable::createFromTimestampUTC((int) $moment->happened_at),
                'last' => CarbonImmutable::createFromTimestampUTC($last),
            ];
        }

        return $rows;
    }

    /**
     * A visit of each person, to tell who they are by: the one the attempt
     * began on, or, when it began on none — a member's medal, a vote long
     * after anything else —, the last recorded of theirs: any of them tells
     * the same person, and the last is there the longest.
     *
     * @param  Collection<array-key, stdClass>  $moments
     * @return array<int, int> its ID, by the person's number
     */
    private function visitsOf(Collection $moments): array
    {
        $on = [];

        foreach ($moments as $moment) {
            $on[(int) $moment->person_key] ??= $moment->visit_id === null ? null : (int) $moment->visit_id;
        }

        $without = array_keys($on, null, true);
        $latest = $without === [] ? [] : AnalyticsMoment::query()->whereIn('person_key', $without)->whereNotNull('visit_id')
            ->groupBy('person_key')->select('person_key')->selectRaw('MAX(visit_id) AS visit_id', [])->toBase()->pluck('visit_id', 'person_key')->all();

        return array_map(intval(...), array_filter($on) + $latest);
    }

    /**
     * Who each person is. A number is the browser's that has it, the
     * account's that keeps it, or, of a member no sign-up is recorded of, the
     * one made of the ID of an account that signed in with the browser. A
     * deleted account's names neither it nor the browser it had, only the new
     * name the browser was given, once the number is the browser's. The
     * journey of one of the site's own opens by the browser's ID alone.
     *
     * @param  array<int, object|null>  $people  a visit of each, by their number
     * @param  array<int, int>  $known  the number of each account already known to be among them, by its ID
     * @return array<int, array{journey: string|null, visitor: string|null, user: int|null}>
     */
    private function names(array $people, array $known): array
    {
        $users = $browsers = [];

        foreach (AccountAttribution::query()->whereIn('person_key', array_keys($people))->toBase()->get(['user_id', 'person_key', 'visitor_hash']) as $account) {
            $person = (int) $account->person_key;
            $users[$person] = (int) $account->user_id;
            $browsers[$person] = $account->visitor_hash !== null && AnalyticsVisitRow::key((string) $account->visitor_hash) === $person;
        }

        $users += array_flip($known);
        $on = array_filter($people, fn (?object $visit, int $person): bool => $visit !== null && ! isset($users[$person]) && (int) $visit->visitor_key !== $person, ARRAY_FILTER_USE_BOTH);
        $hashes = $on === [] ? [] : TrafficVisit::query()->whereKey(array_values(array_map(fn (object $visit): int => (int) $visit->id, $on)))->distinct()->pluck('visitor_hash')->all();

        foreach ($hashes === [] ? [] : AccountBrowser::query()->whereIn('visitor_hash', $hashes)->distinct()->pluck('user_id') as $user) {
            $users[AnalyticsVisitRow::keyOfAccount((int) $user)] ??= (int) $user;
        }

        $roles = $users === [] ? [] : User::query()->withoutTombstoned()->whereKey(array_values(array_unique($users)))->toBase()->pluck('role', 'id')->all();
        $names = [];

        foreach ($people as $person => $visit) {
            $user = $users[$person] ?? null;
            $role = $user === null ? null : ($roles[$user] ?? null);
            $browser = $user === null ? $visit !== null && (int) $visit->visitor_key === $person : $role !== null && ($browsers[$person] ?? false);
            $visitor = $browser ? JourneyTimeline::visitorId(AnalyticsVisitRow::hashOfKey($person)) : null;
            $names[$person] = ['journey' => $role === UserRole::User->value ? JourneyTimeline::userId((int) $user) : $visitor, 'visitor' => $visitor, 'user' => $role === null ? null : $user];
        }

        return $names;
    }
}
