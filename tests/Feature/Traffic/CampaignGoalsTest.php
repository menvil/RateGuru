<?php

use App\Actions\Analytics\ArchiveFunnelAction;
use App\Actions\Analytics\DeleteFunnelAction;
use App\Actions\Analytics\SaveFunnelAction;
use App\Actions\Traffic\SaveTrafficCampaignAction;
use App\Enums\AnalyticsStep;
use App\Enums\BuiltInGoal;
use App\Enums\FunnelStepType;
use App\Enums\TrafficCampaignEventKind;
use App\Enums\TrafficCampaignStatus;
use App\Enums\TrafficChannel;
use App\Enums\TrafficDevice;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Filament\Pages\TrafficSourcesPage;
use App\Livewire\Admin\CampaignGoals;
use App\Livewire\Admin\FunnelList;
use App\Livewire\Admin\FunnelScreen;
use App\Models\AnalyticsRollupState;
use App\Models\Funnel;
use App\Models\Game;
use App\Models\TrafficCampaign;
use App\Models\TrafficCampaignEvent;
use App\Models\TrafficSource;
use App\Models\TrafficSpendDay;
use App\Models\TrafficVisit;
use App\Models\User;
use App\Queries\Traffic\CampaignsInStageQuery;
use App\Queries\Traffic\GoalUsesQuery;
use App\Support\Traffic\Money\TrafficMoney;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Traffic sources → Campaigns, Campaigns by goal: the goal each campaign is
 * judged by, given in its panel and kept with a line of its history; how many
 * of the people each campaign and banner brought reached a goal, the share of
 * those whose time is over, and what one cost, of one goal or two side by
 * side, narrowed as the page is and read a count at a time after the table is
 * drawn; and a goal campaigns are judged by, which is archived but neither
 * deleted nor made a plain funnel.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00:00'));
    config(['analytics.funnels.enabled' => true, 'analytics.row_min_denominator' => 2]);
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
    $this->source = TrafficSource::factory()->create(['name' => 'PopAds']);
    $this->one = TrafficCampaign::factory()->create(['source_id' => $this->source->id, 'name' => 'US popunder', 'external_id' => '1001', 'status' => TrafficCampaignStatus::Active]);
    $this->other = TrafficCampaign::factory()->create(['source_id' => $this->source->id, 'name' => 'DE popunder', 'external_id' => '1002', 'status' => TrafficCampaignStatus::Active]);
    $this->readers = keptFunnel('Opened a post', [FunnelStepType::Landed, FunnelStepType::PostOpened], ['is_goal' => true]);
    readMoments();
});

/** Somebody who came by a paid click of a campaign, or of a banner, at “day hour:minute” of November 2026, and did as told. */
function cameByAd(string $browser, TrafficCampaign|TrafficSource $ad, string $at, array $did = [AnalyticsStep::Arrived], array $visit = []): TrafficVisit
{
    $campaign = $ad instanceof TrafficCampaign ? $ad : null;
    $source = $campaign->source_id ?? $ad->id;

    return cameAndDid($browser, $at, $did, visit: [
        'channel' => $campaign === null ? TrafficChannel::Placement : TrafficChannel::Network,
        'source_id' => $source,
        'campaign_id' => $campaign?->id,
        'click_hash' => hash('sha256', $browser.$at),
        'source_key' => 'paid:'.$source,
        'campaign_key' => $campaign === null ? null : 'paid:'.$campaign->id,
        ...$visit,
    ]);
}

/** The table as the page gives it, everything it shows read. */
function goalsRead(array $given = []): Testable
{
    $table = Livewire::test(CampaignGoals::class, ['period' => '30d', ...$given]);

    for ($asked = 0; $asked < 10 && $table->viewData('waiting') > 0; $asked++) {
        $table->call('readNext');
    }

    return $table;
}

/** @return array<string, array<string, mixed>> the rows by the name of the campaign or the banner */
function goalRows(Testable $table): array
{
    return array_column($table->viewData('rows'), null, 'name');
}

/** What a goal's three figures say. */
function goalSays(array $cell): array
{
    return [$cell['reached'], $cell['share'], $cell['cost']];
}

