<?php

use App\Actions\Traffic\LinkAccountBrowserAction;
use App\Enums\AnalyticsStep;
use App\Enums\FunnelOrder;
use App\Enums\FunnelStepType;
use App\Enums\FunnelWindow;
use App\Enums\TrafficDevice;
use App\Enums\UserRole;
use App\Filament\Pages\Analytics\FunnelReadings;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Livewire\Admin\FunnelPeople;
use App\Livewire\Admin\FunnelScreen;
use App\Models\AccountAttribution;
use App\Models\AnalyticsRollupState;
use App\Models\Funnel;
use App\Models\TrafficSource;
use App\Models\User;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\AnalyticsVisitRow;
use App\Support\Analytics\Funnels\FunnelCrowd;
use App\Support\Analytics\JourneyTimeline;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;

/*
 * Analytics → Funnels → the people of a step: who stopped after it or got to
 * the end, over the funnel's screen and named in the page's address; who they
 * are and the list, each counted once and kept; the list narrowed, a page at
 * a time, and one of them found by ID; their journey opened, written to the
 * log as asked for from a funnel, saying what became of them there, and the
 * way back to the same people; and nobody but an administrator who may
 * manage traffic sources sees any of it.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00:00'));
    config(['analytics.row_min_denominator' => 3]);
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
    $this->funnel = keptFunnel('Ad to sign-up', attributes: ['definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::SignedUp], FunnelWindow::Day)->toArray()]);
});

/** A browser that landed at “day hour:minute” of November 2026 and did as many of the funnel's steps as told, ten minutes apart, on a visit as given. */
function walker(string $browser, string $at, int $steps = 1, array $visit = []): void
{
    cameAndDid($browser, $at, array_slice([AnalyticsStep::Arrived, AnalyticsStep::PostOpened, AnalyticsStep::SignedUp], 0, $steps), 10, ['landing_key' => 'feed', ...$visit]);
}

/** The people of a step of the funnel over November, nothing of them read yet. */
function stepPeople(Funnel $funnel, array $choice, array $with = []): mixed
{
    fillAnalyticsRollup();
    readMoments();

    return Livewire::test(FunnelPeople::class, ['funnelId' => $funnel->id, 'period' => '', 'from' => '2026-11-01', 'to' => '2026-11-30', 'choice' => $choice, ...$with]);
}

/** Everything of the drawer read, as the browser asks for it one request after another. */
function readPeople(mixed $people): mixed
{
    for ($requests = 0; $people->viewData('waiting') !== []; $requests++) {
        expect($requests)->toBeLessThan(5);
        $people->call('readNext');
    }

    return $people;
}

/** @return list<string|null> who the list shows, in its order */
function listedPeople(mixed $people): array
{
    return array_column($people->viewData('rows'), 'journey');
}

