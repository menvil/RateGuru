<?php

use App\Actions\Traffic\SyncTrafficNetworkAction;
use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficBlockMethod;
use App\Enums\TrafficConnectionStatus;
use App\Enums\TrafficConnector;
use App\Enums\TrafficConnectorFailure;
use App\Models\TrafficApiConnection;
use App\Models\TrafficBlock;
use App\Models\TrafficCampaign;
use App\Models\TrafficSource;
use App\Models\TrafficSpendDay;
use App\Services\Traffic\Connectors\ClickaineConnector;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorRegistry;
use App\Services\Traffic\Connectors\ConnectorSession;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * Clickaine answers here as the API file its panel shows says it does (saved
 * 26 December 2026): a campaign with rules of its own and the filters it
 * names, and a filter by what it allows and what it blocks apart. A report's
 * rows, which the file leaves out, are as the panel's own script reads them:
 * under `stats`, a host twice where two publishers sold it.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['api_key' => 'caine-k']);
});

afterEach(function () {
    // Never a bid, a budget, a campaign started or stopped, nor money: what is written is what a filter blocks, and which filters a campaign names.
    Http::assertNotSent(fn (Request $request): bool => ! $request->hasHeader('X-Clickaine-API-Key', 'caine-k') || ! str_starts_with($request->url(), 'https://api.clickaine.com/') || match ($request->method()) {
        'GET' => preg_match('#/campaigns/\d+/#', $request->url()) === 1,
        'POST', 'PUT' => ! str_contains($request->url(), '/v1/public/advertiser/targets/disallowed?') || array_diff(array_keys($request->data()), ['hosts', 'mainstreamHostIDs']) !== [],
        'PATCH' => preg_match('#/v1/public/advertiser/campaign/\d+$#', $request->url()) !== 1 || array_keys($request->data()) !== ['targets'],
        default => true,
    });
});

it('reads a turn: a day by campaign and source in one report, what the campaigns say of themselves and what they block', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::Clickaine, 'preset_key' => 'clickaine', 'reporting_timezone' => 'UTC', 'link_params' => config('traffic_presets.presets.clickaine.link_params')]);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::Clickaine, 'credentials' => ['api_key' => 'caine-k'], 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null]);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '404']);
    $filters = [31 => clickaineFilter(['hosts' => [111], 'sites' => [402]])];
    clickaineNetwork($filters, campaign: ['targets' => [31], 'target' => clickaineTarget(blocks: ['hosts' => [77]])], rows: ['2026-11-16' => [
        clickaineRow(555, 900111, 1.25, 2500),
        clickaineRow(555, 900111, 0.0005, 3, publisher: 9),
        clickaineRow(555, 900222, 0.5, 900),
        // Of the same account, sent elsewhere.
        clickaineRow(7, 900111, 4, 10),
    ]]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->block_lists_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 12:15:00')
        ->and(TrafficSpendDay::query()->orderByDesc('amount')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())
        ->toBe([
            [$campaign->id, '2026-11-16', '900111', '', '1.25050000', 0, 2503],
            [$campaign->id, '2026-11-16', '900222', '', '0.50000000', 0, 900],
        ])
        ->and($campaign->fresh())->name->toBe('Tier 1 pops')->format->toBe('Popunder')->countries->toBe(['US', 'DE'])
        ->bid_model->toBe('cpm')->bid_mobile->toBe('0.250000')->bid_desktop->toBe('0.250000')->daily_budget->toBe('50.00')
        ->and(TrafficBlock::query()->orderBy('ref')->get()->map(fn (TrafficBlock $block): array => [$block->level, $block->ref, $block->method])->all())->toBe([
            [TrafficBlockLevel::Site, '111', TrafficBlockMethod::Panel],
            [TrafficBlockLevel::Site, '77', TrafficBlockMethod::Panel],
        ])
        // The campaigns are listed once a turn, and a day is one call.
        ->and(Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/advertiser/campaigns?')))->toHaveCount(1)
        ->and(Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/advertiser/stats/')))->toHaveCount(2);

    Http::assertSent(fn (Request $request): bool => str_starts_with(rawurldecode($request->url()), 'https://api.clickaine.com/v2/public/advertiser/stats/campaign,source?from=2026-11-16 00:00:00&to=2026-11-16 23:59:59&timeZone=UTC&timezone=UTC&'));
});

it('opens an account by its balance', function (mixed $balance, ?TrafficConnectorFailure $failure) {
    Http::fake(['*/v1/public/finance/balance' => Http::response($balance)]);
    $verify = fn () => clickaine()->verify($this->session);

    $failure === null
        ? expect($verify())->currency->toBe('USD')
        : expect($verify)->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
})->with([
    'a balance' => [['balanceCommon' => 150.398692, 'balanceReal' => 150.398692], null],
    'no balance' => [['balance' => 1], TrafficConnectorFailure::UnexpectedResponse],
]);

it('reads every page of a day, and says when its rows don’t add up to the whole', function (float $total, bool $complete) {
    $filters = [];
    clickaineNetwork($filters, rows: ['2026-11-16' => array_map(fn (int $host): array => clickaineRow(555, 900000 + $host, 0.01, 1), range(1, 301))], report: fn (array $report): array => [...$report, 'overallTotal' => ['spendings' => $total]]);

    expect(clickaine()->spendForDay($this->session, '2026-11-16', ['555']))->complete->toBe($complete)->rows->toHaveCount(301)
        ->and(Http::recorded()->map(function (array $pair): string {
            parse_str((string) parse_url($pair[0]->url(), PHP_URL_QUERY), $query);

            return $query['offset'].'-'.$query['limit'];
        })->all())->toBe(['0-300', '300-300']);
})->with(['whole' => [3.01, true], 'a row short' => [3.05, false]]);

it('takes no rows for a day with no spend, and refuses a report of another shape', function (Closure $spoil, bool $refused = true) {
    $filters = [];
    clickaineNetwork($filters, rows: ['2026-11-16' => [clickaineRow(555, 900111, 1.25, 2500)]], report: $spoil);
    $day = fn () => clickaine()->spendForDay($this->session, '2026-11-16', ['555']);

    $refused
        ? expect($day)->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse))
        : expect($day())->complete->toBeTrue()->rows->toBe([]);
})->with([
    'nothing that day' => [fn (array $report): array => ['stats' => null, 'overallTotal' => ['spendings' => 0], 'rows' => 0, 'totalRows' => 0], false],
    'a cost of no row' => [fn (array $report): array => [...$report, 'stats' => [], 'rows' => 0, 'totalRows' => 0]],
    'rows under another word' => [fn (array $report): array => ['data' => $report['stats'], ...array_diff_key($report, ['stats' => true])]],
    'a page that doesn’t come' => [fn (array $report): array => [...$report, 'stats' => [], 'totalRows' => 137]],
    'no count of its rows' => [fn (array $report): array => array_diff_key($report, ['totalRows' => true])],
    'no total of every row' => [fn (array $report): array => array_diff_key($report, ['overallTotal' => true])],
    'no campaign' => [fn (array $report): array => array_replace_recursive($report, ['stats' => [['campaignID' => null]]])],
    'no source' => [fn (array $report): array => array_replace_recursive($report, ['stats' => [['pageHostID' => null]]])],
    'no cost' => [fn (array $report): array => array_replace_recursive($report, ['stats' => [['spendings' => null]]])],
]);