it('counts how many of each campaign’s and banner’s people reached a goal, and what one of them cost', function () {
    $banner = TrafficSource::factory()->placement()->create(['name' => 'Forum banner']);
    cameByAd('ann', $this->one, '05 10:00', [AnalyticsStep::Arrived, AnalyticsStep::PostOpened], ['spend' => '1.50']);
    cameByAd('bob', $this->one, '05 11:00', visit: ['spend' => '0.50']);
    cameByAd('cat', $this->other, '06 10:00', visit: ['spend' => '4.00']);
    cameByAd('dan', $this->other, '06 11:00', visit: ['spend' => '1.00']);
    cameByAd('eve', $banner, '07 10:00', [AnalyticsStep::Arrived, AnalyticsStep::PostOpened]);
    TrafficSpendDay::factory()->create(['source_id' => $banner->id, 'campaign_id' => null, 'network_day' => '2026-11-07', 'amount' => '3', 'allocated_amount' => '0', 'counted' => true]);
    cameAndDid('direct', '07 12:00', [AnalyticsStep::Arrived, AnalyticsStep::PostOpened]);
    fillAnalyticsRollup();
    readMoments();

    $rows = goalRows(goalsRead(['goal' => (string) $this->readers->id]));

    expect(array_keys($rows))->toBe(['DE popunder', 'Forum banner', 'US popunder'])
        ->and(goalSays($rows['US popunder']['cells'][0]))->toBe(['1', '50.0%', '$2.00'])
        ->and(goalSays($rows['DE popunder']['cells'][0]))->toBe(['0', '0.0%', '—'])
        // One person is too few for a share.
        ->and(goalSays($rows['Forum banner']['cells'][0]))->toBe(['1', '—', '$3.00'])
        ->and([$rows['US popunder']['visits'], $rows['US popunder']['spend']])->toBe(['2', '$2.00']);
});

it('counts what no visit took of a campaign’s spend, as the tables above do, but not while the visits are narrowed', function () {
    $banner = TrafficSource::factory()->placement()->create(['name' => 'Forum banner']);
    cameByAd('ann', $this->one, '05 10:00', [AnalyticsStep::Arrived, AnalyticsStep::PostOpened], ['spend' => '1.50', 'device' => TrafficDevice::Mobile]);
    cameByAd('eve', $banner, '07 10:00', [AnalyticsStep::Arrived, AnalyticsStep::PostOpened], ['device' => TrafficDevice::Mobile]);

    // A day billed to each campaign that nobody came by it, and the banner's price of one.
    foreach ([[$this->source->id, $this->one->id, '10'], [$this->source->id, $this->other->id, '4'], [$banner->id, null, '3']] as [$source, $campaign, $amount]) {
        TrafficSpendDay::factory()->create(['source_id' => $source, 'campaign_id' => $campaign, 'network_day' => '2026-11-09', 'amount' => $amount, 'allocated_amount' => '0', 'counted' => true]);
    }

    fillAnalyticsRollup();
    readMoments();
    $spent = fn (array $where): array => array_map(fn (array $row): array => [$row['visits'], $row['spend'], $row['cells'][0]['cost']], goalRows(goalsRead(['goal' => (string) $this->readers->id, 'where' => $where])));

    expect($spent([]))->toEqual(['US popunder' => ['1', '$11.50', '$11.50'], 'DE popunder' => ['0', '$4.00', '—'], 'Forum banner' => ['1', '$3.00', '$3.00']])
        ->and($spent(['campaign_id' => $this->one->id]))->toEqual(['US popunder' => ['1', '$11.50', '$11.50']])
        ->and($spent(['device' => 'mobile']))->toEqual(['US popunder' => ['1', '$1.50', '$1.50'], 'Forum banner' => ['1', '$0.00', '—']]);

    $page = Livewire::withQueryParams(['tab' => 'campaigns', 'period' => '30d'])->test(TrafficSourcesPage::class)->call('load');
    $above = fn (): array => [...array_map(fn (array $row): string => TrafficMoney::format($row['figures']->spend), array_column($page->viewData('campaignGroups')[0]['rows'], null, 'name')), 'Forum banner' => TrafficMoney::format($page->viewData('placements')[0]['paid'])];
    expect($above())->toEqual(['US popunder' => '$11.50', 'DE popunder' => '$4.00', 'Forum banner' => '$3.00']);

    $page->set('device', 'mobile');
    expect($above())->toEqual(['US popunder' => '$1.50', 'DE popunder' => '$0.00', 'Forum banner' => '$0.00']);
});

