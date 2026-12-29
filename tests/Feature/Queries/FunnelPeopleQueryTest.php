<?php

use App\Actions\Profile\AnonymizeUserAccountAction;
use App\Enums\AnalyticsStep;
use App\Enums\FunnelOrder;
use App\Enums\FunnelStepType;
use App\Enums\FunnelWindow;
use App\Enums\UserRole;
use App\Models\AccountAttribution;
use App\Models\AccountBrowser;
use App\Models\AnalyticsRollupState;
use App\Models\TrafficVisit;
use App\Models\User;
use App\Queries\Analytics\FunnelPeopleQuery;
use App\Queries\Analytics\FunnelQuery;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\AnalyticsVisitRow;
use App\Support\Analytics\Funnels\FunnelCrowd;
use App\Support\Analytics\Funnels\FunnelCrowdList;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelSplit;
use App\Support\Analytics\Funnels\FunnelStep;
use App\Support\Analytics\JourneyTimeline;
use Carbon\CarbonImmutable;

/*
 * The people of a step of a funnel: who stopped there and who got there, by
 * source, device, country and landing page, the latest first, a page at a
 * time, and one of them by the ID their journey opens by — the very people
 * the funnel counts.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00:00'));
    readMoments();
});

/** Landed, opened a post, voted: the funnel every list here is of. */
function postFunnel(): FunnelDefinition
{
    return new FunnelDefinition(array_map(FunnelStep::of(...), [FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::Voted]), window: FunnelWindow::Day);
}

function november(): AnalyticsPeriod
{
    return AnalyticsPeriod::read(null, '2026-11-01', '2026-11-30', CarbonImmutable::now(), 400, 93);
}

/** A browser that landed at “day hour:minute” of November 2026 and did as many of the funnel's other steps as told, a minute apart; whose it is told. */
function lander(string $browser, string $at, int $steps = 1, array $visit = [], ?int $person = null): TrafficVisit
{
    return cameAndDid($browser, $at, array_slice([AnalyticsStep::Arrived, AnalyticsStep::PostOpened, AnalyticsStep::GuestVoted], 0, $steps), 1, $visit, $person);
}

/** @return list<string|null> the IDs of a page of the list */
function crowdOf(FunnelCrowd $crowd, int $page = 1): array
{
    $people = app(FunnelPeopleQuery::class);

    return array_column($people->page($people->crowd(postFunnel(), november(), $crowd) ?? throw new RuntimeException('The moments are not read.'), $page), 'journey');
}

it('lists who stopped after a step, the latest first, and leaves out who may still go on', function () {
    lander('ann', '02 10:00', 1);
    lander('bob', '03 10:00', 2);
    lander('cid', '04 10:00', 1);
    lander('dan', '05 10:00', 3);
    // Landed today: may still open a post.
    lander('eve', '30 11:00', 1);
    // Stopped once, and is on the way again.
    lander('fay', '06 10:00', 1);
    lander('fay', '30 11:30', 2);
    fillAnalyticsRollup();

    expect(crowdOf(new FunnelCrowd(1)))->toBe([visitorOf('cid'), visitorOf('ann')])
        ->and(crowdOf(new FunnelCrowd(2)))->toBe([visitorOf('bob')])
        ->and(crowdOf(new FunnelCrowd(3, stopped: false)))->toBe([visitorOf('dan')])
        ->and(crowdOf(new FunnelCrowd(2, stopped: false)))->toBe([visitorOf('fay'), visitorOf('dan'), visitorOf('bob')])
        ->and(crowdOf(new FunnelCrowd(1, stopped: false)))->toHaveCount(6);
});

