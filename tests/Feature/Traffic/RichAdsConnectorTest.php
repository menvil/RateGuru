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
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorSession;
use App\Services\Traffic\Connectors\RichAdsConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * RichAds answers here as its API file does
 * (https://api.richads.com/public/doc/api.json, 2.0): statistics of the
 * account in pages, a campaign's as a bare list of rows named by
 * `groupKey1` and `groupKey2`, its sites under `blockList` and `whiteList`,
 * and a list written answered with the list as it now is.
 */

const RICHADS_SITES = ['a' => 'ffe503a2423fcc198934db135cb3f910', 'b' => 'fc9253c433d2855c0676b63752ee7a12', 'c' => 'fbf607a6ed7114e63b37f8469d6a5de6'];

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['api_key' => 'k']);
    $this->connector = new RichAdsConnector;
});

afterEach(function () {
    // Never a bid, a budget, a campaign started or paused, nor a whitelist: what is written is the sites a campaign blocks.
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET' && ($request->method() !== 'PUT' || preg_match('#/api/v2/campaigns/\d+/sources/blocklist$#', $request->url()) !== 1));
});

it('reads a turn: a day by campaign and then by site, what the campaigns say of themselves and whom they block', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::RichAds, 'preset_key' => 'richads', 'link_params' => config('traffic_presets.presets.richads.link_params')]);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::RichAds, 'credentials' => ['api_key' => 'k'], 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null]);

    // None of the account's: deleted there, another account's, made up in a click.
    foreach (['404', '403', 'made-up'] as $unknown) {
        TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => $unknown, 'name' => null]);
    }

    $campaigns = [555 => ['blockList' => [RICHADS_SITES['c']]], 556 => []];
    richadsNetwork($campaigns, ['2026-11-16' => [
        // Of the same account, sent elsewhere.
        556 => [richadsRow('2026-11-16', RICHADS_SITES['a'], 4, 1, 1)],
        555 => [richadsRow('2026-11-16', RICHADS_SITES['b'], 0.5, 0, 900), richadsRow('2026-11-16', RICHADS_SITES['a'], 1.25, 0, 2500)],
    ]]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->block_lists_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 12:15:00')
        ->and(TrafficSpendDay::query()->orderBy('site_ref')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '2026-11-16', RICHADS_SITES['b'], '', '0.50000000', 0, 900],
            [$campaign->id, '2026-11-16', RICHADS_SITES['a'], '', '1.25000000', 0, 2500],
        ])
        ->and($campaign->fresh())->name->toBe('US pops')->format->toBe('Popunder')->countries->toBe(['US'])->devices->toBe(['mobile'])
        ->bid_model->toBe('cpm')->bid_mobile->toBe('0.500000')->bid_desktop->toBe('0.500000')->daily_budget->toBe('100.00')
        ->and(TrafficBlock::query()->sole())->level->toBe(TrafficBlockLevel::Site)->ref->toBe(RICHADS_SITES['c'])->method->toBe(TrafficBlockMethod::Panel);
    // Only the campaign that cost something is asked for by site, and none the account doesn't have.
    expect(Http::recorded(fn (Request $request): bool => preg_match('#/campaigns/[^/]+/stats#', $request->url()) === 1)->map(fn (array $pair): string => str_replace('https://api.richads.com/api/v2', '', urldecode($pair[0]->url())))->values()->all())
        ->toBe(['/campaigns/555/stats?dateFrom=2026-11-16&dateTo=2026-11-16&groupBy=date,site-id']);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer k') && str_ends_with($request->url(), '/stats?dateFrom=2026-11-16&dateTo=2026-11-16&groupBy=campaign-id&page=1&perPage=100'));
});

it('never takes a campaign of someone else’s for a key refused, asked to block on it', function () {
    Http::fake(['*' => Http::response(['type' => 'Access denied', 'context' => []], 403)]);

    expect(fn () => $this->connector->applyBlockDelta($this->session, '403', TrafficBlockLevel::Site, [RICHADS_SITES['a']], []))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::Rejected));
});