it('reads of a campaign what it says of itself, leaving out one the account doesn’t have', function (array $says, array $expected) {
    $filters = [];
    clickaineNetwork($filters, campaign: $says);

    expect(array_map(fn ($campaign): array => [$campaign->id, $campaign->format, $campaign->countries, $campaign->bidModel, $campaign->bidMobile, $campaign->dailyBudget], clickaine()->campaigns($this->session, ['404', 'a click made up', '555'])))->toBe([['555', ...$expected]]);
})->with([
    'a price a click, everywhere, no limit' => [fn (): array => ['adFormat' => 'nativeAds', 'payType' => 'cpc', 'dailyBudget' => 0, 'target' => clickaineTarget(allows: null, blocks: null)], ['Native ads', [], 'click', '0.250000', '0.00']],
    'everywhere but one country, by SmartBid' => [fn (): array => ['autobidder' => true, 'target' => clickaineTarget(allows: [], blocks: ['countries' => [6252001]])], ['Popunder', null, null, null, '50.00']],
    'a country not on the network’s list, paid by the conversion' => [fn (): array => ['payType' => 'cpa', 'target' => clickaineTarget(allows: ['countries' => [6252001, 99]])], ['Popunder', null, null, null, '50.00']],
]);

it('blocks in a filter this campaign alone names, and takes nothing off one that others name too', function () {
    $filters = [
        31 => clickaineFilter(['hosts' => [111, 222]]),
        // This campaign's alone, but one of publishers to allow: nothing is added to it.
        32 => clickaineFilter(['hosts' => [333]], ['publishers' => [9]]),
        33 => clickaineFilter(['hosts' => [], 'publishers' => [8]]),
    ];
    clickaineNetwork($filters, campaign: ['targets' => [31, 32, 33], 'target' => clickaineTarget(blocks: ['hosts' => [444]])], shared: [31]);
    $apply = fn (array $add, array $remove) => clickaine()->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, $add, $remove);

    expect($apply(['555001', 'example.com', '111'], ['222', '333', '444']))->applied->toBeFalse()->httpStatus->toBe(200)->listed->toBe(['444', '111', '222', '555001'])
        ->and(sentToClickaine())->toBe([
            ['PUT', '/targets/disallowed?id=32', ['hosts' => []]],
            ['PUT', '/targets/disallowed?id=33', ['hosts' => [555001]]],
        ])
        ->and($filters[33]['disallowed']['publishers'])->toBe([8]);
});