it('says how many stopped after a step, who they are, and lists them, the latest first', function () {
    $popads = TrafficSource::factory()->create(['name' => 'PopAds']);
    walker('ann', '02 10:00', 1, ['source_key' => 'paid:'.$popads->id, 'country' => 'DE', 'device' => TrafficDevice::Mobile]);
    walker('bob', '03 10:00', 2, ['source_key' => 'paid:'.$popads->id, 'country' => 'DE', 'device' => TrafficDevice::Mobile]);
    walker('cid', '04 10:00', 1, ['source_key' => 'direct', 'country' => null, 'device' => TrafficDevice::Desktop, 'landing_key' => 'posts.show', 'landing_post_id' => 41]);
    walker('dan', '05 10:00', 3, ['source_key' => 'direct', 'country' => 'US', 'device' => TrafficDevice::Desktop]);

    $people = stepPeople($this->funnel, ['step' => '1'])
        ->assertSee('Step 1 · Landed')->assertSee('Ad to sign-up · 01 Nov — 30 Nov 2026')
        ->assertSee('aria-busy="true"', false)->assertDontSee('data-testid="funnel-person"', false);

    // Counted after the drawer is drawn, the people of the steps first, then the list.
    readPeople($people)->assertSet('asked', 2)
        ->assertSee('2 people did “Landed” and didn’t go on to “Opened a post” within 1 day: 50.0% of those whose time is over.')
        ->assertSee('Figures read 12:00 UTC')->assertSee('Each journey opened is written to the log.');

    expect($people->viewData('rows'))->toBe([
        ['journey' => visitorOf('cid'), 'note' => null, 'source' => 'Direct / Unknown', 'on' => 'Desktop', 'landed' => 'Post #41', 'when' => '4 Nov, 10:00', 'after' => null],
        ['journey' => visitorOf('ann'), 'note' => null, 'source' => 'PopAds', 'on' => 'Mobile · Germany', 'landed' => 'Home feed', 'when' => '2 Nov, 10:00', 'after' => null],
    ])->and(array_keys($people->viewData('groups')['options']))->toBe(['source', 'device', 'country', 'landing'])
        ->and(array_column($people->viewData('groups')['rows'], 'people', 'label'))->toBe(['Direct / Unknown' => '1', 'PopAds' => '1'])
        ->and($people->viewData('groups')['options']['country'])->toBe(['?' => 'Not recorded', 'DE' => 'Germany']);

    // Those who did every step, from the same drawer: nothing of who they are counted again.
    $people->call('show', true)->assertSet('choice', ['step' => '1', 'end' => '1'])->assertSee('1 person did every step within 1 day.');
    readPeople($people);
    expect(listedPeople($people))->toBe([visitorOf('dan')])
        ->and($people->viewData('rows')[0])->toMatchArray(['when' => '5 Nov, 10:20', 'after' => '20 min after the first step']);
});

it('is of those who got to the end at the last step, and can’t be shown of a step there isn’t', function () {
    walker('dan', '05 10:00', 3);
    $people = readPeople(stepPeople($this->funnel, ['step' => '3']))->assertSet('choice', ['step' => '3', 'end' => '1'])
        ->assertDontSee('data-testid="funnel-people-tabs"', false);

    expect(listedPeople($people))->toBe([visitorOf('dan')]);

    stepPeople($this->funnel, ['step' => '4'])->assertSee('These people can’t be shown');
    $this->funnel->delete();
    stepPeople($this->funnel, ['step' => '1'])->assertSee('These people can’t be shown')->call('readNext')->call('show', true)->call('narrow', 'device', 'mobile')->call('goToPage', 2)->assertSee('These people can’t be shown');
});

it('narrows the list by a value of who they are, by its pickers and by day, and to everyone again', function () {
    walker('ann', '02 10:00', 1, ['country' => 'DE', 'device' => TrafficDevice::Mobile]);
    walker('bob', '02 12:00', 1, ['country' => 'US', 'device' => TrafficDevice::Desktop]);
    walker('cid', '04 10:00', 1, ['country' => 'DE', 'device' => TrafficDevice::Desktop]);
    $people = readPeople(stepPeople($this->funnel, ['step' => '1', 'by' => 'country']));

    readPeople($people->call('narrow', 'country', 'DE')->assertSet('choice', ['step' => '1', 'by' => 'country', 'country' => 'DE'])->assertSet('only.country', 'DE'));
    expect(listedPeople($people))->toBe([visitorOf('cid'), visitorOf('ann')]);

    readPeople($people->set('only.device', 'desktop'));
    expect(listedPeople($people))->toBe([visitorOf('cid')]);

    // Of both, nobody that day: what is picked stays there to change.
    readPeople($people->set('only.day', '2026-11-02'))->assertSee('Nobody matches');
    expect($people->viewData('groups')['options'])->toHaveKeys(['country', 'device']);

    // The value pressed again is let go; a value there isn't narrows nothing.
    readPeople($people->call('narrow', 'country', 'DE'));
    expect(listedPeople($people))->toBe([visitorOf('bob')]);
    readPeople($people->set('only.device', 'fridge')->assertSet('only.device', ''));
    expect(listedPeople($people))->toBe([visitorOf('bob'), visitorOf('ann')]);
    readPeople($people->call('clear')->assertSet('choice', ['step' => '1', 'by' => 'country']));
    expect(listedPeople($people))->toHaveCount(3);
});