it('counts whoever came by both for the ad network once the page is narrowed to it, and for the banner once to those', function () {
    $banner = TrafficSource::factory()->placement()->create(['name' => 'Forum banner']);
    // Reached it by the banner first, then again by the campaign.
    cameByAd('ann', $banner, '05 10:00', [AnalyticsStep::Arrived, AnalyticsStep::PostOpened]);
    cameByAd('ann', $this->one, '15 10:00', [AnalyticsStep::Arrived, AnalyticsStep::PostOpened]);
    fillAnalyticsRollup();
    readMoments();
    $reached = fn (array $where): array => array_map(fn (array $row): string => $row['cells'][0]['reached'], goalRows(goalsRead(['goal' => (string) $this->readers->id, 'where' => $where])));

    expect($reached([]))->toEqual(['US popunder' => '0', 'Forum banner' => '1'])
        ->and($reached(['channel' => 'network']))->toBe(['US popunder' => '1'])
        ->and($reached(['channel' => 'placement']))->toBe(['Forum banner' => '1']);
});

it('counts a banner whole, whichever campaigns its links are tagged with', function () {
    $banner = TrafficSource::factory()->placement()->create(['name' => 'Forum banner']);
    cameByAd('ann', $banner, '07 10:00', [AnalyticsStep::Arrived, AnalyticsStep::PostOpened], ['campaign_key' => 'tag:spring']);
    cameByAd('bob', $banner, '07 11:00', [AnalyticsStep::Arrived, AnalyticsStep::PostOpened], ['campaign_key' => 'tag:autumn']);
    cameByAd('cat', $banner, '07 12:00');
    cameByAd('dan', $banner, '07 13:00');
    fillAnalyticsRollup();
    readMoments();

    expect(goalSays(goalRows(goalsRead(['goal' => (string) $this->readers->id]))['Forum banner']['cells'][0]))->toBe(['2', '50.0%', '—']);
});

it('judges each campaign by its own goal, the confirmed account where it has none, beside a goal for all', function () {
    $this->one->forceFill(['goal_id' => $this->readers->id])->save();
    cameByAd('ann', $this->one, '05 10:00', [AnalyticsStep::Arrived, AnalyticsStep::PostOpened], ['spend' => '2']);
    cameByAd('bob', $this->other, '05 11:00', [AnalyticsStep::Arrived, AnalyticsStep::PostOpened], ['spend' => '3']);
    fillAnalyticsRollup();
    readMoments();

    $table = goalsRead(['with' => (string) $this->readers->id])->assertSee('Reached its goal')->assertSee('Reached “Opened a post”');
    $rows = goalRows($table);

    expect([$rows['US popunder']['goal']['name'], $rows['US popunder']['own']])->toBe(['Opened a post', true])
        ->and([$rows['DE popunder']['goal']['name'], $rows['DE popunder']['own']])->toBe([Funnel::query()->where('built_in', BuiltInGoal::Account)->sole()->name, false])
        ->and(array_column($rows['US popunder']['cells'], 'reached'))->toBe(['1', '1'])
        ->and(array_column($rows['DE popunder']['cells'], 'reached'))->toBe(['0', '1']);
});

