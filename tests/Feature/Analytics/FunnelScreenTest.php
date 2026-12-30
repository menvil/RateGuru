<?php

use App\Enums\AnalyticsStep;
use App\Enums\BuiltInGoal;
use App\Enums\FunnelStepType;
use App\Enums\FunnelWindow;
use App\Enums\TrafficDevice;
use App\Enums\UserRole;
use App\Filament\Pages\Analytics\FunnelReadings;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Livewire\Admin\FunnelList;
use App\Livewire\Admin\FunnelScreen;
use App\Models\AnalyticsRollupState;
use App\Models\Funnel;
use App\Models\GameVersion;
use App\Models\ProjectSettings;
use App\Models\TrafficCampaign;
use App\Models\TrafficSource;
use App\Models\User;
use App\Queries\Analytics\FunnelQuery;
use App\Support\Analytics\Funnels\FunnelStep;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;

/*
 * Analytics → Funnels, one funnel: opened from the list and named in the
 * address; its figures read a few at a time after it is drawn; the steps
 * beside the period before, who entered group by group, what each step cost,
 * and the funnel beside another of the same traffic — each only when asked
 * for or known —; what has to be said for the figures to be read rightly;
 * and the funnel archived and deleted from its own screen.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00:00'));
    config(['analytics.funnels.enabled' => true, 'analytics.row_min_denominator' => 3]);
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

/** So many people who landed on a day of November 2026, so many of them opening a post five minutes later and so many signing up ten minutes after that; each on a visit of their own, as given. */
function walkedIn(string $name, int $landed, int $opened = 0, int $signedUp = 0, string $day = '10', array $visit = []): void
{
    for ($person = 1; $person <= $landed; $person++) {
        $key = browserKey($name.$person);
        $entry = analyticsVisit($name.$person, ['network_day' => '2026-11-'.$day, 'landing_key' => 'feed', ...$visit]);
        $on = ['visit_id' => $entry->id, 'session_id' => $entry->id];
        moment($key, AnalyticsStep::Arrived, $day.' 10:00', $on);

        if ($person <= $opened) {
            moment($key, AnalyticsStep::PostOpened, $day.' 10:05', [...$on, 'subject' => 7]);
        }

        if ($person <= $signedUp) {
            moment($key, AnalyticsStep::SignedUp, $day.' 10:15', $on);
        }
    }
}

/** The screen of a funnel over 8–14 November, its figures not read yet. */
function funnelScreen(Funnel $funnel, array $with = []): mixed
{
    readMoments();

    return Livewire::test(FunnelScreen::class, ['funnelId' => $funnel->id, 'period' => '', 'from' => '2026-11-08', 'to' => '2026-11-14', ...$with]);
}

/** Every figure of the screen read, as the browser asks for them one request after another. */
function readFunnelScreen(mixed $screen): mixed
{
    for ($requests = 0; $screen->viewData('waiting') > 0; $requests++) {
        expect($requests)->toBeLessThan(20);
        $screen->call('readNext');
    }

    return $screen;
}

it('opens from the list, named in the address with what is looked at in it', function () {
    readMoments();
    $mine = keptFunnel('Mine');
    $other = keptFunnel('Other');
    $page = fn (array $query): mixed => Livewire::withQueryParams(['tab' => 'funnels', ...$query])->test(GrowthAnalyticsPage::class)->call('load');
    $shown = fn (mixed $page): array => array_intersect_key($page->viewData('data'), ['funnel' => 1, 'split' => 1, 'with' => 1, 'traffic' => 1, 'over' => 1, 'before' => 1, 'inside' => 1]);
    $none = ['funnel' => '', 'split' => '', 'with' => '', 'traffic' => '', 'over' => false, 'before' => false, 'inside' => ''];

    $opened = $page([])->assertSeeLivewire(FunnelList::class)->assertDontSeeLivewire(FunnelScreen::class)
        ->dispatch('open-funnel', id: (string) $mine->id)->assertSeeLivewire(FunnelScreen::class)->assertDontSeeLivewire(FunnelList::class)
        ->dispatch('look-at-funnel', split: 'device')->dispatch('look-at-funnel', before: '1')->dispatch('look-at-funnel', with: (string) $other->id)->dispatch('look-at-funnel', traffic: 'paid', over: '1');
    expect($shown($opened))->toBe(['funnel' => (string) $mine->id, 'split' => 'device', 'with' => (string) $other->id, 'traffic' => 'paid', 'over' => true, 'before' => true, 'inside' => '']);

    // The other one put away, how both were looked at goes with it.
    expect($shown($opened->dispatch('look-at-funnel', with: '')))->toBe([...$none, 'funnel' => (string) $mine->id, 'split' => 'device', 'before' => true]);

    // Another one opens with nothing of the first looked at; none is the list again.
    expect($shown($opened->dispatch('open-funnel', id: $other->id)))->toBe([...$none, 'funnel' => (string) $other->id]);
    $opened->dispatch('open-funnel', id: '')->assertSeeLivewire(FunnelList::class);

    expect($shown($page(['funnel' => (string) $mine->id, 'split' => 'weather', 'with' => (string) $mine->id, 'traffic' => 'paid', 'over' => '1', 'before' => 'yes'])))->toBe([...$none, 'funnel' => (string) $mine->id])
        ->and($shown($page(['funnel' => '999999', 'split' => 'device', 'before' => '1'])))->toBe($none)
        ->and($shown($page(['funnel' => (string) $mine->id, 'with' => '999999', 'traffic' => 'paid', 'over' => '1'])))->toBe([...$none, 'funnel' => (string) $mine->id])
        ->and($shown($page(['funnel' => (string) $mine->id, 'with' => (string) $other->id, 'traffic' => 'stolen', 'over' => ['x']])))->toBe([...$none, 'funnel' => (string) $mine->id, 'with' => (string) $other->id])
        ->and($page(['tab' => 'overview', 'funnel' => (string) $mine->id])->get('funnel'))->toBe('');
});