it('finds one of them by ID, says so of who isn’t, and asks to go on typing', function () {
    foreach (['ann', 'bob', 'cid'] as $turn => $browser) {
        walker($browser, '0'.($turn + 2).' 10:00', $browser === 'cid' ? 2 : 1);
    }

    $people = readPeople(stepPeople($this->funnel, ['step' => '1']));
    $people->set('q', ' '.strtoupper(visitorOf('ann')).' ');
    expect(listedPeople($people))->toBe([visitorOf('ann')])->and($people->viewData('paginator'))->toBeNull();

    // Who went on is none of them, and nobody the site has seen is either.
    $people->set('q', visitorOf('cid'))->assertSee('Not among these people')->assertSee('Look up in Journeys');
    $people->set('q', 'visitor_3f')->assertSee('Keep typing');
    $people->set('q', 'ann@example.com')->assertSee('People are found by ID here')->assertDontSee('data-testid="funnel-person"', false);
    $people->set('q', ['x'])->assertViewHas('search', ['q' => '', 'id' => false, 'typing' => true]);
    readPeople($people->call('clear')->assertSet('q', ''));
    expect(listedPeople($people))->toHaveCount(2);
});

it('reads a page of fifty at a time from a list counted once', function () {
    foreach (range(1, 55) as $person) {
        walker('p'.$person, '10 10:'.str_pad((string) $person, 2, '0', STR_PAD_LEFT));
    }

    $people = readPeople(stepPeople($this->funnel, ['step' => '1']));
    expect(listedPeople($people))->toHaveCount(50)->and(listedPeople($people)[0])->toBe(visitorOf('p55'));

    $counted = 0;
    DB::listen(function ($query) use (&$counted): void {
        $counted += (int) (str_contains($query->sql, 'analytics_moments') && str_contains(strtolower($query->sql), 'over ('));
    });
    $people->call('goToPage', 2)->assertSet('choice', ['step' => '1', 'page' => '2'])->assertDispatched('funnel-people-paged');
    expect(listedPeople($people))->toBe(array_map(visitorOf(...), ['p5', 'p4', 'p3', 'p2', 'p1']))->and($people->viewData('waiting'))->toBe([]);

    // Another way of telling them apart leaves the page; a page past the last is the last.
    $people->call('tellApartBy', 'device')->assertSet('choice', ['step' => '1', 'by' => 'device', 'page' => '2']);
    $people->call('goToPage', 9);
    expect(listedPeople($people))->toHaveCount(5)->and($counted)->toBe(0);
});

it('says what couldn’t be counted, leaves the rest as it is, and tries again', function () {
    walker('ann', '02 10:00');
    $people = stepPeople($this->funnel, ['step' => '1']);
    Exceptions::fake();
    $failing = true;
    DB::listen(function (QueryExecuted $query) use (&$failing): void {
        throw_if($failing && str_contains($query->sql, 'analytics_moments'), new RuntimeException('Too slow'));
    });
    $people->call('readNext')->assertSee('Who they are couldn’t be counted.')->assertViewHas('waiting', ['crowd']);

    // Who they are is still not known, and the list is there.
    $failing = false;
    readPeople($people)->assertSee('Who they are couldn’t be counted.');
    expect(listedPeople($people))->toBe([visitorOf('ann')]);
    Exceptions::assertReportedCount(1);

    readPeople($people->call('tryAgain'))->assertSee('1 person did “Landed”')->assertDontSee('couldn’t be counted');
});

it('says so when neither could be counted, and lists nobody', function () {
    walker('ann', '02 10:00');
    $people = stepPeople($this->funnel, ['step' => '1']);
    Exceptions::fake();
    DB::listen(fn (QueryExecuted $query) => throw_if(str_contains($query->sql, 'analytics_moments'), new RuntimeException('Too slow')));

    readPeople($people)->assertSee('These people couldn’t be counted.')->assertSee('Nobody can be listed until they are counted.')->assertDontSee('Nobody stopped');
});