it('reads every page of a day, and leaves it open while a campaign’s sites don’t add up to what it cost', function (float $cost, bool $complete) {
    Http::fake([
        '*/api/v2/stats?*' => fn (Request $request) => Http::response(['data' => [str_contains($request->url(), 'page=1&') ? ['groupKey1' => '556', 'spend' => 1] : ['groupKey1' => '555', 'spend' => $cost]], 'pagination' => ['totalPages' => 2, 'page' => str_contains($request->url(), 'page=1&') ? 1 : 2, 'perPage' => 1, 'totalItems' => 2]]),
        '*/campaigns/555/stats?*' => Http::response([richadsRow('2026-11-16', RICHADS_SITES['a'], 1.25, 3, 100)]),
    ]);

    expect($this->connector->spendForDay($this->session, '2026-11-16', ['555']))->complete->toBe($complete)->rows->toHaveCount($complete ? 1 : 2);
})->with(['whole' => [1.25, true], 'sites left out' => [1.5, false]]);

it('takes a day nothing was spent for one, and an answer of another shape for no report', function (array $day, array $sites, bool $read) {
    Http::fake(['*/api/v2/stats?*' => Http::response($day), '*/campaigns/555/stats?*' => Http::response($sites)]);
    $spend = fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['555']);

    $read
        ? expect($spend())->complete->toBeTrue()->rows->toBe([])
        : expect($spend)->toThrow(richadsFailure(TrafficConnectorFailure::UnexpectedResponse));
})->with(function () {
    $page = ['totalPages' => 1, 'page' => 1, 'perPage' => 100, 'totalItems' => 1];
    $spent = ['data' => [['groupKey1' => '555', 'spend' => 1]], 'pagination' => $page];

    return [
        'nothing spent' => [['data' => [], 'pagination' => [...$page, 'totalPages' => 0, 'totalItems' => 0]], [], true],
        'no rows' => [['pagination' => $page], [], false],
        'no pages' => [['data' => []], [], false],
        'another page' => [['data' => [], 'pagination' => [...$page, 'page' => 2]], [], false],
        'a campaign by its name' => [['data' => [['groupKey1' => 'US pops', 'spend' => 1]], 'pagination' => $page], [], false],
        'no spend' => [['data' => [['groupKey1' => '555']], 'pagination' => $page], [], false],
        'sites by their IDs, as one breakdown is answered' => [$spent, [RICHADS_SITES['a'] => ['spend' => 1, 'clicks' => 1, 'impressions' => 1]], false],
        'a site by its name' => [$spent, [richadsRow('2026-11-16', 'cats.example.com', 1, 1, 1)], false],
        'another day' => [$spent, [richadsRow('2026-11-15', RICHADS_SITES['a'], 1, 1, 1)], false],
    ];
});

it('names the account, and refuses one that isn’t in dollars or doesn’t say', function (array $balance, string|TrafficConnectorFailure $expected) {
    Http::fake(['*/users/me' => Http::response(['id' => 1001, 'email' => 'advertiser@example.com', 'name' => 'John', 'balance' => 12.5]), '*/balance' => Http::response($balance)]);

    is_string($expected)
        ? expect($this->connector->verify($this->session))->label->toBe($expected)->currency->toBe('USD')
        : expect(fn () => $this->connector->verify($this->session))->toThrow(richadsFailure($expected));
})->with([
    'dollars' => [['balance' => 12.5, 'currency' => 'USD'], 'RichAds account 1001'],
    'euros' => [['balance' => 12.5, 'currency' => 'EUR'], TrafficConnectorFailure::Currency],
    'not said' => [['balance' => 12.5], TrafficConnectorFailure::UnexpectedResponse],
]);