it('narrows the list by the visit the attempt began on, and by the day of the last step', function (array $by, array $who) {
    lander('ann', '02 10:00', 1, ['source_key' => 'google:organic', 'device' => 'mobile', 'country' => 'DE', 'landing_key' => 'feed']);
    lander('bob', '03 10:00', 1, ['source_key' => 'paid:3', 'device' => 'desktop', 'country' => 'US', 'landing_key' => 'posts.show']);
    lander('cid', '04 00:00', 1, ['source_key' => 'direct', 'country' => null, 'landing_key' => 'games.play:3:11']);
    lander('dan', '04 23:59', 1, ['source_key' => 'direct', 'country' => 'DE', 'landing_key' => 'games.result:3']);
    lander('eve', '05 00:00', 1, ['source_key' => 'direct', 'country' => 'DE', 'landing_key' => null]);
    fillAnalyticsRollup();

    expect(crowdOf(new FunnelCrowd(1, ...$by)))->toBe(array_map(visitorOf(...), $who));
})->with([
    'a source' => [['source' => 'google:organic'], ['ann']],
    'a device' => [['device' => 'desktop'], ['bob']],
    'a country' => [['country' => 'DE'], ['eve', 'dan', 'ann']],
    'a country not known' => [['country' => FunnelCrowd::UNKNOWN], ['cid']],
    'the feed' => [['landing' => 'feed'], ['ann']],
    'a post' => [['landing' => 'post'], ['bob']],
    'a game' => [['landing' => 'game'], ['dan', 'cid']],
    'elsewhere' => [['landing' => 'other'], ['eve']],
    'a day' => [['day' => '2026-11-04'], ['dan', 'cid']],
    'a day and a country' => [['day' => '2026-11-04', 'country' => 'DE'], ['dan']],
    'nobody' => [['source' => 'paid:3', 'country' => 'DE'], []],
]);

it('tells who the people of every step are, the numbers those of the funnel and of each list', function () {
    $visits = [['google:organic', 'mobile', 'DE', 'feed'], ['google:organic', 'desktop', 'US', 'posts.show'], ['paid:3', 'mobile', 'DE', 'posts.show'], ['paid:3', 'mobile', null, 'games.play:3:11'], ['direct', 'desktop', 'US', 'games.result:3']];
    mt_srand(7);

    for ($n = 0; $n < 40; $n++) {
        [$source, $device, $country, $landing] = $visits[mt_rand(0, 4)];
        // Some of them today, with time left.
        lander('p'.$n, (mt_rand(0, 4) === 0 ? 30 : mt_rand(10, 25)).' 0'.mt_rand(0, 9).':'.mt_rand(10, 59), mt_rand(1, 3), ['source_key' => $source, 'device' => $device, 'country' => $country, 'landing_key' => $landing]);
    }

    fillAnalyticsRollup();
    $people = app(FunnelPeopleQuery::class);
    $figures = app(FunnelQuery::class)->figures(postFunnel(), november());
    $kept = json_decode(json_encode($people->split(postFunnel(), november())->toArray()), true);
    $split = FunnelSplit::fromArray($kept);
    $list = fn (FunnelCrowd $crowd): int => $people->crowd(postFunnel(), november(), $crowd)->count();
    $as = ['source' => fn (string $value): array => ['source' => $value], 'device' => fn (string $value): array => ['device' => $value], 'country' => fn (string $value): array => ['country' => $value], 'landing' => fn (string $value): array => ['landing' => $value]];

    foreach ([1, 2, 3] as $step) {
        expect($split->count($step, stopped: false))->toBe($figures->people[$step - 1])->toBe($list(new FunnelCrowd($step, stopped: false)))
            ->and($split->count($step, stopped: true))->toBe($list(new FunnelCrowd($step)));

        foreach (FunnelSplit::BY as $dimension) {
            foreach ([true, false] as $stopped) {
                $rows = $split->by($dimension, $step, $stopped);
                expect(array_sum(array_column($rows, 'count')))->toBe($split->count($step, $stopped))
                    ->and(array_column($rows, 'count'))->toBe(collect($rows)->pluck('count')->sortDesc()->values()->all());

                foreach ($rows as $value => $row) {
                    expect($row['count'])->toBe($list(new FunnelCrowd($step, $stopped, ...$as[$dimension]((string) $value))));
                }

                expect(array_sum(array_column($rows, 'of')))->toBeLessThanOrEqual($figures->settled[$stopped ? $step - 1 : 0]);
            }
        }
    }

    expect($split->count(3, stopped: true))->toBeGreaterThan(0)
        ->and($split->by('country', 1, false))->toHaveKey(FunnelCrowd::UNKNOWN);
});

