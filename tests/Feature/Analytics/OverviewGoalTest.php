<?php

use App\Enums\AnalyticsStep;
use App\Enums\FunnelStepType;
use App\Enums\TrafficDevice;
use App\Enums\UserRole;
use App\Filament\Pages\Analytics\FunnelReadings;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Livewire\Admin\SourceGoals;
use App\Models\AnalyticsRollupState;
use App\Models\User;
use App\Support\Analytics\AnalyticsSource;
use App\Support\Analytics\Funnels\FunnelFigures;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Analytics → Overview, Traffic sources with a goal chosen: the menu of the
 * goals, kept in the address and changing nothing until one is chosen; the
 * column of how many of each source's people reached it, of the sources
 * listed, the others together and all, over the page's days and device; read
 * after the table is drawn, kept for everyone, and read again when asked.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00:00'));
    config(['analytics.funnels.enabled' => true, 'analytics.row_min_denominator' => 2]);
    $this->actingAs(User::factory()->admin()->create());
    $this->readers = keptFunnel('Opened a post', [FunnelStepType::Landed, FunnelStepType::PostOpened], ['is_goal' => true]);
    readMoments();
});

/** Somebody who came by a source on a day of November 2026, and opened a post if told so. */
function cameBySource(string $browser, string $source, bool $opened = false, array $visit = []): void
{
    cameAndDid($browser, '05 10:00', $opened ? [AnalyticsStep::Arrived, AnalyticsStep::PostOpened] : [AnalyticsStep::Arrived], visit: ['source_key' => $source, ...$visit]);
}

/** The page's Overview, its figures read. */
function overviewWith(array $address = []): Testable
{
    return Livewire::withQueryParams(['period' => '30d', ...$address])->test(GrowthAnalyticsPage::class)->call('load');
}

/** The column of the goal chosen, read: each row's figures by the source, the others and all. */
function goalColumn(Testable $page): array
{
    $column = Livewire::test(SourceGoals::class, $page->viewData('goals')['given']);

    if ($column->viewData('state') === 'reading') {
        $column->call('readFigures');
    }

    return array_map(fn (array $cell): string => trim($cell['reached'].' '.$cell['share']), $column->viewData('figures'));
}

it('counts how many of each source’s people reached the goal chosen, the others together and all', function () {
    config(['analytics.sources_top' => 2]);
    cameBySource('ann', 'reddit:organic', opened: true);
    cameBySource('bob', 'reddit:organic');
    cameBySource('cat', 'reddit:organic');
    cameBySource('dan', 'google:organic', opened: true);
    cameBySource('eve', 'google:organic', opened: true);
    cameBySource('fay', AnalyticsSource::DIRECT, opened: true);
    fillAnalyticsRollup();
    readMoments();

    $page = overviewWith(['goal' => (string) $this->readers->id]);

    expect($page->viewData('goals')['given']['sources'])->toBe(['google:organic', 'reddit:organic'])
        // One person is too few for a share.
        ->and(goalColumn($page))->toBe(['rest' => '1 —', 'all' => '4 66.7%', 'of google:organic' => '2 100.0%', 'of reddit:organic' => '1 33.3%']);
    $page->assertSeeHtmlInOrder(['columnheader">Activated<', 'Reached “Opened a post”', 'columnheader">Human-like<']);
});

it('counts the visits before sources were recorded under their own row', function () {
    cameBySource('ann', 'reddit:organic');
    cameBySource('bob', 'reddit:organic');
    cameAndDid('old', '05 10:00', [AnalyticsStep::Arrived, AnalyticsStep::PostOpened], visit: ['source_key' => null]);
    fillAnalyticsRollup();
    readMoments();

    expect(goalColumn(overviewWith(['goal' => (string) $this->readers->id])))->toMatchArray(['of ' => '1 —', 'rest' => '0 —', 'of reddit:organic' => '0 0.0%']);
});

it('counts a source listed for being chosen though it is too small to be among those read', function () {
    app()->when(FunnelReadings::class)->needs('$most')->give(2);
    config(['analytics.sources_top' => 2]);

    foreach (['ann' => 'reddit:organic', 'bob' => 'reddit:organic', 'cat' => 'google:organic', 'dan' => 'google:organic'] as $browser => $source) {
        cameBySource($browser, $source);
    }

    cameBySource('eve', 'bing:organic', opened: true);
    fillAnalyticsRollup();
    readMoments();
    $page = overviewWith(['goal' => (string) $this->readers->id, 'source' => 'bing:organic']);

    expect($page->viewData('goals')['given']['sources'])->toContain('bing:organic')
        ->and(goalColumn($page))->toMatchArray(['of bing:organic' => '1 —', 'rest' => '0 0.0%', 'all' => '1 20.0%']);
});