it('reads a campaign for what it says of itself', function (array $says, array $expected) {
    $campaigns = [555 => $says];
    richadsNetwork($campaigns);

    $read = $this->connector->campaigns($this->session, ['404', 'made-up', '555']);

    expect(array_map(fn ($campaign): array => [$campaign->id, $campaign->format, $campaign->countries, $campaign->devices, $campaign->bidModel, $campaign->bidMobile, $campaign->dailyBudget], $read))->toBe([['555', ...$expected]]);
})->with([
    'every device, by the click, no limit' => [
        ['type' => 'push', 'targeting' => ['country' => 'DEU', 'deviceTypes' => ['Mobile', 'Tablet', 'Desktop']], 'budget' => ['budgetAmount' => 900, 'budgetPeriod' => 'unlimited', 'cpaGoal' => null, 'maxBid' => 0.025]],
        ['Push', ['DE'], [], 'click', '0.025000', '0'],
    ],
    'a bid RichAds chooses' => [['budget' => ['budgetAmount' => 50, 'budgetPeriod' => 'perDay', 'cpaGoal' => 2.5, 'maxBid' => 0.5]], ['Popunder', ['US'], ['mobile'], null, null, '50.00']],
    'a kind whose bid isn’t documented' => [['type' => 'xml_native'], ['Native', ['US'], ['mobile'], null, null, '100.00']],
    'a country and a device it doesn’t know' => [['targeting' => ['country' => 'ZZZ', 'deviceTypes' => ['Mobile', 'Fridge']]], ['Popunder', null, null, 'cpm', '0.500000', '100.00']],
]);

it('writes a campaign’s list of blocked sites whole, with what changes in it and no site twice, and none that would get it refused', function () {
    $campaigns = [555 => ['blockList' => [RICHADS_SITES['a'], RICHADS_SITES['b']]]];
    richadsNetwork($campaigns);
    $written = fn (): array => Http::recorded(fn (Request $request): bool => $request->method() === 'PUT')->map(fn (array $pair): array => $pair[0]->data())->values()->all();

    $result = $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, [RICHADS_SITES['b'], RICHADS_SITES['c'], RICHADS_SITES['c'], 'cats.example.com'], [RICHADS_SITES['a']]);

    expect($result)->applied->toBeFalse()->httpStatus->toBe(200)->listed->toBe([RICHADS_SITES['b'], RICHADS_SITES['c']])
        ->and($written())->toBe([[RICHADS_SITES['b'], RICHADS_SITES['c']]])
        // Nothing to change, nothing is written.
        ->and($this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['cats.example.com', RICHADS_SITES['b']], []))->applied->toBeFalse()->listed->toBe([RICHADS_SITES['b'], RICHADS_SITES['c']])
        ->and($written())->toHaveCount(1)
        ->and($this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, [], [RICHADS_SITES['b'], RICHADS_SITES['c']]))->applied->toBeTrue()->listed->toBe([]);
});

it('leaves alone a campaign with a whitelist, and one it can’t read, and says when a change is refused', function (array $sources, TrafficConnectorFailure $failure) {
    $campaigns = [556 => []];
    Http::fake(['*/campaigns/555/sources' => Http::response($sources), '*/campaigns/555/sources/blocklist' => Http::response(['type' => 'exception.validation.failed', 'context' => []], 400)]);
    richadsNetwork($campaigns);

    expect(fn () => $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, [RICHADS_SITES['a']], []))->toThrow(richadsFailure($failure));

    if ($failure !== TrafficConnectorFailure::Rejected) {
        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');

        $read = $this->connector->blockLists($this->session, ['555', '404', '403', 'made-up', '556'], TrafficBlockLevel::Site);

        expect($read->lists)->toBe([556 => []])
            ->and($read->failure?->campaignId)->toBe($failure === TrafficConnectorFailure::Unsupported ? null : '555');
    }
})->with([
    'sites to allow' => [['list' => [1], 'whiteList' => [RICHADS_SITES['b']], 'blockList' => []], TrafficConnectorFailure::Unsupported],
    'nothing of the ones to allow' => [['list' => [1], 'blockList' => []], TrafficConnectorFailure::UnexpectedResponse],
    'nothing of the ones it blocks' => [['list' => [1], 'whiteList' => []], TrafficConnectorFailure::UnexpectedResponse],
    'a target price of a conversion' => [['list' => [1], 'whiteList' => [], 'blockList' => []], TrafficConnectorFailure::Rejected],
]);