it('shows the funnel just saved, or stays on it', function () {
    readMoments();
    $mine = keptFunnel('Mine');
    $page = Livewire::withQueryParams(['tab' => 'funnels', 'build' => 'new'])->test(GrowthAnalyticsPage::class)->call('load')
        ->dispatch('funnel-saved', message: '“Mine” saved', id: $mine->id)
        ->assertSet('build', '')->assertSet('funnel', (string) $mine->id)->assertDispatched('rg-admin-toast', message: '“Mine” saved');

    // Edited from its own screen, it keeps what was being looked at.
    $page->dispatch('look-at-funnel', split: 'country')->dispatch('build-funnel', what: (string) $mine->id)->dispatch('funnel-saved', message: 'Saved', id: $mine->id)
        ->assertSet('funnel', (string) $mine->id)->assertSet('split', 'country')->assertDispatched('funnels-changed');
});

it('counts the steps after it is drawn, and says where most are lost', function () {
    walkedIn('nov', 10, 6, 5);
    $screen = funnelScreen(keptFunnel('To an account'))->assertSee(['To an account', 'In this order', 'Within 7 days', 'Everyone', 'Counting…'])->assertViewHas('now', null);
    $steps = readFunnelScreen($screen)->assertDontSee('Counting…')->viewData('steps');

    expect(array_column($steps, 'people'))->toBe(['10', '6', '5'])
        ->and(array_column($steps, 'width'))->toBe([100.0, 60.0, 50.0])
        ->and(array_column($steps, 'kept'))->toBe(['—', '60.0%', '83.3%'])
        ->and(array_column($steps, 'reached'))->toBe(['100%', '60.0%', '50.0%'])
        ->and(array_column($steps, 'after'))->toBe(['Where everyone starts', 'median 5 min after the step before', 'median 10 min after the step before'])
        ->and(array_column($steps, 'lost'))->toBe(['40.0% didn’t go on to “Opened a post”', null, null])
        ->and($screen->viewData('notes'))->toBe([]);
    $screen->assertSeeInOrder(['Entered', '10', 'Got to the end', '5', 'Conversion', '50.0%'])->assertDontSee('Still have time')->assertDontSee('What each step costs');
});

it('keeps those who may still go on apart, and gives no share while all of them may', function () {
    walkedIn('old', 6, 3, 3, '20');
    walkedIn('new', 4, 2, 0, '28');
    $funnel = keptFunnel('To an account');
    $screen = readFunnelScreen(funnelScreen($funnel, ['from' => '2026-11-18', 'to' => '2026-11-30']));

    expect(array_column($screen->viewData('steps'), 'waiting'))->toBe([null, '2 still have time', '4 still have time'])
        ->and(array_column($screen->viewData('steps'), 'waitingWidth'))->toBe([0.0, 20.0, 40.0])
        ->and($screen->viewData('steps')[2]['reached'])->toBe('50.0%')
        ->and(array_column($screen->viewData('notes'), 'text'))->toBe(['4 people entered in the last 7 days and have time left: the hatched part of each bar, not counted as lost. Shares are of the 6 whose time is over.']);

    $early = readFunnelScreen(funnelScreen($funnel, ['from' => '2026-11-27', 'to' => '2026-11-30']))->assertSee('Too early');
    expect(array_column($early->viewData('steps'), 'reached'))->toBe(['100%', 'Too early', 'Too early'])
        ->and($early->viewData('notes')[0]['text'])->toStartWith('Too early for shares');
});

it('sets the period before beside it only when asked', function () {
    walkedIn('nov', 10, 6, 5);
    walkedIn('before', 5, 4, 1, '01');
    $funnel = keptFunnel('To an account');
    expect(readFunnelScreen(funnelScreen($funnel))->viewData('steps')[1]['before'])->toBeNull();

    // Its own figures are kept: only the period before is still to be read.
    $screen = funnelScreen($funnel, ['before' => true]);
    expect($screen->viewData('waiting'))->toBe(1);
    readFunnelScreen($screen)->assertSee(['was 5', 'against the previous 7 days', 'The previous 7 days']);

    expect(array_column($screen->viewData('steps'), 'before'))->toBe([
        ['width' => 100.0, 'people' => 'was 5', 'change' => null],
        ['width' => 80.0, 'people' => 'was 4', 'change' => ['text' => '−20.0 pts', 'tone' => 'down']],
        ['width' => 20.0, 'people' => 'was 1', 'change' => ['text' => '+58.3 pts', 'tone' => 'up']],
    ])->and($screen->viewData('changed'))->toBe(['text' => '+30.0 pts', 'tone' => 'up']);

    // All time has nothing before it.
    readFunnelScreen(funnelScreen(keptFunnel('Another'), ['period' => 'all', 'from' => '', 'to' => '', 'before' => true]))->assertViewHas('earlier', null)->assertSee('Nothing earlier is kept');
});