it('counts each person where they were counted, of a source too small to be among those read, and of the visits before sources were recorded', function () {
    app()->when(FunnelReadings::class)->needs('$most')->give(1);

    foreach (['ann', 'bob', 'cat'] as $browser) {
        cameBySource($browser, 'reddit:organic', opened: true);
    }

    cameBySource('eve', 'bing:organic', opened: true);
    // Came by the small one too, once they had got there by the other.
    cameAndDid('ann', '06 10:00', [AnalyticsStep::Arrived], visit: ['source_key' => 'bing:organic', 'known' => true]);
    cameAndDid('old', '05 10:00', [AnalyticsStep::Arrived, AnalyticsStep::PostOpened], visit: ['source_key' => null]);
    fillAnalyticsRollup();
    readMoments();
    $given = [...overviewWith(['goal' => (string) $this->readers->id])->viewData('goals')['given'], 'sources' => ['bing:organic', '', 'nobody:organic']];
    $read = Livewire::test(SourceGoals::class, $given)->call('readFigures')->get('read');
    $entered = fn (array $kept): array => [FunnelFigures::fromArray($kept)->people[0], FunnelFigures::fromArray($kept)->converted()];

    expect(array_map($entered, $read['sources']))->toEqual(['of bing:organic' => [1, 1], 'of ' => [1, 1], 'of nobody:organic' => [0, 0]])
        ->and($entered($read['rest']))->toBe([3, 3])->and($entered($read['all']))->toBe([5, 5]);
});

it('counts again of other days alone: not of another order, but once midnight moved a period on', function () {
    cameBySource('ann', 'reddit:organic', opened: true);
    cameBySource('bob', 'reddit:organic');
    cameBySource('cat', 'google:organic', opened: true);
    fillAnalyticsRollup();
    readMoments();
    $page = overviewWith(['goal' => (string) $this->readers->id]);
    $key = $page->viewData('goals')['key'];

    expect($page->set('sort', array_key_last(GrowthAnalyticsPage::SORTS))->viewData('goals')['key'])->toBe($key);
    $this->travel(1)->day();
    expect($page->call('$refresh')->viewData('goals')['key'])->not->toBe($key);
});

it('counts those who came in the period chosen alone', function () {
    cameAndDid('ann', '15 10:00', [AnalyticsStep::Arrived, AnalyticsStep::PostOpened], visit: ['source_key' => 'reddit:organic']);
    cameBySource('bob', 'reddit:organic', opened: true);
    cameBySource('cat', 'reddit:organic');
    fillAnalyticsRollup();
    readMoments();
    $goal = ['goal' => (string) $this->readers->id];

    expect(goalColumn(overviewWith([...$goal, 'period' => 'custom', 'from' => '2026-11-12', 'to' => '2026-11-20']))['of reddit:organic'])->toBe('1 —')
        ->and(goalColumn(overviewWith([...$goal, 'period' => '30d']))['of reddit:organic'])->toBe('2 66.7%');
});

it('leaves the table as it was until a goal is chosen, and keeps the one chosen in the address', function () {
    cameBySource('ann', 'reddit:organic', opened: true);
    fillAnalyticsRollup();
    readMoments();

    $page = overviewWith();
    $page->assertDontSeeLivewire(SourceGoals::class)->assertDontSee('Reached “')->assertDontSeeHtml('data-testid="source-goal"');
    $offered = array_column($page->viewData('goals')['options'], 'label');
    expect(array_slice($offered, 0, 2))->toBe(['None', 'Opened a post'])->and($offered)->toContain('Account confirmed');

    $page->set('goal', (string) $this->readers->id)->assertSeeLivewire(SourceGoals::class)->assertSet('goal', (string) $this->readers->id);
    // The rest of the page is as it was read before.
    $queries = 0;
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries += str_contains($query->sql, 'analytics_visits') ? 1 : 0;
    });
    $page->set('goal', '');
    expect($queries)->toBe(0);
    $page->assertDontSeeLivewire(SourceGoals::class);
});

it('takes no address for a goal that isn’t one', function (mixed $goal) {
    keptFunnel('Not a goal');
    cameBySource('ann', 'reddit:organic');
    fillAnalyticsRollup();
    readMoments();

    overviewWith(['goal' => $goal])->assertDontSeeLivewire(SourceGoals::class)->assertSet('goal', '');
})->with(['words' => 'abc', 'none there' => '999999', 'a list' => [['1']], 'a plain funnel' => fn (): string => (string) keptFunnel('Plain')->id]);