it('gives of how many each number is: of who got to the step and had their time, or of who entered', function () {
    lander('ann', '02 10:00', 1, ['country' => 'DE']);
    lander('bob', '02 11:00', 2, ['country' => 'DE']);
    lander('cid', '02 12:00', 3, ['country' => 'DE']);
    lander('dan', '02 13:00', 1, ['country' => 'US']);
    lander('eve', '30 11:00', 1, ['country' => 'DE']);
    fillAnalyticsRollup();
    $split = app(FunnelPeopleQuery::class)->split(postFunnel(), november());

    expect($split->by('country', 1, true))->toBe(['DE' => ['count' => 1, 'over' => 1, 'of' => 3], 'US' => ['count' => 1, 'over' => 1, 'of' => 1]])
        ->and($split->by('country', 2, true))->toBe(['DE' => ['count' => 1, 'over' => 1, 'of' => 2]])
        ->and($split->by('country', 3, false))->toBe(['DE' => ['count' => 1, 'over' => 1, 'of' => 3]])
        // Eve still has time: neither stopped nor counted in a share.
        ->and($split->share(1, true))->toBe(['over' => 2, 'of' => 4])
        ->and(array_map($split->stillHaveTime(...), [1, 2, 3]))->toBe([1, 0, 0]);
});

it('counts whoever came back as the funnel does: with time left, and in its share of those who didn’t go on', function () {
    foreach (range(1, 10) as $person) {
        lander('early-'.$person, '02 10:'.($person + 10), $person <= 4 ? 2 : 1);
    }

    // Five who had left came back today, two of them opening a post; one is new.
    foreach (range(1, 5) as $person) {
        lander('back-'.$person, '03 10:'.($person + 10));
        lander('back-'.$person, '30 10:'.($person + 10), $person <= 2 ? 2 : 1);
    }

    lander('new', '30 11:00');
    fillAnalyticsRollup();
    $figures = app(FunnelQuery::class)->figures(postFunnel(), november());
    $split = app(FunnelPeopleQuery::class)->split(postFunnel(), november());

    expect($split->stillHaveTime(1))->toBe(4)->toBe($figures->waiting[1])
        ->and($split->count(1, stopped: true))->toBe(6)->toBe(count(crowdOf(new FunnelCrowd(1))))
        // Of fifteen whose time is over, four went on then.
        ->and($split->share(1, true))->toBe(['over' => 11, 'of' => 15])->toBe(['over' => $figures->settled[0] - $figures->settled[1], 'of' => $figures->settled[0]])
        ->and($split->count(1, false))->toBe($split->count(2, false) + $split->count(1, true) + $split->stillHaveTime(1));
});

it('shows a page at a time of a list kept, everyone on one page', function () {
    $people = [];

    // Seven at each minute, over the end of a page too: of one minute, the last written first.
    for ($n = 0; $n < 120; $n++) {
        lander('p'.$n, CarbonImmutable::parse('2026-11-02 00:00:00')->addMinutes(intdiv($n, 7))->format('d H:i'));
        array_unshift($people, visitorOf('p'.$n));
    }

    fillAnalyticsRollup();
    $query = app(FunnelPeopleQuery::class);
    $list = FunnelCrowdList::fromArray(json_decode(json_encode($query->crowd(postFunnel(), november(), new FunnelCrowd(1))->toArray()), true));
    $page = fn (int $page): array => array_column($query->page($list, $page), 'journey');

    expect($list->count())->toBe(120)->and($list->pages())->toBe(3)->and($list->more)->toBeFalse()
        ->and([...$page(1), ...$page(2), ...$page(3)])->toBe($people)
        ->and($page(1))->toHaveCount(50)
        ->and($page(9))->toBe($page(3))->and($page(0))->toBe($page(1));
});