/** Holds a connector's failure to the reason expected. */
function richadsFailure(TrafficConnectorFailure $failure): Closure
{
    return fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure);
}

/** A row of a campaign's statistics by day and site (CampaignStatsItem). */
function richadsRow(string $day, string $site, float $spend, int $clicks, int $impressions): array
{
    return ['date' => $day, 'impressions' => $impressions, 'clicks' => $clicks, 'conversions' => 0, 'conversions1' => 0, 'spend' => $spend, 'ctr' => 0, 'cpc' => 0, 'groupKey1' => $day, 'groupKey2' => $site];
}

/**
 * RichAds as its API file describes it: the campaigns given, by ID, each with
 * the fields a test names over the file's and the sites it blocks under
 * `blockList`, replaced as the calls replace them. 403 is another account's.
 *
 * @param  array<int, array<string, mixed>>  $campaigns
 * @param  array<string, array<int, list<array<string, mixed>>>>  $days  a day's statistics by site, by the day and the campaign
 */
function richadsNetwork(array &$campaigns, array $days = []): void
{
    Http::fake(['api.richads.com/api/v2/*' => function (Request $request) use (&$campaigns, $days) {
        $path = str_replace('/api/v2', '', (string) parse_url($request->url(), PHP_URL_PATH));
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $page = fn (array $data) => Http::response(['data' => $data, 'pagination' => ['totalPages' => 1, 'page' => (int) $query['page'], 'perPage' => (int) $query['perPage'], 'totalItems' => count($data)]]);

        if ($path === '/stats') {
            return $page(array_map(fn (int $id, array $rows): array => ['date' => (string) $id, 'groupKey1' => (string) $id, 'groupKey2' => null, 'spend' => array_sum(array_column($rows, 'spend')), 'clicks' => 0, 'impressions' => 0], array_keys($days[$query['dateFrom']] ?? []), $days[$query['dateFrom']] ?? []));
        }

        if ($path === '/campaigns') {
            return $page(array_map(fn (int $id): array => [
                'id' => $id, 'status' => 'active', 'type' => 'pops', 'name' => 'US pops',
                'targeting' => ['country' => 'USA', 'deviceTypes' => ['Mobile', 'Tablet']],
                'budget' => ['budgetAmount' => 100, 'pacingType' => 'even', 'budgetPeriod' => 'perDay', 'cpaGoal' => null, 'maxBid' => 0.5],
                ...array_diff_key($campaigns[$id], ['blockList' => true]),
            ], array_keys($campaigns)));
        }

        preg_match('#^/campaigns/(\d+)/(stats|sources|sources/blocklist)$#', $path, $match);
        $id = (int) ($match[1] ?? 0);

        if (! isset($campaigns[$id])) {
            return $id === 403 ? Http::response(['type' => 'Access denied', 'context' => []], 403) : Http::response(['type' => 'Campaign not found', 'context' => []], 404);
        }

        if ($match[2] === 'stats') {
            return Http::response($days[$query['dateFrom']][$id]);
        }

        if ($match[2] === 'sources/blocklist') {
            return Http::response($campaigns[$id]['blockList'] = $request->data());
        }

        return Http::response(['list' => [1, 5], 'whiteList' => [], 'blockList' => $campaigns[$id]['blockList'] ?? []]);
    }]);
}