it('counts them again once the screen was refreshed, and only then', function () {
    walker('ann', '02 10:00');
    fillAnalyticsRollup();
    readMoments();
    $screen = Livewire::test(FunnelScreen::class, ['funnelId' => $this->funnel->id, 'period' => '', 'from' => '2026-11-01', 'to' => '2026-11-30'])->call('readNext');
    $this->travel(2)->minutes();
    readPeople(stepPeople($this->funnel, ['step' => '1']))->assertSee('1 person did');
    walker('bob', '03 10:00');
    expect(stepPeople($this->funnel, ['step' => '1'])->assertSee('1 person did')->viewData('waiting'))->toBe([]);

    // At the very moment they were counted, too.
    $screen->call('refreshFigures')->call('readNext');
    $people = stepPeople($this->funnel, ['step' => '1']);
    expect($people->viewData('waiting'))->toBe(['people', 'crowd'])
        ->and(listedPeople(readPeople($people)))->toBe([visitorOf('bob'), visitorOf('ann')]);
    $people->assertSee('2 people did')->assertSee('Figures read 12:02 UTC');
});

it('asks again after a click for what a request that was lost didn’t bring', function () {
    walker('ann', '02 10:00', 1, ['country' => 'DE']);
    $people = stepPeople($this->funnel, ['step' => '1'])->assertSee('wire:key="funnel-people-read-0"', false);

    $people->call('tellApartBy', 'country')->assertSee('wire:key="funnel-people-read-1"', false)
        ->call('narrow', 'country', 'DE')->assertSee('wire:key="funnel-people-read-2"', false)
        ->call('tryAgain')->assertSee('wire:key="funnel-people-read-3"', false);
    readPeople($people)->assertDontSee('funnel-people-read-', false);
});