it('names a guest by their browser and a member by their account, with the visit their attempt began on', function () {
    lander('ann', '02 10:00', 2, ['source_key' => 'paid:3', 'campaign_key' => 'paid:31', 'device' => 'mobile', 'country' => 'DE', 'city' => 'Berlin', 'landing_key' => 'posts.show', 'landing_post_id' => 7]);
    // Signed up in the browser: the number is the browser's.
    $bob = memberOf('bob', '2026-11-03 09:00:00');
    AccountAttribution::query()->where('user_id', $bob->id)->update(['person_key' => browserKey('bob')]);
    lander('bob', '03 10:00', 2);
    // Known by a browser with no sign-up recorded: the number is made of the account's id.
    $cid = User::factory()->create();
    linkBrowser($cid, 'cid', '2026-11-04 09:00:00');
    lander('cid', '04 10:00', 2, person: AnalyticsVisitRow::keyOfAccount($cid->id));
    fillAnalyticsRollup();
    $query = app(FunnelPeopleQuery::class);
    [$third, $second, $first] = $query->page($query->crowd(postFunnel(), november(), new FunnelCrowd(2)), 1);

    expect($first)->toMatchArray(['journey' => visitorOf('ann'), 'visitor' => visitorOf('ann'), 'user' => null])
        ->and($first['visit'])->toMatchArray(['source_key' => 'paid:3', 'campaign_key' => 'paid:31', 'device' => 'mobile', 'country' => 'DE', 'city' => 'Berlin', 'landing_key' => 'posts.show', 'landing_post_id' => 7])->not->toHaveKey('visitor_key')
        ->and($first['started'])->toEqual(CarbonImmutable::parse('2026-11-02 10:00:00'))->and($first['last'])->toEqual(CarbonImmutable::parse('2026-11-02 10:01:00'))
        ->and($second)->toMatchArray(['journey' => 'user_'.$bob->id, 'visitor' => visitorOf('bob'), 'user' => $bob->id])
        ->and($third)->toMatchArray(['journey' => 'user_'.$cid->id, 'visitor' => null, 'user' => $cid->id]);
});

it('finds one person by the ID of their browser, of another they signed in with, or of their account', function () {
    lander('ann', '02 10:00');
    $bob = memberOf('bob', '2026-11-03 09:00:00');
    AccountAttribution::query()->where('user_id', $bob->id)->update(['person_key' => browserKey('bob')]);
    linkBrowser($bob, 'phone', '2026-11-03 12:00:00');
    lander('bob', '03 10:00');
    $cid = User::factory()->create();
    linkBrowser($cid, 'cid', '2026-11-04 09:00:00');
    lander('cid', '04 10:00', 2, person: AnalyticsVisitRow::keyOfAccount($cid->id));
    fillAnalyticsRollup();
    $find = fn (string $id, FunnelCrowd $crowd = new FunnelCrowd(1)): array => array_column(app(FunnelPeopleQuery::class)->find(postFunnel(), november(), $crowd, JourneyTimeline::read($id)), 'journey');

    expect($find(visitorOf('ann')))->toBe([visitorOf('ann')])
        ->and($find('visitor_'.hash('sha256', 'ann')))->toBe([visitorOf('ann')])
        ->and($find(visitorOf('bob')))->toBe(['user_'.$bob->id])
        ->and($find(visitorOf('phone')))->toBe(['user_'.$bob->id])
        ->and($find('user_'.$bob->id))->toBe(['user_'.$bob->id])
        ->and($find('user_'.$cid->id, new FunnelCrowd(2)))->toBe(['user_'.$cid->id])
        // Not of the list asked for, or of nobody.
        ->and($find('user_'.$cid->id))->toBe([])
        ->and($find(visitorOf('ann'), new FunnelCrowd(2)))->toBe([])
        ->and($find(visitorOf('zed')))->toBe([])
        ->and($find('user_'.($cid->id + 1)))->toBe([]);
});