it('gives a campaign without a filter of its own a new one, beside those it names', function () {
    $filters = [31 => clickaineFilter(['hosts' => [402]])];
    clickaineNetwork($filters, campaign: ['targets' => [31]], shared: [31]);
    // One connector, as within a turn.
    $network = clickaine();

    expect($network->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['403', '404'], []))->applied->toBeTrue()->httpStatus->toBe(200)->listed->toBe(['402', '403', '404'])
        ->and($network->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['405'], ['403']))->applied->toBeTrue()->listed->toBe(['402', '404', '405'])
        ->and(sentToClickaine())->toBe([
            ['POST', '/targets/disallowed?name=RateGuru campaign 555 20261117120000', ['hosts' => [403, 404]]],
            ['PATCH', '/campaign/555', ['targets' => [31, 900]]],
            ['PUT', '/targets/disallowed?id=900', ['hosts' => [404, 405]]],
        ]);
});

it('blocks the sources of a mainstream campaign in the list kept for them', function () {
    $filters = [31 => clickaineFilter(['hosts' => [111], 'mainstreamHostIDs' => [222]])];
    clickaineNetwork($filters, campaign: ['targets' => [31], 'target' => clickaineTarget(allows: ['siteCategories' => [['category' => 'mainstream']]])]);

    expect(clickaine()->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['333'], []))->applied->toBeTrue()->listed->toBe(['222', '333'])
        ->and(sentToClickaine())->toBe([['PUT', '/targets/disallowed?id=31', ['mainstreamHostIDs' => [222, 333]]]]);
});

it('leaves alone a campaign that lists what to allow, and one whose filters it can’t read', function (Closure $says, TrafficConnectorFailure $failure) {
    $filters = [31 => clickaineFilter(['hosts' => [402]], ['hosts' => [1]])];
    clickaineNetwork($filters, campaign: $says());

    expect(fn () => clickaine()->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['403'], []))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure))
        ->and(sentToClickaine())->toBe([]);

    $read = clickaine()->blockLists($this->session, ['555', '404', 'a click made up', '7'], TrafficBlockLevel::Site);

    expect($read->lists)->toBe([7 => []])
        ->and($read->failure?->campaignId)->toBe($failure === TrafficConnectorFailure::Unsupported ? null : '555');
})->with([
    'sources to allow, on the campaign itself' => [fn (): array => ['target' => clickaineTarget(allows: ['hosts' => [402]])], TrafficConnectorFailure::Unsupported],
    'sources to allow, in a filter' => [fn (): array => ['targets' => [31]], TrafficConnectorFailure::Unsupported],
    'a filter it doesn’t find' => [fn (): array => ['targets' => [32]], TrafficConnectorFailure::UnexpectedResponse],
    'no word of its filters' => [fn (): array => ['targets' => 'none'], TrafficConnectorFailure::UnexpectedResponse],
    'no word of its sources' => [fn (): array => ['target' => ['allowed' => null, 'disallowed' => ['sites' => null]]], TrafficConnectorFailure::UnexpectedResponse],
]);

/** Clickaine's connector, as the registry gives it for a turn. */
function clickaine(): ClickaineConnector
{
    return app(ConnectorRegistry::class)->connector(TrafficConnector::Clickaine);
}

/** A row of a report by campaign and source. */
function clickaineRow(int $campaign, int $host, float $cost, int $impressions, int $publisher = 8): array
{
    return ['campaignID' => $campaign, 'campaignName' => "Campaign {$campaign}", 'publisherID' => $publisher, 'pageHostID' => $host, 'impressions' => (string) $impressions, 'clicks' => '0', 'spendings' => $cost];
}

/**
 * A set of rules, null for each kind it lists nothing of.
 *
 * @param  array<string, list<mixed>>  $rules
 * @return array<string, list<mixed>|null>
 */
function clickaineRules(array $rules): array
{
    return [...array_fill_keys(['sites', 'hosts', 'publishers', 'countries', 'domains', 'zones'], null), ...$rules];
}

/**
 * A campaign's own rules.
 *
 * @param  array<string, list<int>>|null  $allows
 * @param  array<string, list<int>>|null  $blocks
 */