it('says from when on a step was recorded, and compares nothing that was not', function () {
    walkedIn('before', 5, 4, 0, '01');
    walkedIn('nov', 10, 6, 5, '12');
    $screen = readFunnelScreen(funnelScreen(keptFunnel('To an account', attributes: ['definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::SignedUp], FunnelWindow::Visit)->toArray()]), ['before' => true]));

    expect(array_column($screen->viewData('notes'), 'text'))->toBe([
        '“Signed up” was first recorded on 12 Nov 2026. If it could be done before then, those who entered sooner may have done it unrecorded, and from there on the funnel reads low.',
        'Nothing to compare from “Signed up” on: nothing like it was recorded before 12 Nov 2026, so the previous 7 days can’t be counted in full.',
    ])->and(array_column(array_column($screen->viewData('steps'), 'before'), 'people'))->toBe(['was 5', 'was 4', 'not recorded in full'])
        ->and($screen->viewData('changed')['text'])->toBe('—');

    $medal = readFunnelScreen(funnelScreen(keptFunnel('To a medal', [FunnelStepType::Landed, FunnelStepType::MedalEarned])));
    expect($medal->viewData('notes')[0]['text'])->toBe('“Earned a medal: any”: nothing like it was recorded yet, so nobody can have got there.');
});

it('tells from when on a step was recorded by what can be that step as it is narrowed', function (FunnelStep $step, AnalyticsStep $other, AnalyticsStep $itself) {
    moment(browserKey('early'), $other, '01 10:00', ['subject' => 3]);
    moment(browserKey('late'), $itself, '12 10:00', ['subject' => 3]);

    expect(app(FunnelQuery::class)->recordedSince(funnelOf([FunnelStepType::Landed, $step])))->toBe([null, '2026-11-12'])
        ->and(app(FunnelQuery::class)->recordedSince(funnelOf([FunnelStepType::Landed, $step->type])))->toBe([null, '2026-11-01']);
})->with([
    'played again, not left' => [FunnelStep::of(FunnelStepType::AfterResult, ['did' => 'replay']), AnalyticsStep::GameLeft, AnalyticsStep::GameReplayed],
    'answered on a post, not voted' => [FunnelStep::of(FunnelStepType::Voted, ['post' => 3, 'rating' => true]), AnalyticsStep::PostVoted, AnalyticsStep::PostRated],
]);

it('compares nothing with a period before recorded only in part', function () {
    walkedIn('before', 5, 4, 1, '04');
    walkedIn('nov', 10, 6, 5);
    $screen = readFunnelScreen(funnelScreen(keptFunnel('To an account'), ['before' => true]))->assertSeeInOrder(['Entered', '10', 'not recorded in full in the previous 7 days', 'Got to the end', 'not recorded in full in the previous 7 days'])->assertDontSee('was 5');

    expect(array_column(array_column($screen->viewData('steps'), 'before'), 'people'))->toBe(array_fill(0, 3, 'not recorded in full'))
        ->and($screen->viewData('changed')['text'])->toBe('—')
        ->and(array_column($screen->viewData('notes'), 'text'))->toBe(['Nothing to compare from “Landed” on: nothing like it was recorded before 4 Nov 2026, so the previous 7 days can’t be counted in full.']);
});

it('says so when what it is compared with can’t be counted', function () {
    walkedIn('before', 5, 4, 1, '01');
    walkedIn('nov', 10, 6, 5);
    $funnel = keptFunnel('To an account');
    $reads = keptFunnel('Reads a post', [FunnelStepType::Landed, FunnelStepType::PostOpened]);
    readFunnelScreen(funnelScreen($funnel));
    Exceptions::fake();
    $failing = true;
    DB::listen(function (QueryExecuted $query) use (&$failing): void {
        throw_if($failing && str_contains(strtolower($query->sql), 'over ('), new RuntimeException('Too slow'));
    });

    $before = readFunnelScreen(funnelScreen($funnel, ['before' => true]))->assertSee(['The previous 7 days couldn’t be counted', 'Count again'])->assertViewHas('failed', false);
    expect(array_column($before->viewData('steps'), 'people'))->toBe(['10', '6', '5']);

    // Kept already, this funnel's own figures are there; the other's are not.
    $beside = readFunnelScreen(funnelScreen($funnel, ['with' => (string) $reads->id]))->assertSee('Couldn’t be counted');
    expect($beside->viewData('comparison'))->toMatchArray(['failed' => true, 'rows' => null]);

    $failing = false;
    readFunnelScreen($before->call('refreshFigures'))->assertDontSee('couldn’t be counted')->assertSee('was 5');
});

it('shows its figures, compared with nothing, where it can’t be told since when the steps were recorded', function () {
    walkedIn('before', 5, 4, 1, '01');
    walkedIn('nov', 10, 6, 5);
    $funnel = keptFunnel('To an account');
    readFunnelScreen(funnelScreen($funnel, ['before' => true]))->assertSee('was 5');
    Exceptions::fake();
    $failing = true;
    DB::listen(function (QueryExecuted $query) use (&$failing): void {
        throw_if($failing && str_contains($query->sql, 'analytics_moments') && preg_match('/order by .day\W/', $query->sql) === 1, new RuntimeException('Too slow'));
    });

    $screen = funnelScreen($funnel, ['before' => true])->assertSee('The previous 7 days couldn’t be counted')->assertDontSee('was 5')->assertViewHas('notes', []);
    expect(array_column($screen->viewData('steps'), 'people'))->toBe(['10', '6', '5']);
    Exceptions::assertReportedCount(1);

    $failing = false;
    readFunnelScreen($screen->call('refreshFigures'))->assertSee('was 5');
});

it('asks for the figures again once they can be read, though the steps were being brought up to date meanwhile', function () {
    walkedIn('nov', 3, 2, 1);
    $screen = funnelScreen(keptFunnel('To an account'));
    AnalyticsRollupState::query()->update(['moments_filled_at' => null]);
    app()->forgetScopedInstances();
    $screen->call('readNext')->assertSee('being brought up to date')->assertDontSee('Counting…')->assertSee('data-testid="funnel-refresh"', false);

    AnalyticsRollupState::query()->update(['moments_filled_at' => now()]);
    app()->forgetScopedInstances();
    expect(readFunnelScreen($screen->call('refreshFigures'))->viewData('now')->people)->toBe([3, 2, 1]);
});

it('says so when nobody entered', function () {
    walkedIn('nov', 2, day: '20');
    $funnel = keptFunnel('Paid alone', attributes: ['definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::PostOpened], audience: ['traffic' => 'paid'])->toArray()]);

    $screen = readFunnelScreen(funnelScreen($funnel));
    expect($screen->viewData('notes'))->toBe([['tone' => 'info', 'text' => 'Nobody did the first step, “Landed”, in these days among those the funnel lets in. Choose a longer period, or let more people in.']])
        ->and(array_column($screen->viewData('steps'), 'reached'))->toBe(['—', '—']);
    // Nothing spent on nobody is nothing to share out.
    $screen->assertDontSee('What each step costs');
});

it('splits who entered by what the visit they entered on was, the groups adding up to everyone', function () {
    walkedIn('phone', 6, 5, 4, visit: ['device' => TrafficDevice::Mobile, 'country' => 'DE', 'landing_key' => 'posts.show']);
    walkedIn('desk', 4, 2, 1, visit: ['device' => TrafficDevice::Desktop, 'country' => null, 'landing_key' => 'feed']);
    walkedIn('play', 2, 2, 0, visit: ['device' => TrafficDevice::Mobile, 'country' => 'DE', 'landing_key' => 'games.play:4']);
    walkedIn('play-more', 1, 0, 0, visit: ['device' => TrafficDevice::Mobile, 'country' => 'DE', 'landing_key' => 'games.play:4:9']);
    fillAnalyticsRollup();
    $funnel = keptFunnel('To an account');
    $rows = function (string $by) use ($funnel): array {
        $screen = funnelScreen($funnel, ['split' => $by]);
        expect($screen->viewData('groups'))->toBeNull();
        $groups = readFunnelScreen($screen)->viewData('groups');
        expect($groups['all'])->toMatchArray(['entered' => '13', 'share' => '38.5%'])->and(array_column($groups['all']['steps'], 'people'))->toBe(['9', '5']);

        return array_map(fn (array $row): array => [$row['label'], $row['entered'], $row['steps'][1]['people'], $row['share'], $row['mark']], $groups['rows']);
    };

    expect($rows('device'))->toBe([['Mobile', '9', '4', '44.4%', 'best'], ['Desktop', '4', '1', '25.0%', 'lowest']])
        ->and($rows('country'))->toBe([['Germany', '9', '4', '44.4%', 'best'], ['Not recorded', '4', '1', '25.0%', 'lowest']])
        // Two versions of a game's page are one kind of page.
        ->and($rows('landing'))->toBe([['A post', '6', '4', '66.7%', 'best'], ['Home feed', '4', '1', '25.0%', null], ['A game', '3', '0', '0.0%', 'lowest']]);
});

it('names the sources and campaigns it is split by, and counts those past the first together', function () {
    $source = TrafficSource::factory()->create(['name' => 'PopAds']);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'name' => 'Winter']);
    walkedIn('ad', 5, 3, 2, visit: ['source_id' => $source->id, 'campaign_id' => $campaign->id, 'source_key' => 'paid:'.$source->id, 'campaign_key' => 'paid:'.$campaign->id]);
    walkedIn('tagged', 4, 1, 1, visit: ['source_key' => 'reddit:organic', 'campaign_key' => 'tag:thread']);
    walkedIn('direct', 3, 1, 0);

    foreach (range(1, 20) as $tag) {
        walkedIn('tag-'.$tag, 1, 1, 0, visit: ['campaign_key' => 'tag:t'.$tag]);
    }

    fillAnalyticsRollup();
    $funnel = keptFunnel('To an account');
    $sources = readFunnelScreen(funnelScreen($funnel, ['split' => 'source']))->viewData('groups')['rows'];
    $campaigns = readFunnelScreen(funnelScreen($funnel, ['split' => 'campaign']))->viewData('groups');

    expect(array_map(fn (array $row): array => [$row['label'], $row['meta'], $row['entered']], $sources))->toBe([['Direct / Unknown', 'Unattributed', '23'], ['PopAds', 'Paid', '5'], ['Reddit', 'Organic', '4']])
        ->and(array_map(fn (array $row): array => [$row['label'], $row['meta'], $row['entered']], array_slice($campaigns['rows'], 0, 3)))->toBe([['Winter', 'PopAds', '5'], ['thread', 'A campaign tag', '4'], ['No campaign', null, '3']])
        ->and($campaigns['rows'])->toHaveCount(21)
        ->and(array_intersect_key($campaigns['rows'][20], ['label' => 1, 'meta' => 1, 'entered' => 1]))->toBe(['label' => 'All others', 'meta' => '3 more', 'entered' => '3'])
        // Too few for a share of their own.
        ->and($campaigns['rows'][10])->toMatchArray(['few' => true, 'share' => '—'])
        ->and($campaigns['all']['entered'])->toBe('32');
});

it('loses nobody of a split into more values than are read', function () {
    app()->when(FunnelReadings::class)->needs('$most')->give(2);

    foreach (['de' => 6, 'fr' => 4, 'it' => 3, 'es' => 2] as $country => $people) {
        walkedIn($country, $people, 2, 1, visit: ['country' => strtoupper($country)]);
    }

    fillAnalyticsRollup();
    $groups = readFunnelScreen(funnelScreen(keptFunnel('To an account'), ['split' => 'country']))->viewData('groups');

    expect(array_map(fn (array $row): array => [$row['label'], $row['entered'], $row['steps'][1]['people']], $groups['rows']))->toBe([['Germany', '6', '1'], ['France', '4', '1'], ['All others', '5', '2']])
        ->and($groups['all']['entered'])->toBe('15');
});

it('counts those past the values read from everyone there is now, not from figures kept from before they came', function () {
    app()->when(FunnelReadings::class)->needs('$most')->give(2);
    walkedIn('de', 6, visit: ['country' => 'DE']);
    fillAnalyticsRollup();
    $funnel = keptFunnel('To an account');
    readFunnelScreen(funnelScreen($funnel));

    foreach (['fr' => 4, 'it' => 3, 'es' => 2] as $country => $people) {
        walkedIn($country, $people, visit: ['country' => strtoupper($country)]);
    }

    fillAnalyticsRollup();

    expect(array_column(readFunnelScreen(funnelScreen($funnel, ['split' => 'country']))->viewData('groups')['rows'], 'entered', 'label'))->toBe(['Germany' => '6', 'France' => '4', 'All others' => '5']);
});

it('reads every page of a kind, however many there are', function () {
    app()->when(FunnelReadings::class)->needs('$most')->give(2);

    foreach (range(1, 5) as $game) {
        walkedIn('game-'.$game, 1, visit: ['landing_key' => 'games.play:3:'.$game]);
    }

    walkedIn('feed', 2, visit: ['landing_key' => 'feed']);
    fillAnalyticsRollup();

    expect(array_column(readFunnelScreen(funnelScreen(keptFunnel('To an account'), ['split' => 'landing']))->viewData('groups')['rows'], 'entered', 'label'))->toBe(['A game' => '5', 'Home feed' => '2']);
});

it('shows each figure as it is read, and asks for the next', function () {
    walkedIn('before', 5, 4, 1, '01');
    walkedIn('nov', 10, 6, 5);
    fillAnalyticsRollup();
    $screen = funnelScreen(keptFunnel('To an account'), ['before' => true, 'split' => 'device'])->assertViewHas('waiting', 3);

    $screen->call('readNext')->assertViewHas('waiting', 2)->assertSeeInOrder(['Entered', '10'])->assertDontSee('was 5');
    $screen->call('readNext')->assertViewHas('waiting', 1)->assertSee('was 5');
    $screen->call('readNext')->assertViewHas('waiting', 0);
});

it('says how many of each group still have time, and of each funnel compared', function () {
    walkedIn('old', 6, 3, 3, '20', ['device' => TrafficDevice::Mobile]);
    walkedIn('new', 4, 2, 0, '28', ['device' => TrafficDevice::Desktop]);
    fillAnalyticsRollup();
    $funnel = keptFunnel('To an account');
    $reads = keptFunnel('Reads a post', [FunnelStepType::Landed, FunnelStepType::PostOpened]);
    $days = ['from' => '2026-11-18', 'to' => '2026-11-30'];

    $groups = readFunnelScreen(funnelScreen($funnel, [...$days, 'split' => 'device']))->viewData('groups');
    expect(array_map(fn (array $row): array => [$row['label'], $row['waiting'], $row['share']], $groups['rows']))->toBe([['Mobile', null, '50.0%'], ['Desktop', '4 still have time', 'Too early']])
        ->and($groups['all']['waiting'])->toBe('4 still have time');

    // Beside another there are no bars of its own, so nothing is said of their hatched part.
    $screen = readFunnelScreen(funnelScreen($funnel, [...$days, 'with' => (string) $reads->id]))->assertSee(['4 still have time', '2 still have time'])->assertDontSee('hatched');
    expect([$screen->viewData('comparison')['one']['waiting'], $screen->viewData('comparison')['other']['waiting']])->toBe(['4 still have time', '2 still have time']);
});

it('says what a person at each step cost of a funnel entered by paid clicks alone', function () {
    $source = TrafficSource::factory()->create(['name' => 'PopAds']);
    $paid = ['source_id' => $source->id, 'source_key' => 'paid:'.$source->id, 'spend' => '0.25'];
    walkedIn('ad', 4, 2, 0, visit: $paid);
    walkedIn('early', 1, visit: $paid, day: '02');
    walkedIn('free', 3, 3, 3);
    // A click whose page never ran is paid for all the same, and here only by an estimate.
    analyticsVisit('never', ['network_day' => '2026-11-11', ...$paid, 'opened_at' => null, 'spend' => '1.00', 'spend_estimated' => true]);
    fillAnalyticsRollup();
    $paidFunnel = keptFunnel('From PopAds', attributes: ['definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::SignedUp], audience: ['source' => 'paid:'.$source->id])->toArray()]);

    $screen = readFunnelScreen(funnelScreen($paidFunnel))->assertSee('What each step costs');
    expect(array_map(fn (array $row): array => [$row['name'], $row['people'], $row['cost']], $screen->viewData('spent')['rows']))->toBe([['Landed', '4', '$0.500'], ['Opened a post', '2', '$1.00'], ['Signed up', '0', '—']])
        ->and($screen->viewData('spent'))->toMatchArray(['spend' => '$2.00', 'estimated' => '$1.00', 'entered' => '4 people', 'converted' => null]);

    expect(readFunnelScreen(funnelScreen(keptFunnel('Anyone')))->viewData('spent'))->toBeNull();

    // Of one that begins further on, every click counts, and the screen says so.
    $screen->assertDontSee('Every click counts');
    $further = keptFunnel('Reads and signs up', attributes: ['definition' => funnelOf([FunnelStepType::PostOpened, FunnelStepType::SignedUp], audience: ['source' => 'paid:'.$source->id])->toArray()]);
    expect(readFunnelScreen(funnelScreen($further))->assertSee('Every click counts, one that never got as far as “Opened a post” too.')->viewData('spent'))->toMatchArray(['spend' => '$2.00', 'entered' => '2 people']);
});

it('sets the funnel beside another, both of the traffic chosen', function () {
    $source = TrafficSource::factory()->create();
    walkedIn('ad', 4, 4, 1, visit: ['source_id' => $source->id, 'source_key' => 'paid:'.$source->id]);
    walkedIn('free', 6, 3, 3);
    fillAnalyticsRollup();
    $mine = keptFunnel('To an account', attributes: ['definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::SignedUp], audience: ['traffic' => 'unpaid'])->toArray()]);
    $other = keptFunnel('Reads a post', [FunnelStepType::Landed, FunnelStepType::PostOpened]);

    $screen = funnelScreen($mine, ['with' => (string) $other->id, 'before' => true])->assertViewHas('comparison', fn (array $shown): bool => $shown['rows'] === null);
    $shown = readFunnelScreen($screen)->assertDontSee('data-testid="funnel-steps"', false)->viewData('comparison');
    $line = fn (?array $side): ?string => $side === null ? null : $side['line'].' '.$side['people'].' '.$side['share'];

    // Of all traffic, whichever the funnel's own is; the figures over it stay its own.
    expect(array_map(fn (array $row): array => [$line($row['one']), $line($row['other']), $row['change']['text']], $shown['rows']))->toBe([
        ['Landed 10 100%', 'Landed 10 100%', '—'],
        ['Opened a post 7 70.0%', 'Opened a post 7 70.0%', 'The same'],
        ['Signed up 4 40.0%', null, '—'],
    ])->and($shown['change'])->toBe(['text' => '−30.0 pts', 'tone' => 'down'])
        ->and($screen->viewData('now')->people)->toBe([6, 3, 3])
        ->and($screen->viewData('earlier'))->toBeNull();

    $screen = readFunnelScreen(funnelScreen($mine, ['with' => (string) $other->id, 'traffic' => 'paid', 'over' => true]))->assertSee('paid traffic only')->assertSee('data-testid="funnel-overlaid"', false);
    expect($screen->viewData('comparison')['one'])->toMatchArray(['entered' => '4', 'converted' => '1', 'share' => '25.0%']);
    expect(array_column($screen->viewData('offered')['own'], 'name'))->toBe(['Reads a post'])->and($screen->viewData('offered')['builtIn'])->toHaveCount(count(BuiltInGoal::cases()));
});

it('is on its own again once the funnel beside it is deleted, with the period before it was asked for', function () {
    walkedIn('before', 5, 4, 1, '01');
    walkedIn('nov', 10, 6, 5);
    $other = keptFunnel('Other');
    $screen = readFunnelScreen(funnelScreen(keptFunnel('To an account'), ['with' => (string) $other->id, 'before' => true]))->assertSee('wire:key="funnel-before-off"', false);

    $other->delete();
    readFunnelScreen($screen->dispatch('funnels-changed'))->assertViewHas('comparison', null)->assertSee('wire:key="funnel-before-on"', false)->assertSee('was 5');

    // The same of one that can no longer be counted.
    $later = keptFunnel('From a later version');
    $screen = readFunnelScreen(funnelScreen(keptFunnel('Mine'), ['with' => (string) $later->id]))->assertDontSee('data-testid="funnel-steps"', false);
    $later->forceFill(['definition' => ['steps' => [['type' => 'teleported'], ['type' => 'landed']]]])->save();
    readFunnelScreen($screen->dispatch('funnels-changed'))->assertViewHas('comparison', null)->assertSee('data-testid="funnel-steps"', false);
});

it('keeps what was read for everyone, reads it all again on Refresh, and leaves one figure that fails alone', function () {
    walkedIn('nov', 3, 2, 1);
    $funnel = keptFunnel('To an account');
    readFunnelScreen(funnelScreen($funnel));

    // Kept: drawn with its figures.
    $screen = funnelScreen($funnel)->assertViewHas('waiting', 0)->assertSee('Figures read 12:00 UTC');
    walkedIn('later', 2);
    $this->travel(1)->minutes();
    $screen->call('refreshFigures')->assertViewHas('waiting', 1);
    expect(readFunnelScreen($screen)->viewData('now')->people)->toBe([5, 2, 1]);

    // Changed meanwhile: its figures are another's.
    $funnel->forceFill(['definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::SignedUp])->toArray(), 'lock_version' => 2])->save();
    expect(readFunnelScreen($screen->dispatch('funnels-changed'))->viewData('now')->people)->toBe([5, 1]);

    // Of a funnel that can't be counted, who entered fails with it, and the screen stands.
    Exceptions::fake();
    $slow = funnelScreen(keptFunnel('Slow', [FunnelStepType::Landed, FunnelStepType::Commented]), ['split' => 'device']);
    $failing = true;
    DB::listen(function (QueryExecuted $query) use (&$failing): void {
        throw_if($failing && str_contains($query->sql, 'analytics_moments'), new RuntimeException('Too slow'));
    });
    readFunnelScreen($slow)->assertViewHas('failed', true)->assertViewHas('groups', false)->assertSee(['It couldn’t be counted. Try again', 'Refresh to try again']);
    Exceptions::assertReportedCount(2);

    $failing = false;
    readFunnelScreen($slow->call('refreshFigures'))->assertViewHas('failed', false)->assertSeeInOrder(['Entered', '5']);
});

it('is archived and deleted from its own screen, at the version it was drawn at', function () {
    readMoments();
    $funnel = keptFunnel('Mine');
    $screen = funnelScreen($funnel)->call('archive', $funnel->id, 1)->assertSee('Archived: it can still be read')->assertSee('Take out of the archive')->assertDontSee('data-testid="funnel-edit"', false);

    $screen->call('delete', $funnel->id, 1)->assertNotDispatched('open-funnel')->assertDispatched('rg-admin-toast', tone: 'error');
    $screen->call('delete', $funnel->id, 2)->assertDispatched('open-funnel', id: '')->assertDispatched('rg-admin-toast', action: ['label' => 'Undo', 'event' => 'restore-funnel', 'params' => ['id' => $funnel->id]]);
    expect($funnel->fresh()->trashed())->toBeTrue();
    funnelScreen($funnel)->assertSee('This funnel can’t be shown');

    $goal = Funnel::query()->where('built_in', BuiltInGoal::cases()[0])->sole();
    funnelScreen($goal)->assertSee('A goal the site comes with: it counts when')->assertDontSee('data-testid="funnel-more"', false)->assertDontSee('data-testid="funnel-edit"', false)->assertSee('data-testid="funnel-copy"', false);
});

it('is nobody’s who may not open Analytics', function () {
    $funnel = keptFunnel('Mine');
    $this->actingAs(User::factory()->create(['role' => UserRole::Moderator]));

    Livewire::test(FunnelScreen::class, ['funnelId' => $funnel->id])->assertForbidden();

    // Nor theirs any longer who may not since they opened it.
    foreach (['readNext' => [], 'refreshFigures' => [], 'archive' => [$funnel->id, 1], 'delete' => [$funnel->id, 1]] as $method => $with) {
        $this->actingAs($this->admin);
        $screen = funnelScreen($funnel);
        $this->actingAs(User::factory()->create(['role' => UserRole::Moderator]));
        $screen->call($method, ...$with)->assertForbidden();
    }

    expect($funnel->fresh()->isArchived())->toBeFalse()->and($funnel->fresh()->trashed())->toBeFalse();
});

/** So many people who start the version on 10 November, so many of whom answer each of its rounds in turn, the last of them seeing the result. */
function wentThrough(GameVersion $version, string $name, int $started, array $answered): void
{
    $of = ['subject' => $version->game_id, 'version_id' => $version->id];

    for ($person = 1; $person <= $started; $person++) {
        moment(browserKey($name.$person), AnalyticsStep::GameStarted, '10 10:00', $of);

        foreach ($answered as $index => $people) {
            if ($person <= $people) {
                moment(browserKey($name.$person), AnalyticsStep::RoundAnswered, '10 10:0'.($index + 1), [...$of, 'detail' => (string) ($index + 1)]);
            }
        }

        if ($person <= (array_last($answered) ?? 0)) {
            moment(browserKey($name.$person), AnalyticsStep::ResultSeen, '10 10:09', [...$of, 'detail' => 's3']);
        }
    }
}

describe('a game unfolded', function () {
    beforeEach(function () {
        ProjectSettings::factory()->create();
        $this->draft = publishableGameDraft(5);
        $this->five = liveGame($this->draft);
        $this->three = versionOfRounds($this->draft, 3);
        $this->funnel = keptFunnel('Played', [FunnelStepType::GameStarted, FunnelStepType::SignedUp]);
    });

    it('is offered at a step that starts a game, once somebody got there', function () {
        $funnel = keptFunnel('Into a game', [FunnelStepType::Landed, FunnelStepType::GameStarted, FunnelStepType::GameFinished]);
        $screen = readFunnelScreen(funnelScreen($funnel));
        expect($screen->viewData('unfolds'))->toBe([]);
        $screen->assertDontSee('Unfold the game');

        wentThrough($this->five, 'p', 3, [3, 2, 1, 1, 1]);
        moment(browserKey('p1'), AnalyticsStep::Arrived, '10 09:59');
        $this->travel(1)->minutes();
        $screen = readFunnelScreen($screen->call('refreshFigures'))->assertSee('Unfold the game')->assertDontSee('Inside the game');
        expect($screen->viewData('unfolds'))->toBe([2])->and($screen->viewData('unfolded'))->toBeNull();
    });

    it('shows how far the same people got in the version most of them started, and in another chosen', function () {
        wentThrough($this->five, 'five', 6, [6, 5, 2, 2, 1]);
        wentThrough($this->three, 'three', 4, [4, 4, 3]);
        $screen = funnelScreen($this->funnel, ['inside' => '1'])->assertViewHas('unfolded', ['step' => 1, 'state' => 'reading'])->call('readNext')->assertSee(['Fold the game', 'Inside the game'])->assertDontSee('The same people');
        $inside = readFunnelScreen($screen)->assertSee(['Fold the game', 'The same people, followed through this version’s own rounds: 6 of the 10 at this step; the rest got further in another version or game.'])->viewData('unfolded');

        expect($inside)->toMatchArray(['state' => 'read', 'version' => (string) $this->five->id, 'games' => [['value' => (string) $this->five->id, 'label' => $this->draft['game']->internal_name]]])
            ->and($inside['versions'])->toBe([['value' => (string) $this->three->id, 'label' => $this->three->label().' · 3 rounds'], ['value' => (string) $this->five->id, 'label' => $this->five->label().' · 5 rounds']])
            ->and(array_column($inside['rows'], 'label'))->toBe(['Started', 'Round 1', 'Round 2', 'Round 3', 'Round 4', 'Round 5', 'Got to the result'])
            ->and(array_column($inside['rows'], 'people'))->toBe(['6', '6', '5', '2', '2', '1', '1'])
            ->and(array_column($inside['rows'], 'share'))->toBe(['100.0%', '100.0%', '83.3%', '33.3%', '33.3%', '16.7%', '16.7%'])
            ->and(array_column($inside['rows'], 'lost'))->toBe([null, null, '−1', '−3', null, '−1', null])
            ->and(array_column($inside['rows'], 'most', 'key'))->toMatchArray(['mark-3' => true, 'mark-2' => false])
            ->and($inside['href'])->toContain('/analytics')->toContain('version='.$this->five->id)->toContain('from=2026-11-08');

        // Counted already: another version is shown at once.
        $other = funnelScreen($this->funnel, ['inside' => '1-'.$this->three->id])->viewData('unfolded');
        expect($other['version'])->toBe((string) $this->three->id)->and(array_column($other['rows'], 'people'))->toBe(['4', '4', '4', '3', '3']);

        // One nobody here started is no version to look at.
        expect(funnelScreen($this->funnel, ['inside' => '1-999999'])->viewData('unfolded')['version'])->toBe((string) $this->five->id);
    });

    it('leads from one game to another where the step is any', function () {
        $draft = publishableGameDraft(4);
        $other = liveGame($draft);
        wentThrough($this->five, 'one', 2, [2, 2, 2, 2, 2]);
        wentThrough($other, 'two', 3, [1, 1, 1, 0]);
        $inside = readFunnelScreen(funnelScreen($this->funnel, ['inside' => '1']))->viewData('unfolded');

        expect($inside['games'])->toBe([['value' => (string) $other->id, 'label' => $draft['game']->internal_name], ['value' => (string) $this->five->id, 'label' => $this->draft['game']->internal_name]])
            ->and($inside['game'])->toBe((string) $other->id)->and(array_column($inside['versions'], 'value'))->toBe([(string) $other->id]);
    });

    it('says so when it can’t be counted, or when what they played is no longer there', function () {
        wentThrough($this->five, 'p', 3, [3, 2, 1, 1, 1]);
        moment(browserKey('q'), AnalyticsStep::GameStarted, '10 10:00', ['subject' => 999, 'version_id' => 999]);
        $gone = keptFunnel('Gone', [FunnelStep::of(FunnelStepType::GameStarted, ['game' => 999]), FunnelStepType::SignedUp]);
        expect(readFunnelScreen(funnelScreen($gone, ['inside' => '1']))->assertSee('no longer there')->viewData('unfolded'))->toBe(['step' => 1, 'state' => 'gone']);

        Exceptions::fake();
        DB::listen(fn (QueryExecuted $query) => str_contains($query->sql, 'furthest') ? throw new RuntimeException('Too long.') : null);
        readFunnelScreen(funnelScreen($this->funnel, ['inside' => '1']))->assertSee(['It couldn’t be counted.', 'Got to the end'])->assertViewHas('unfolded', ['step' => 1, 'state' => 'failed']);
        Exceptions::assertReported(RuntimeException::class);
    });

    it('is of one funnel by itself, and named in the address', function () {
        readMoments();
        $page = fn (array $query): mixed => Livewire::withQueryParams(['tab' => 'funnels', 'funnel' => (string) $this->funnel->id, ...$query])->test(GrowthAnalyticsPage::class)->call('load');

        $page([])->dispatch('look-at-funnel', inside: '1')->assertSet('inside', '1')->dispatch('look-at-funnel', inside: '1-'.$this->three->id)->assertSet('inside', '1-'.$this->three->id)
            ->dispatch('look-at-funnel', split: 'device')->assertSet('inside', '1-'.$this->three->id)
            ->dispatch('look-at-funnel', with: (string) keptFunnel('Other')->id)->assertSet('inside', '');

        foreach (['0', '1-', '1-0', 'x', '12', ['1']] as $unreadable) {
            $page(['inside' => $unreadable])->assertSet('inside', '');
        }

        // A step that starts no game has nothing to unfold.
        expect(funnelScreen($this->funnel, ['inside' => '2'])->viewData('unfolded'))->toBeNull()
            ->and(funnelScreen($this->funnel, ['inside' => '7'])->viewData('unfolded'))->toBeNull();
    });
});