it('finds everyone who signed in with a browser, however many other browsers one of them had', function () {
    $digits = str_repeat('a1', 8);
    [$ann, $bob] = User::factory()->count(2)->create()->all();
    AccountBrowser::query()->create(['user_id' => $bob->id, 'visitor_hash' => str_pad($digits, 64, 'f'), 'linked_at' => '2026-11-01 09:00:00']);

    foreach (range(1, 12) as $n) {
        AccountBrowser::query()->create(['user_id' => $ann->id, 'visitor_hash' => str_pad($digits, 64, dechex($n)), 'linked_at' => '2026-11-02 09:00:00']);
    }

    lander('phone', '02 10:00', person: AnalyticsVisitRow::keyOfAccount($bob->id));
    fillAnalyticsRollup();

    expect(array_column(app(FunnelPeopleQuery::class)->find(postFunnel(), november(), new FunnelCrowd(1), JourneyTimeline::read('visitor_'.$digits)), 'last'))->toHaveCount(1);
});

it('names neither the account nor the browser of a member who deleted it, before the next refresh or after', function (bool $refreshed) {
    $ann = memberOf('ann', '2026-11-02 09:00:00');
    AccountAttribution::query()->where('user_id', $ann->id)->update(['person_key' => browserKey('ann')]);
    lander('ann', '02 10:00', visit: ['city' => 'Berlin'], person: $refreshed ? AnalyticsVisitRow::keyOfAccount($ann->id) : null);
    fillAnalyticsRollup();
    $query = app(FunnelPeopleQuery::class);
    $kept = $query->crowd(postFunnel(), november(), new FunnelCrowd(1));
    app(AnonymizeUserAccountAction::class)->execute($ann);

    if ($refreshed) {
        fillAnalyticsRollup();
        AccountAttribution::query()->update(['person_key' => null]);
    }

    $list = $query->crowd(postFunnel(), november(), new FunnelCrowd(1));
    [$person] = $query->page($list, 1);

    // A list kept from before the account was deleted says who they are now, not who they were then.
    expect($query->page($kept, 1))->toEqual([$person]);
    // Counted and listed all the same, at most by the new name the browser was given when the account was deleted.
    expect($person)->toMatchArray(['user' => null, 'journey' => $person['visitor']])->and($person['visitor'])->not->toBe(visitorOf('ann'))
        ->and($person['visitor'] === null)->toBe(! $refreshed)
        ->and($person['visit'])->toMatchArray(['city' => 'Berlin'])
        ->and($query->find(postFunnel(), november(), new FunnelCrowd(1), JourneyTimeline::read('user_'.$ann->id)))->toBe([]);
})->with(['before' => false, 'after' => true]);

/** Voted, then commented: a funnel a member can begin on no visit. */
function talkFunnel(FunnelOrder $order = FunnelOrder::InOrder): FunnelDefinition
{
    return new FunnelDefinition(array_map(FunnelStep::of(...), [FunnelStepType::Voted, FunnelStepType::Commented, FunnelStepType::PostShared]), $order, FunnelWindow::Week);
}

/** One of the steps of talkFunnel() done at “day hour:minute” of November 2026, on the visit given or on none. */
function talked(int $person, AnalyticsStep $step, string $at, ?TrafficVisit $visit = null): void
{
    moment($person, $step, $at, ['subject' => 7, 'visit_id' => $visit?->id, 'session_id' => $visit?->id]);
}