function clickaineTarget(?array $allows = ['countries' => [6252001, 2921044]], ?array $blocks = []): array
{
    return ['allowed' => $allows === null ? null : clickaineRules($allows), 'disallowed' => $blocks === null ? null : clickaineRules($blocks), 'bid' => 0.25, 'creatives' => [739154]];
}

/**
 * @param  array<string, list<int>>  $blocks
 * @param  array<string, list<int>>  $allows
 */
function clickaineFilter(array $blocks, array $allows = []): array
{
    return ['name' => 'Junk', 'allowed' => clickaineRules(['mainstreamHostIDs' => [], ...$allows]), 'disallowed' => clickaineRules(['mainstreamHostIDs' => [], ...$blocks])];
}

/** @return list<array{0: string, 1: string, 2: array<string, mixed>}> the changes sent, in their order */
function sentToClickaine(): array
{
    return Http::recorded(fn (Request $request): bool => $request->method() !== 'GET')
        ->map(fn (array $pair): array => [$pair[0]->method(), str_replace('https://api.clickaine.com/v1/public/advertiser', '', rawurldecode($pair[0]->url())), $pair[0]->data()])->values()->all();
}

/**
 * Clickaine with campaigns 555, in what it says of itself, and 7, and the
 * filters given, by ID, changed as the calls change them. A new filter is
 * number 900.
 *
 * @param  array<int, array<string, mixed>>  $filters
 * @param  array<string, mixed>  $campaign  what campaign 555 says over what it says by itself
 * @param  list<int>  $shared  the filters campaign 7 names
 * @param  array<string, list<array<string, mixed>>>  $rows  a day's report
 * @param  Closure(array<string, mixed>): array<string, mixed>|null  $report  what is made of each report
 */
function clickaineNetwork(array &$filters, array $campaign = [], array $shared = [], array $rows = [], ?Closure $report = null): void
{
    $campaign = ['id' => 555, 'name' => 'Tier 1 pops', 'status' => 'active', 'adFormat' => 'popunder', 'payType' => 'cpm', 'autobidder' => false, 'dailyBudget' => 50, 'targets' => null, 'target' => clickaineTarget(), ...$campaign];

    Http::fake(['api.clickaine.com/*' => function (Request $request) use (&$filters, &$campaign, $shared, $rows, $report) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $page = fn (string $what, array $all) => Http::response([$what => array_slice($all, (int) $query['offset'], (int) $query['limit']), 'rows' => count($all), 'totalRows' => count($all)]);

        if ($path === '/v2/public/advertiser/stats/campaign,source') {
            $day = $rows[substr($query['from'], 0, 10)] ?? [];
            $shown = array_slice($day, (int) $query['offset'], (int) $query['limit']);
            $total = fn (array $of): array => ['impressions' => (string) array_sum(array_column($of, 'impressions')), 'clicks' => '0', 'spendings' => array_sum(array_column($of, 'spendings'))];
            $answer = ['stats' => $shown, 'total' => $total($shown), 'overallTotal' => $total($day), 'rows' => count($shown), 'totalRows' => count($day)];

            return Http::response($report === null ? $answer : $report($answer));
        }

        if ($path === '/v1/public/countries') {
            return Http::response([['id' => 6252001, 'name' => 'United States', 'iso3166v1Alpha2' => 'US'], ['id' => 2921044, 'name' => 'Germany', 'iso3166v1Alpha2' => 'DE'], ['id' => 5, 'name' => 'Nowhere', 'iso3166v1Alpha2' => null]]);
        }

        if ($path === '/v1/public/advertiser/campaigns') {
            return $page('campaigns', [$campaign, [...$campaign, 'id' => 7, 'targets' => $shared, 'target' => clickaineTarget()]]);
        }

        if ($path === '/v1/public/advertiser/campaign/555') {
            return Http::response($campaign = [...$campaign, ...$request->data()]);
        }

        if ($path === '/v1/public/advertiser/targets') {
            return $page('targets', array_map(fn (int $id): array => ['id' => $id, 'name' => $filters[$id]['name']], array_keys($filters)));
        }

        $rules = basename($path);

        if ($request->method() === 'POST') {
            $filters[900] = [...clickaineFilter($request->data()), 'name' => $query['name']];

            return Http::response($filters[900][$rules]);
        }

        if (! isset($filters[(int) $query['id']])) {
            return Http::response(['error' => ['code' => 404, 'uuid' => '0176a327', 'message' => 'Target Not Found']], 404);
        }

        if ($request->method() === 'PUT') {
            $filters[(int) $query['id']][$rules] = [...$filters[(int) $query['id']][$rules], ...$request->data()];
        }

        return Http::response($filters[(int) $query['id']][$rules]);
    }]);
}