it('narrows the people as the page narrows the visits', function (array $where, array $expected) {
    $game = Game::factory()->create();
    $where = array_map(fn (mixed $value): mixed => $value === 'its game' ? $game->id : ($value === 'its source' ? $this->source->id : ($value === 'one campaign' ? $this->one->id : $value)), $where);
    $did = [AnalyticsStep::Arrived, AnalyticsStep::PostOpened];
    cameByAd('ann', $this->one, '05 10:00', $did, ['device' => TrafficDevice::Mobile, 'country' => 'US', 'game_id' => $game->id, 'landing_key' => 'games.play:'.$game->id]);
    cameByAd('bob', $this->one, '05 11:00', $did, ['device' => TrafficDevice::Desktop, 'country' => 'DE']);
    cameByAd('cat', $this->other, '05 12:00', $did, ['device' => TrafficDevice::Desktop, 'country' => 'US']);
    fillAnalyticsRollup();
    readMoments();

    $rows = goalRows(goalsRead(['goal' => (string) $this->readers->id, 'where' => $where]));

    expect(array_map(fn (array $row): array => [$row['visits'], $row['cells'][0]['reached']], $rows))->toEqual($expected);
})->with([
    'everyone' => [[], ['US popunder' => ['2', '2'], 'DE popunder' => ['1', '1']]],
    'a device' => [['device' => 'mobile'], ['US popunder' => ['1', '1']]],
    'a country' => [['country' => 'US'], ['US popunder' => ['1', '1'], 'DE popunder' => ['1', '1']]],
    'a game' => [['game_id' => 'its game'], ['US popunder' => ['1', '1']]],
    'a source' => [['source_id' => 'its source'], ['US popunder' => ['2', '2'], 'DE popunder' => ['1', '1']]],
    'a campaign' => [['campaign_id' => 'one campaign'], ['US popunder' => ['2', '2']]],
    'banners alone' => [['channel' => 'placement'], []],
]);