it('tells who began on no visit by another visit of theirs, and lists them as of no source, device or country known', function () {
    // No sign-up recorded of them: the number is made of the account's id.
    $ann = User::factory()->create();
    linkBrowser($ann, 'ann', '2026-11-01 09:00:00');
    talked(AnalyticsVisitRow::keyOfAccount($ann->id), AnalyticsStep::PostVoted, '02 10:00');
    talked(AnalyticsVisitRow::keyOfAccount($ann->id), AnalyticsStep::Commented, '02 11:00', analyticsVisit('ann', ['network_day' => '2026-11-02']));
    talked(browserKey('bob'), AnalyticsStep::PostVoted, '03 10:00');
    talked(browserKey('bob'), AnalyticsStep::PostOpened, '01 10:00', analyticsVisit('bob', ['network_day' => '2026-11-01']));
    // Known by an account alone: the browser they were in is not linked to it.
    $cid = User::factory()->create();
    talked(AnalyticsVisitRow::keyOfAccount($cid->id), AnalyticsStep::PostVoted, '04 10:00');
    talked(AnalyticsVisitRow::keyOfAccount($cid->id), AnalyticsStep::PostOpened, '04 11:00', analyticsVisit('cid', ['network_day' => '2026-11-04']));
    fillAnalyticsRollup();
    $query = app(FunnelPeopleQuery::class);
    $entered = new FunnelCrowd(1, stopped: false);
    $people = $query->page($query->crowd(talkFunnel(), november(), $entered), 1);
    $unknown = FunnelCrowd::UNKNOWN;

    expect(array_column($people, 'journey'))->toBe([null, visitorOf('bob'), 'user_'.$ann->id])
        ->and($people[0])->toMatchArray(['visitor' => null, 'user' => null])
        ->and(array_column($people, 'visit'))->toBe([null, null, null])
        ->and(array_column($query->find(talkFunnel(), november(), $entered, JourneyTimeline::read('user_'.$cid->id)), 'journey'))->toBe(['user_'.$cid->id])
        ->and($query->split(talkFunnel(), november())->by('device', 1, false))->toBe([$unknown => ['count' => 3, 'over' => 3, 'of' => 3]])
        ->and($query->crowd(talkFunnel(), november(), new FunnelCrowd(1, false, $unknown, $unknown, $unknown, 'other'))->count())->toBe(3)
        ->and($query->crowd(talkFunnel(), november(), new FunnelCrowd(1, false, device: 'mobile'))->count())->toBe(0);
});

it('gives a member who shares a browser no ID of the browser, and one of the site’s own the browser’s alone', function () {
    $ann = memberOf('ann', '2026-11-02 08:00:00');
    AccountAttribution::query()->where('user_id', $ann->id)->update(['person_key' => browserKey('ann')]);
    // Signed up in Ann's browser after her: the number is made of the account's id.
    $bob = memberOf('ann', '2026-11-02 09:00:00');
    AccountAttribution::query()->where('user_id', $bob->id)->update(['person_key' => AnalyticsVisitRow::keyOfAccount($bob->id)]);
    $eve = User::factory()->create(['role' => UserRole::Moderator]);
    linkBrowser($eve, 'eve', '2026-11-02 09:00:00');
    $fay = memberOf('fay', '2026-11-02 09:00:00');
    $fay->forceFill(['role' => UserRole::Moderator])->save();
    AccountAttribution::query()->where('user_id', $fay->id)->update(['person_key' => browserKey('fay')]);
    lander('fay', '02 13:00');
    lander('ann', '02 10:00');
    lander('ann', '02 11:00', person: AnalyticsVisitRow::keyOfAccount($bob->id));
    lander('eve', '02 12:00', person: AnalyticsVisitRow::keyOfAccount($eve->id));
    fillAnalyticsRollup();
    $query = app(FunnelPeopleQuery::class);
    [$fourth, $third, $second, $first] = $query->page($query->crowd(postFunnel(), november(), new FunnelCrowd(1)), 1);

    expect($first)->toMatchArray(['journey' => 'user_'.$ann->id, 'visitor' => visitorOf('ann'), 'user' => $ann->id])
        ->and($second)->toMatchArray(['journey' => 'user_'.$bob->id, 'visitor' => null, 'user' => $bob->id])
        ->and($third)->toMatchArray(['journey' => null, 'visitor' => null, 'user' => $eve->id])
        ->and($fourth)->toMatchArray(['journey' => visitorOf('fay'), 'visitor' => visitorOf('fay'), 'user' => $fay->id]);
});