it('offers every day somebody listed can be of, and keeps the one chosen', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00:00'));
    // Filed under the first of November where its source is, landed on the last of October here.
    walker('ann', '01 10:00', 1, ['network_day' => '2026-11-01', 'arrived_at' => CarbonImmutable::parse('2026-10-31 16:00:00')]);
    $days = fn (Funnel $funnel, array $only = []): array => array_keys(stepPeople($funnel, ['step' => '1', ...$only])->viewData('days'));
    $any = keptFunnel('Any way', attributes: ['definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::PostOpened], FunnelWindow::Day, FunnelOrder::AnyOrder)->toArray()]);

    // In order, the last step can be a day after the first; in any order, the first dates it.
    expect($days($this->funnel))->toHaveCount(33)->toContain('2026-10-31', '2026-12-02')
        ->and($days($any))->toHaveCount(32)->toContain('2026-10-31', '2026-12-01')
        ->and($days($any, ['day' => '2026-08-15']))->toHaveCount(33)->toContain('2026-08-15');
});

it('says nobody can be counted while the steps are brought up to date', function () {
    walker('ann', '02 10:00');
    $people = stepPeople($this->funnel, ['step' => '1']);
    AnalyticsRollupState::query()->update(['moments_filled_at' => null]);
    app()->forgetScopedInstances();

    $people->call('readNext')->assertSee('The steps of the visits are being brought up to date')->assertViewHas('waiting', [])->assertDontSee('Nobody here');
});

it('shows it all in one request where nothing is kept', function () {
    config(['analytics.read_cache_minutes' => 0]);
    walker('ann', '02 10:00');
    $people = stepPeople($this->funnel, ['step' => '1'])->call('readNext')->assertSee('1 person did “Landed”');

    expect(listedPeople($people))->toBe([visitorOf('ann')])->and($people->viewData('waiting'))->toBe([]);
});

it('dates the list by the first step where the steps count in any order', function () {
    walker('ann', '02 10:00', 3);
    $any = keptFunnel('Any way', attributes: ['definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::SignedUp], FunnelWindow::Day, FunnelOrder::AnyOrder)->toArray()]);
    $people = readPeople(stepPeople($any, ['step' => '3']))->assertSee('First step, UTC')->assertSee('in any order');

    expect($people->viewData('rows')[0])->toMatchArray(['when' => '2 Nov, 10:00', 'after' => null]);
});

it('opens over the funnel’s screen, named in the address, until it is closed or another funnel is opened', function () {
    readMoments();
    $page = fn (array $query): mixed => Livewire::withQueryParams(['tab' => 'funnels', ...$query])->test(GrowthAnalyticsPage::class)->call('load');
    $open = ['funnel' => (string) $this->funnel->id, 'people' => ['step' => '2', 'by' => 'country', 'junk' => 'x']];

    $page($open)->assertSeeLivewire(FunnelScreen::class)->assertSeeLivewire(FunnelPeople::class)->assertSet('people', ['step' => '2', 'by' => 'country'])
        ->dispatch('look-at-funnel', people: '')->assertSet('people', [])->assertDontSeeLivewire(FunnelPeople::class)->assertSet('funnel', (string) $this->funnel->id)
        ->dispatch('look-at-funnel', people: ['step' => '1'])->assertSet('people', ['step' => '1'])->assertSeeLivewire(FunnelPeople::class)
        // The editor over it is of the funnel: the people wait under it.
        ->dispatch('build-funnel', what: (string) $this->funnel->id)->assertDontSeeLivewire(FunnelPeople::class)->assertSet('people', ['step' => '1'])
        ->dispatch('close-funnel-editor')->assertSeeLivewire(FunnelPeople::class)
        ->dispatch('open-funnel', id: (string) keptFunnel('Other')->id)->assertSet('people', []);

    $page(['people' => ['step' => '2']])->assertSet('people', [])->assertDontSeeLivewire(FunnelPeople::class);
    $page([...$open, 'tab' => 'overview'])->assertSet('people', [])->assertSet('funnel', '');
    $page([...$open, 'people' => 'x'])->assertSet('people', []);
});

it('opens a journey from the people, written down as asked for there, and leads back to them', function () {
    foreach (['ann', 'bob'] as $turn => $browser) {
        walker($browser, '2'.($turn + 1).' 10:00', $turn + 1);
    }

    fillAnalyticsRollup();
    readMoments();
    Log::spy();
    $page = Livewire::withQueryParams(['tab' => 'funnels', 'only' => 'goals', 'funnel' => (string) $this->funnel->id, 'before' => '1', 'people' => ['step' => '1']])->test(GrowthAnalyticsPage::class)->call('load')
        ->dispatch('open-funnel-journey', who: visitorOf('ann'), people: ['step' => '1', 'device' => 'mobile', 'page' => '1'])
        ->assertSet('tab', 'journeys')->assertSet('who', visitorOf('ann'))->assertSet('funnel', (string) $this->funnel->id)->assertSet('people', ['step' => '1', 'device' => 'mobile'])
        ->assertSee('Stopped after “Landed” in “Ad to sign-up”: didn’t go on to “Opened a post” within 1 day.')->assertSee('Back to the funnel')
        ->assertViewHas('data', fn (array $data): bool => $data['state'] === 'journey');

    Log::shouldHaveReceived('info')->withArgs(fn (string $event, array $context): bool => $event === 'analytics.journey.lookup' && $context['via'] === 'funnel' && $context['admin_id'] === $this->admin->id)->once();

    // Back on the same people of a goal, the list behind it still of goals alone; the focus on whose journey it was; closed, it is on them no longer.
    $page->call('backToFunnel')->assertSet('tab', 'funnels')->assertSet('who', '')->assertSet('only', 'goals')->assertSet('before', '1')->assertSet('people', ['step' => '1', 'device' => 'mobile'])->assertSet('cameBackFrom', visitorOf('ann'))
        ->assertSeeLivewire(FunnelPeople::class)
        ->dispatch('look-at-funnel', people: '')->assertSet('cameBackFrom', '');
});

it('says of a journey what is true of it in the funnel, whatever the address says', function () {
    walker('ann', '21 10:00', 1);
    walker('dan', '22 10:00', 3);
    fillAnalyticsRollup();
    readMoments();
    $journey = fn (string $who, array $people): mixed => Livewire::withQueryParams(['tab' => 'journeys', 'who' => $who, 'funnel' => (string) $this->funnel->id, 'people' => $people])->test(GrowthAnalyticsPage::class)->call('load');

    $journey(visitorOf('dan'), ['step' => '3'])->assertSee('Got to the end of “Ad to sign-up”.');
    $journey(visitorOf('dan'), ['step' => '1'])->assertSee('Not among the people of “Ad to sign-up” who were looked at.');
    // Found by what they did, not by what the list was narrowed to.
    $journey(visitorOf('ann'), ['step' => '1', 'country' => 'US'])->assertSee('Stopped after “Landed”');
    // A step there isn't, and a funnel there isn't: a journey as looked up.
    $journey(visitorOf('ann'), ['step' => '5'])->assertDontSee('Back to the funnel')->assertViewHas('data', fn (array $data): bool => $data['state'] === 'journey');
    Livewire::withQueryParams(['tab' => 'journeys', 'who' => visitorOf('ann'), 'funnel' => '999999', 'people' => ['step' => '1']])->test(GrowthAnalyticsPage::class)->call('load')->assertDontSee('Back to the funnel');

    // Of several browsers the ID can be, the one picked is who was opened there; of none yet, nothing is said.
    walker('one of two', '23 10:00', 1);
    fillAnalyticsRollup();
    readMoments();
    $long = JourneyTimeline::visitorId(hash('sha256', 'one of two'), JourneyTimeline::LONG_DIGITS);
    $journey(visitorOf('one of two'), ['step' => '1'])->call('pickJourney', $long)->assertSet('funnel', (string) $this->funnel->id)->assertSee('Stopped after “Landed”');
    $journey('user_1', ['step' => '1'])->assertSet('funnel', (string) $this->funnel->id)->call('pickJourney', 'user_12')->assertSet('funnel', '');
    $journey('visitor_00000000', ['step' => '1'])->assertSee('Opened from “Ad to sign-up”.')->assertSee('Back to the funnel')->assertDontSee('Not among the people');

    // Not told apart from who isn't among them while nobody can be looked for.
    AnalyticsRollupState::query()->update(['moments_filled_at' => null]);
    app()->forgetScopedInstances();
    $journey(visitorOf('ann'), ['step' => '1'])->assertSee('what became of them there can’t be told for now')->assertDontSee('Not among the people');
    readMoments();
    app()->forgetScopedInstances();

    // Somebody else looked up is nothing to the funnel.
    $journey(visitorOf('ann'), ['step' => '1'])->set('who', visitorOf('dan'))->assertSet('funnel', '')->assertSet('people', [])->assertDontSee('Back to the funnel');
    $journey(visitorOf('ann'), ['step' => '1'])->call('pickJourney', visitorOf('dan'))->assertSet('funnel', '')->assertSet('people', []);
    $journey('', ['step' => '1'])->assertSet('funnel', '')->assertDontSee('Back to the funnel');
});

it('says of a browser what became of it, not of a member whose other browser has an ID that begins alike', function () {
    [$shown, $alike] = ['abcdef12'.str_repeat('0', 56), 'abcdef12'.str_repeat('f', 56)];
    $member = memberOf('their phone', '2026-11-20 09:00:00');
    app(LinkAccountBrowserAction::class)->handle($member->id, $alike, CarbonImmutable::parse('2026-11-21 09:00:00'));
    cameAndDid('their phone', '21 10:00', [AnalyticsStep::Arrived], person: AnalyticsVisitRow::keyOfAccount($member->id));
    AccountAttribution::query()->where('user_id', $member->id)->update(['person_key' => AnalyticsVisitRow::keyOfAccount($member->id)]);
    cameAndDid('shown', '22 10:00', [AnalyticsStep::Arrived, AnalyticsStep::PostOpened, AnalyticsStep::SignedUp], 10, ['visitor_hash' => $shown], AnalyticsVisitRow::key($shown));
    fillAnalyticsRollup();
    readMoments();
    $journey = fn (string $who): mixed => Livewire::withQueryParams(['tab' => 'journeys', 'who' => $who, 'funnel' => (string) $this->funnel->id, 'people' => ['step' => '1']])->test(GrowthAnalyticsPage::class)->call('load')
        ->assertViewHas('data', fn (array $data): bool => $data['state'] === 'journey');

    $journey('visitor_abcdef12')->assertSee('Not among the people of “Ad to sign-up” who were looked at.');
    $journey('visitor_'.$shown)->assertSee('Not among the people of “Ad to sign-up” who were looked at.');
    $journey('user_'.$member->id)->assertSee('Stopped after “Landed”');
});

it('looks for the same person again on the way back from the journey of one found by ID', function () {
    foreach (range(1, 55) as $person) {
        walker('p'.$person, '10 10:'.str_pad((string) $person, 2, '0', STR_PAD_LEFT));
    }

    fillAnalyticsRollup();
    readMoments();
    $page = Livewire::withQueryParams(['tab' => 'funnels', 'funnel' => (string) $this->funnel->id, 'people' => ['step' => '1']])->test(GrowthAnalyticsPage::class)->call('load')
        ->dispatch('open-funnel-journey', who: visitorOf('p1'), people: ['step' => '1'], q: visitorOf('p1'))->call('backToFunnel')->assertSet('lookedFor', visitorOf('p1'));

    // On the second page of the list, and found.
    $people = stepPeople($this->funnel, ['step' => '1'], ['at' => $page->get('cameBackFrom'), 'q' => $page->get('lookedFor')]);
    expect(listedPeople($people))->toBe([visitorOf('p1')]);
    $people->assertSee('autofocus', false);

    // Not by it any longer once the drawer is closed, or somebody else is looked up.
    $page->dispatch('look-at-funnel', people: '')->assertSet('lookedFor', '')
        ->dispatch('open-funnel-journey', who: visitorOf('p1'), people: ['step' => '1'], q: visitorOf('p1'))->set('who', visitorOf('p2'))->assertSet('lookedFor', '');
});

it('lists people of the same Refresh as who they are, though somebody refreshes between the two', function () {
    walker('ann', '02 10:00');
    $people = readPeople(stepPeople($this->funnel, ['step' => '1']));
    $readings = app(FunnelReadings::class);
    [$counts, $period] = [$this->funnel->counts(), AnalyticsPeriod::read(null, '2026-11-01', '2026-11-30', CarbonImmutable::now(), 400, 93)];
    $since = $readings->refreshed($counts, $period);
    $readings->read($counts, $period, since: CarbonImmutable::now()->addSecond());

    expect($readings->refreshed($counts, $period))->not->toBe($since)
        ->and($readings->findPeople($counts, $period, $since))->not->toBeNull()
        ->and($readings->findCrowd($counts, $period, new FunnelCrowd(1), $since))->not->toBeNull()
        ->and($readings->findPeople($counts, $period, $readings->refreshed($counts, $period)))->toBeNull();
    // The next thing done in the drawer counts both again.
    expect($people->call('tellApartBy', 'device')->viewData('waiting'))->toBe(['people', 'crowd']);
    readPeople($people);

    // Refreshed, somebody new there, between the requests that read the one and the other.
    Cache::flush();
    $people = stepPeople($this->funnel, ['step' => '1'])->call('readNext')->assertViewHas('waiting', ['crowd']);
    walker('bob', '03 10:00');
    fillAnalyticsRollup();
    readMoments();
    $readings->read($counts, $period, since: CarbonImmutable::now()->addSecond());
    readPeople($people->call('readNext'))->assertSee('2 people did');
    expect(listedPeople($people))->toBe([visitorOf('bob'), visitorOf('ann')]);
});

it('is nobody’s who may not open Analytics', function (UserRole $role) {
    $people = stepPeople($this->funnel, ['step' => '1']);
    $this->actingAs(User::factory()->create(['role' => $role]));

    $people->call('readNext')->assertForbidden();
    Livewire::test(FunnelPeople::class, ['funnelId' => $this->funnel->id, 'choice' => ['step' => '1']])->assertForbidden();
})->with([UserRole::User, UserRole::Moderator]);