it('says which filters leave a goal nobody, counting nothing for it', function () {
    $germans = keptFunnel('Germans who read', [FunnelStepType::Landed, FunnelStepType::PostOpened], ['is_goal' => true]);
    $germans->forceFill(['definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::PostOpened], audience: ['country' => 'DE'])->toArray()])->save();
    cameByAd('ann', $this->one, '05 10:00', visit: ['country' => 'US']);
    fillAnalyticsRollup();
    readMoments();

    $table = goalsRead(['goal' => (string) $germans->id, 'where' => ['country' => 'US']]);

    $table->assertSee('nobody here can reach it')->assertViewHas('waiting', 0);
    expect(goalRows($table)['US popunder']['cells'][0])->toBe(['state' => 'none']);
});

it('draws the table at once, then reads one count a request, the goals kept already with the visits', function () {
    cameByAd('ann', $this->one, '05 10:00', [AnalyticsStep::Arrived, AnalyticsStep::PostOpened]);
    fillAnalyticsRollup();
    readMoments();
    $given = ['period' => '30d', 'goal' => (string) $this->readers->id];
    $counted = 0;
    DB::listen(function ($query) use (&$counted): void {
        $counted += (int) str_contains($query->sql, 'people_1');
    });

    $table = Livewire::test(CampaignGoals::class, $given)->assertViewHas('rows', [])->assertSee('Counting');
    $table->call('readNext');
    expect(goalRows($table)['US popunder']['cells'][0])->toBe(['state' => 'reading'])->and($counted)->toBe(0);

    $table->call('readNext')->assertViewHas('waiting', 0)->assertSee('Figures read 12:00 UTC');
    expect(goalRows($table)['US popunder']['cells'][0]['reached'])->toBe('1')->and($counted)->toBe(1);

    Livewire::test(CampaignGoals::class, $given)->assertViewHas('waiting', 1)->call('readNext')->assertViewHas('waiting', 0);
    expect($counted)->toBe(1);

    $this->travel(2)->minutes();
    $table->call('refreshFigures')->assertViewHas('waiting', 1)->call('readNext')->call('readNext')->assertSee('Figures read 12:02 UTC');
    expect($counted)->toBe(2);
});

it('counts the campaigns’ own goals one a request, keeping of each the campaigns that have it', function () {
    $this->one->forceFill(['goal_id' => $this->readers->id])->save();
    cameByAd('ann', $this->one, '05 10:00', [AnalyticsStep::Arrived, AnalyticsStep::PostOpened]);
    cameByAd('bob', $this->other, '05 11:00', [AnalyticsStep::Arrived, AnalyticsStep::PostOpened]);
    fillAnalyticsRollup();
    readMoments();
    $counted = 0;
    DB::listen(function ($query) use (&$counted): void {
        $counted += (int) str_contains($query->sql, 'people_1');
    });
    $table = Livewire::test(CampaignGoals::class, ['period' => '30d']);

    foreach ([[2, 0], [1, 1], [0, 2]] as [$waiting, $so]) {
        $table->call('readNext')->assertViewHas('waiting', $waiting);
        expect($counted)->toBe($so);
    }

    expect(array_values(array_map(fn (array $read): array => array_keys($read['rows']), array_diff_key($table->get('read'), ['clicks' => true]))))->toEqualCanonicalizing([['c'.$this->one->id], ['c'.$this->other->id]]);
});

it('says the visits and the spend as they are now, whatever is kept of the goals', function () {
    $visit = cameByAd('ann', $this->one, '05 10:00', visit: ['spend' => '1']);
    fillAnalyticsRollup();
    readMoments();
    expect(goalRows(goalsRead())['US popunder']['spend'])->toBe('$1.00');

    $visit->forceFill(['spend' => '9'])->save();
    expect(goalRows(goalsRead())['US popunder']['spend'])->toBe('$9.00');
});

it('says of a campaign’s own goal why it can’t be counted', function () {
    $unpaid = keptFunnel('Friends', attributes: ['is_goal' => true, 'definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::PostOpened], audience: ['traffic' => 'unpaid'])->toArray()]);
    $broken = keptFunnel('Broken', attributes: ['is_goal' => true, 'definition' => ['steps' => []]]);
    $this->one->forceFill(['goal_id' => $unpaid->id])->save();
    $this->other->forceFill(['goal_id' => $broken->id])->save();
    cameByAd('ann', $this->one, '05 10:00');
    cameByAd('bob', $this->other, '05 11:00');
    fillAnalyticsRollup();
    readMoments();

    $table = goalsRead();

    expect(array_column($table->viewData('notes'), 'note', 'of'))->toHaveKeys(['Friends', 'Broken'])
        ->and(collect(goalRows($table))->map(fn (array $row): string => $row['cells'][0]['state'])->unique()->values()->all())->toBe(['none']);
    $table->assertSee('nobody here can reach it')->assertSee('Can no longer be counted');
});

it('says so when the goal chosen is gone, never taking each campaign’s own for it', function () {
    cameByAd('ann', $this->one, '05 10:00', [AnalyticsStep::Arrived, AnalyticsStep::PostOpened]);
    fillAnalyticsRollup();
    readMoments();
    $table = goalsRead(['goal' => (string) $this->readers->id]);
    app(DeleteFunnelAction::class)->handle($this->admin, $this->readers->id, 1);

    $looked = 0;
    DB::listen(function ($query) use (&$looked): void {
        $looked += (int) (str_contains($query->sql, 'funnels') && in_array($this->readers->id, $query->bindings, true));
    });
    $table->call('refreshFigures')->call('readNext')->assertViewHas('waiting', 0)->assertSee('Reached a goal no longer offered')->assertSee('Choose another above')->assertDontSee('Reached its goal');

    // Once a request, however many campaigns there are.
    expect(goalRows($table)['US popunder']['cells'])->toBe([['state' => 'none']])->and($looked)->toBeLessThanOrEqual(2);
});

it('leaves the other goals their figures when one can’t be counted', function () {
    Exceptions::fake();
    $this->one->forceFill(['goal_id' => $this->readers->id])->save();
    cameByAd('ann', $this->one, '05 10:00', [AnalyticsStep::Arrived, AnalyticsStep::PostOpened]);
    cameByAd('bob', $this->other, '05 11:00');
    fillAnalyticsRollup();
    readMoments();
    $table = Livewire::test(CampaignGoals::class, ['period' => '30d'])->call('readNext');
    $failed = false;
    DB::listen(function ($query) use (&$failed): void {
        if (! $failed && str_contains($query->sql, 'people_1')) {
            $failed = true;
            throw new RuntimeException('The count was cancelled.');
        }
    });

    $rows = goalRows($table->call('readNext')->call('readNext')->assertViewHas('waiting', 0)->assertSee('Not counted'));

    expect(collect($rows)->map(fn (array $row): string => $row['cells'][0]['state'])->sort()->values()->all())->toBe(['failed', 'read']);
    Exceptions::assertReported(RuntimeException::class);
});

it('lists the campaigns of the stage chosen, and says how many had no visits', function () {
    $this->other->forceFill(['status' => TrafficCampaignStatus::Archived])->save();
    cameByAd('ann', $this->one, '05 10:00');
    cameByAd('bob', $this->other, '05 11:00');
    TrafficCampaign::factory()->create(['source_id' => $this->source->id, 'name' => 'Quiet', 'status' => TrafficCampaignStatus::Active]);
    fillAnalyticsRollup();
    readMoments();

    expect(array_keys(goalRows(goalsRead()->assertSee('1 more had no visits in these days.'))))->toBe(['US popunder'])
        ->and(array_keys(goalRows(goalsRead(['stage' => 'archived']))))->toBe(['DE popunder']);

    goalsRead(['where' => ['source_id' => null]])->assertSee('Unpaid traffic has no campaign here')->assertViewHas('waiting', 0);

    // With a filter or a stage chosen it is those that leave no campaign, or no visits of it.
    goalsRead(['where' => ['campaign_id' => $this->other->id]])->assertSee('None is of the stage and the filters chosen above')->assertDontSee('with its first click');
    goalsRead(['where' => ['country' => 'FR']])->assertSee('among those the stage and the filters above leave');
});

it('finds the campaign the page is narrowed to however many are newer, by the name the other table has', function () {
    $old = TrafficCampaign::factory()->create(['source_id' => $this->source->id, 'name' => null, 'external_id' => '777', 'status' => TrafficCampaignStatus::New, 'first_click_at' => '2026-10-01']);
    TrafficCampaign::factory()->count(CampaignsInStageQuery::MOST)->create(['source_id' => $this->source->id, 'first_click_at' => '2026-11-01']);
    cameByAd('ann', $old, '05 10:00');
    fillAnalyticsRollup();
    readMoments();

    expect(array_keys(goalRows(goalsRead(['where' => ['campaign_id' => $old->id]]))))->toBe(['New campaign 777'])
        ->and($old->fill(['name' => 'Named'])->listedAs())->toBe('Named');
});

it('lists the campaigns anew once one is changed, counting nothing again', function () {
    $this->other->forceFill(['status' => TrafficCampaignStatus::Archived])->save();
    cameByAd('ann', $this->one, '05 10:00', [AnalyticsStep::Arrived, AnalyticsStep::PostOpened]);
    cameByAd('bob', $this->other, '05 11:00');
    fillAnalyticsRollup();
    readMoments();
    $table = goalsRead(['stage' => 'archived', 'goal' => (string) $this->readers->id]);
    // What goes to the browser and back is of those listed alone.
    expect(array_keys(goalRows($table)))->toBe(['DE popunder'])->and(array_keys($table->get('read')['clicks']['rows']))->toBe(['c'.$this->other->id]);

    $this->one->forceFill(['status' => TrafficCampaignStatus::Archived])->save();
    $counted = 0;
    DB::listen(function ($query) use (&$counted): void {
        $counted += (int) str_contains($query->sql, 'people_1');
    });
    $table->dispatch('campaigns-changed')->assertViewHas('waiting', 1)->call('readNext')->assertViewHas('waiting', 0);
    expect($counted)->toBe(0);

    expect(collect(goalRows($table))->map(fn (array $row): string => $row['cells'][0]['reached'])->sortKeys()->all())->toBe(['DE popunder' => '0', 'US popunder' => '1']);
});

it('asks for a shorter period than a goal is counted over, and waits for the steps to be brought up to date', function () {
    config(['analytics.max_range_days' => 20]);
    cameByAd('ann', $this->one, '05 10:00', visit: ['spend' => '2']);
    fillAnalyticsRollup();
    readMoments();

    $table = goalsRead()->assertSee('Goals are counted over 20 days at most')->assertViewHas('waiting', 0);
    expect(goalRows($table)['US popunder'])->spend->toBe('$2.00')->cells->toBe([['state' => 'none']]);

    config(['analytics.max_range_days' => 93]);
    $read = goalsRead();
    AnalyticsRollupState::current()->forceFill(['moments_filled_at' => null])->save();
    app()->forgetScopedInstances();
    $table = goalsRead()->assertSee('no goal can be counted for now')->assertViewHas('waiting', 0);
    expect(goalRows($table)['US popunder']['cells'])->toBe([['state' => 'none']]);

    // What was counted before stays as it was read.
    expect(goalRows($read->call('$refresh')->assertDontSee('no goal can be counted'))['US popunder']['cells'][0]['state'])->toBe('read');
});

it('is in Campaigns while funnels are on, with the goals and the filters of the address', function () {
    $plain = keptFunnel('Not a goal');
    $query = ['tab' => 'campaigns', 'goal' => (string) $this->readers->id, 'beside' => CampaignGoals::OWN];

    Livewire::withQueryParams($query)->test(TrafficSourcesPage::class)->call('load')
        ->assertSee('Campaigns by goal')
        ->assertViewHas('goals', fn (array $goals): bool => $goals['given']['goal'] === (string) $this->readers->id && $goals['given']['with'] === CampaignGoals::OWN
            && ! in_array((string) $this->readers->id, array_column($goals['besides'], 'value'), true)
            && ! in_array((string) $plain->id, array_column($goals['options'], 'value'), true))
        ->set('goalBeside', (string) $this->readers->id)->assertSet('goalBeside', '')
        ->set('goal', (string) $plain->id)->assertSet('goal', CampaignGoals::OWN)
        ->set('goal', ['x'])->assertSet('goal', CampaignGoals::OWN)
        ->set('goal', '9999999999999999999')->assertSet('goal', CampaignGoals::OWN);

    config(['analytics.funnels.enabled' => false]);
    Livewire::withQueryParams([...$query, 'camp' => (string) $this->one->id])->test(TrafficSourcesPage::class)->call('load')
        ->assertDontSee('Campaigns by goal')->assertViewHas('goals', null)->assertViewHas('campaign', fn (array $panel): bool => $panel['goals'] === null);
});

it('is nobody’s who may not open Traffic sources, and answers nobody while funnels are switched off', function () {
    $open = goalsRead();
    config(['analytics.funnels.enabled' => false]);
    $open->call('refreshFigures')->assertForbidden();
    config(['analytics.funnels.enabled' => true]);
    $this->actingAs(User::factory()->moderator()->create());

    Livewire::test(CampaignGoals::class, ['period' => '30d'])->assertForbidden();
});

it('gives a campaign its goal in its panel, a line of its history, and none again', function () {
    $page = Livewire::withQueryParams(['camp' => $this->one->id])->test(TrafficSourcesPage::class)
        ->assertSet('campaignDraft.goal_id', '')
        ->set('campaignDraft.goal_id', (string) $this->readers->id)
        ->call('saveCampaign')->assertHasNoErrors()->assertDispatched('campaigns-changed')->assertSee('Judged by the goal “Opened a post”');

    expect($this->one->refresh()->goal_id)->toBe($this->readers->id);

    $page->set('campaignDraft.goal_id', '')->call('saveCampaign')->assertHasNoErrors();

    expect($this->one->refresh()->goal_id)->toBeNull()
        ->and(TrafficCampaignEvent::query()->where('kind', TrafficCampaignEventKind::Goal)->count())->toBe(2);
});

it('takes a goal that is offered, or one archived the campaign has already', function () {
    $save = fn (int $goal): TrafficCampaign => app(SaveTrafficCampaignAction::class)->handle($this->admin, $this->one->refresh(), ['goal_id' => $goal], $this->one->lock_version);
    $plain = keptFunnel('Not a goal');

    expect(fn () => $save($plain->id))->toThrow(ValidationException::class, 'no longer offered')
        ->and(fn () => $save(999999))->toThrow(ValidationException::class, 'no longer offered');

    $save($this->readers->id);
    app(ArchiveFunnelAction::class)->handle($this->admin, $this->readers->id, $this->readers->refresh()->lock_version);
    $save($this->readers->id);
    expect($this->one->refresh()->goal_id)->toBe($this->readers->id);

    $this->one->forceFill(['goal_id' => null])->save();
    expect(fn () => $save($this->readers->id))->toThrow(ValidationException::class, 'no longer offered');

    // An editor that knows nothing of goals leaves the campaign's as it is.
    $this->one->forceFill(['goal_id' => $this->readers->id])->save();
    app(SaveTrafficCampaignAction::class)->handle($this->admin, $this->one->refresh(), ['name' => 'Renamed'], $this->one->lock_version);
    expect($this->one->refresh())->goal_id->toBe($this->readers->id)->name->toBe('Renamed');
});

it('keeps a goal campaigns are judged by: neither deleted nor made a plain funnel, naming them', function () {
    foreach ([$this->one, $this->other] as $campaign) {
        $campaign->forceFill(['goal_id' => $this->readers->id])->save();
    }

    $input = fn (bool $goal): array => ['name' => 'Read a post', 'definition' => $this->readers->definition, 'is_goal' => $goal];

    expect(fn () => app(DeleteFunnelAction::class)->handle($this->admin, $this->readers->id, 1))->toThrow(CannotManageTrafficException::class, '“PopAds · US popunder”')
        ->and(fn () => app(SaveFunnelAction::class)->handle($this->admin, $this->readers->id, $input(false), 1))->toThrow(CannotManageTrafficException::class, 'another goal')
        ->and(app(SaveFunnelAction::class)->handle($this->admin, $this->readers->id, $input(true), 1)->name)->toBe('Read a post');

    TrafficCampaign::query()->update(['goal_id' => null]);
    app(DeleteFunnelAction::class)->handle($this->admin, $this->readers->id, 2);
    expect($this->readers->refresh()->trashed())->toBeTrue();
});

it('says in Funnels which campaigns a goal is of, with no Delete for it', function () {
    $list = fn (): array => array_column(Livewire::test(FunnelList::class)->viewData('own'), null, 'name')['Opened a post'];
    expect($list())->keptFor->toBeNull()->meta->not->toContain('campaign');
    Livewire::test(FunnelScreen::class, ['funnelId' => $this->readers->id])->assertDontSee('The goal of')->assertSeeHtml('wire:click="delete(');

    $this->one->forceFill(['goal_id' => $this->readers->id])->save();

    expect($list())->keptFor->toBe('The goal of “PopAds · US popunder”. Archive it instead')->meta->toContain('Goal of 1 campaign');
    Livewire::test(FunnelList::class)->assertSee('Archive it instead')->assertDontSeeHtml('wire:click="delete(');
    Livewire::test(FunnelScreen::class, ['funnelId' => $this->readers->id])->assertSee('The goal of “PopAds · US popunder”')->assertDontSeeHtml('wire:click="delete(');

    // One archived already is told apart: there is only another goal to give.
    $this->readers->forceFill(['archived_at' => now()])->save();
    Livewire::test(FunnelScreen::class, ['funnelId' => $this->readers->id])->assertSee('Give them another first')->assertDontSee('Archive it instead');
    expect(fn () => app(DeleteFunnelAction::class)->handle($this->admin, $this->readers->id, 1))->toThrow(CannotManageTrafficException::class, 'Give them another goal first')
        ->and(array_column(Livewire::test(FunnelList::class)->call('toggleArchived')->viewData('archivedRows'), 'keptFor', 'name')['Opened a post'])->toEndWith('Give them another first');
});

it('names the first few campaigns of a goal and counts the rest', function () {
    expect(GoalUsesQuery::named(['A']))->toBe('“A”')
        ->and(GoalUsesQuery::named(['A', 'B', 'C', 'D', 'E']))->toBe('“A”, “B”, “C” and 2 more');
});