it('dates each person by the last step they did, in any order by the first, and lists them by it', function () {
    [$ann, $bob, $cid] = [browserKey('ann'), browserKey('bob'), browserKey('cid')];
    talked($ann, AnalyticsStep::PostVoted, '02 10:00');
    talked($ann, AnalyticsStep::Commented, '02 11:00');
    talked($ann, AnalyticsStep::PostShared, '05 00:00');
    talked($bob, AnalyticsStep::PostVoted, '03 10:00');
    talked($bob, AnalyticsStep::Commented, '04 23:59');
    talked($cid, AnalyticsStep::PostVoted, '04 00:00');
    fillAnalyticsRollup();
    $query = app(FunnelPeopleQuery::class);
    $on = fn (?string $day, FunnelOrder $order = FunnelOrder::InOrder): array => array_map(
        fn (array $person): string => $person['started']->format('d H:i').' to '.$person['last']->format('d H:i'),
        $query->page($query->crowd(talkFunnel($order), november(), new FunnelCrowd(1, stopped: false, day: $day)), 1),
    );

    expect($on(null))->toBe(['02 10:00 to 05 00:00', '03 10:00 to 04 23:59', '04 00:00 to 04 00:00'])
        ->and($on('2026-11-04'))->toBe(['03 10:00 to 04 23:59', '04 00:00 to 04 00:00'])
        ->and($on('2026-11-05'))->toBe(['02 10:00 to 05 00:00'])
        ->and($on('2026-11-02'))->toBe([])
        ->and($on(null, FunnelOrder::AnyOrder))->toBe(['04 00:00 to 04 00:00', '03 10:00 to 03 10:00', '02 10:00 to 02 10:00'])
        ->and($on('2026-11-02', FunnelOrder::AnyOrder))->toBe(['02 10:00 to 02 10:00']);
});

it('says there are more people than a list holds, the latest of them on it', function () {
    foreach (['ann', 'bob', 'cid'] as $minute => $browser) {
        lander($browser, '02 10:0'.$minute);
    }

    fillAnalyticsRollup();
    $query = app(FunnelPeopleQuery::class);
    $list = fn (int $most): FunnelCrowdList => $query->crowd(postFunnel(), november(), new FunnelCrowd(1), $most);

    expect($list(2)->more)->toBeTrue()->and($list(3)->more)->toBeFalse()
        // Whatever is asked for, a list never holds more than the most.
        ->and($list(PHP_INT_MAX)->count())->toBe(3)
        ->and(array_column($query->page($list(2), 1), 'journey'))->toBe([visitorOf('cid'), visitorOf('bob')]);
});

it('keeps no more than the most a list holds, and says there are more', function () {
    $list = FunnelCrowdList::of([[9, 90], [8, 80], [7, 70]], 2);

    expect($list->count())->toBe(2)->and($list->more)->toBeTrue()->and($list->page(1))->toBe([[9, 90], [8, 80]])
        ->and(FunnelCrowdList::of([[9, 90], [8, 80]], 2)->more)->toBeFalse()
        ->and(FunnelCrowdList::of([], 2)->page(1))->toBe([])->and(FunnelCrowdList::of([], 2)->pages())->toBe(1);
});

it('keeps bigger numbers than a list has ever had', function () {
    expect(FunnelCrowdList::of([[PHP_INT_MAX, 4_294_967_295]], 5)->page(1))->toBe([[PHP_INT_MAX, 4_294_967_295]]);
});

it('says nothing until the moments can be read', function () {
    AnalyticsRollupState::current()->forceFill(['moments_filled_at' => null])->save();
    $people = app(FunnelPeopleQuery::class);

    expect($people->split(postFunnel(), november()))->toBeNull()
        ->and($people->crowd(postFunnel(), november(), new FunnelCrowd(1)))->toBeNull()
        ->and($people->find(postFunnel(), november(), new FunnelCrowd(1), ['kind' => 'user', 'value' => 1]))->toBe([]);
});