it('offers no goal while funnels are switched off', function () {
    config(['analytics.funnels.enabled' => false]);
    cameBySource('ann', 'reddit:organic');
    fillAnalyticsRollup();

    $page = overviewWith(['goal' => (string) $this->readers->id]);
    expect($page->viewData('goals'))->toBeNull();
    $page->assertDontSeeLivewire(SourceGoals::class)->assertDontSee('Open as a funnel');
});

it('counts the device chosen alone, whatever source and campaign are chosen', function () {
    cameBySource('ann', 'reddit:organic', opened: true, visit: ['device' => TrafficDevice::Desktop]);
    cameBySource('bob', 'reddit:organic', opened: true, visit: ['device' => TrafficDevice::Mobile]);
    cameBySource('cat', 'google:organic', visit: ['device' => TrafficDevice::Mobile]);
    fillAnalyticsRollup();
    readMoments();
    $goal = ['goal' => (string) $this->readers->id];

    expect(goalColumn(overviewWith([...$goal, 'device' => 'mobile']))['all'])->toBe('1 50.0%')
        ->and(goalColumn(overviewWith([...$goal, 'source' => 'google:organic']))['all'])->toBe('2 66.7%');
});

it('says so of a goal that lets nobody of the device in, and of one gone since', function () {
    cameBySource('ann', 'reddit:organic', visit: ['device' => TrafficDevice::Mobile]);
    fillAnalyticsRollup();
    readMoments();
    $desktop = keptFunnel('On a desktop', attributes: ['is_goal' => true, 'definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::PostOpened], audience: ['device' => 'desktop'])->toArray()]);
    $page = overviewWith(['goal' => (string) $desktop->id, 'device' => 'mobile']);
    $given = $page->viewData('goals')['given'];

    $column = Livewire::test(SourceGoals::class, $given)->assertSee('“On a desktop” can’t be counted of this device alone');
    expect([$column->viewData('state'), $column->viewData('figures')['all']['reached']])->toBe(['uncounted', '—']);

    $desktop->delete();
    $column->call('refreshFigures')->assertSee('The goal chosen is gone');
});

it('shows at once what was read before, and reads it again when asked', function () {
    cameBySource('ann', 'reddit:organic', opened: true);
    fillAnalyticsRollup();
    readMoments();
    $given = overviewWith(['goal' => (string) $this->readers->id])->viewData('goals')['given'];

    $column = Livewire::test(SourceGoals::class, $given);
    expect([$column->viewData('state'), $column->viewData('figures')])->toBe(['reading', null]);
    $column->call('readFigures')->assertSee('Goal read 12:00 UTC');

    cameBySource('bob', 'reddit:organic', opened: true);
    fillAnalyticsRollup();
    readMoments();
    $this->travel(2)->minutes();
    $another = Livewire::test(SourceGoals::class, $given)->assertSee('Goal read 12:00 UTC');
    expect($another->viewData('figures')['all']['reached'])->toBe('1');

    $another->call('refreshFigures');
    expect([$another->viewData('state'), $another->viewData('figures')])->toBe(['reading', null]);
    expect($another->call('readFigures')->assertSee('Goal read 12:02 UTC')->viewData('figures')['all']['reached'])->toBe('2');
});

it('counts nothing while the steps of the visits are brought up to date, and says when it couldn’t', function () {
    cameBySource('ann', 'reddit:organic', opened: true);
    fillAnalyticsRollup();
    readMoments();
    $given = overviewWith(['goal' => (string) $this->readers->id])->viewData('goals')['given'];

    AnalyticsRollupState::current()->forceFill(['moments_filled_at' => null])->save();
    app()->forgetScopedInstances();
    $column = Livewire::test(SourceGoals::class, $given)->assertSee('no goal can be counted for now');
    expect([$column->viewData('state'), $column->viewData('figures')['all']['reached']])->toBe(['unread', '—']);

    readMoments();
    app()->forgetScopedInstances();
    Exceptions::fake();
    $column = Livewire::test(SourceGoals::class, $given);
    DB::listen(fn (QueryExecuted $query) => str_contains($query->sql, 'analytics_moments') ? throw new RuntimeException('Too long.') : null);
    $column->call('readFigures')->assertSee('Not counted')->assertSee('Count again');
    expect($column->viewData('state'))->toBe('failed');
    Exceptions::assertReported(RuntimeException::class);
});

it('answers only who may open Analytics, and nobody while funnels are switched off', function () {
    config(['analytics.funnels.enabled' => false]);
    Livewire::test(SourceGoals::class, ['goal' => $this->readers->id])->assertForbidden();
    config(['analytics.funnels.enabled' => true]);
    $this->actingAs(User::factory()->create(['role' => UserRole::Moderator]));

    Livewire::test(SourceGoals::class, ['goal' => $this->readers->id])->assertForbidden();
});
