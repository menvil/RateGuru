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
use App\Services\Traffic\Connectors\ConnectorRegistry;
use App\Services\Traffic\Connectors\ConnectorSession;
use App\Services\Traffic\Connectors\GoAdServerConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * GoAdServer answers here, at ReachEffect's panel, as its API file shows it
 * (https://panel.reacheffect.com/api/public/openapi.json, read 25 December
 * 2026): a report's groupings as objects, a source bare, the zone of its days
 * named; what a campaign blocks in filters that reach one campaign or many.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['api_key' => 'gas_live_k']);
});

afterEach(function () {
    // Never a bid, a budget, a campaign started or paused, nor money: what is written is a filter that lists one campaign, and what is in it.
    Http::assertNotSent(fn (Request $request): bool => ! $request->hasHeader('Authorization', 'Bearer gas_live_k') || ! str_starts_with($request->url(), 'https://panel.reacheffect.com/api/v1/') || match ($request->method()) {
        'GET' => false,
        'POST' => str_ends_with($request->url(), '/filters')
            ? array_keys($request->data()) !== ['type', 'name', 'ad_type', 'campaign_type', 'campaign_ids', 'items'] || $request->data()['ad_type'] === 0 || count($request->data()['campaign_ids']) !== 1
            : preg_match('#/filters/(subid|adzone)_excl/\d+/items$#', $request->url()) !== 1 || array_keys($request->data()) !== ['items'],
        'DELETE' => preg_match('#/filters/(subid|adzone)_excl/\d+/items/[^/]+$#', $request->url()) !== 1,
        default => true,
    });
});

it('reads a turn: a day by campaign, source and ad zone in one report, what the campaigns say of themselves and what they block', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::ReachEffect, 'preset_key' => 'reacheffect', 'reporting_timezone' => 'Europe/Amsterdam', 'link_params' => config('traffic_presets.presets.reacheffect.link_params')]);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::ReachEffect, 'credentials' => ['api_key' => 'gas_live_k'], 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '445071', 'name' => null]);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '404']);
    $filters = [112 => goAdServerFilter('subid_excl', ['9249794'], [445071]), 140 => goAdServerFilter('adzone_excl', ['77'], [])];
    goAdServerNetwork($filters, rows: ['2026-11-16' => [
        goAdServerRow(445071, 'a1b2', 11865993, 1.25, 0, 2500),
        goAdServerRow(445071, '', 11865994, 0.5, 3, 900),
        // Of the same account, sent elsewhere.
        goAdServerRow(7, 'a1b2', 11865993, 4, 1, 1),
    ]]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->block_lists_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 12:10:00')
        ->and(TrafficSpendDay::query()->orderByDesc('amount')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '2026-11-16', 'a1b2', '11865993', '1.25000000', 0, 2500],
            [$campaign->id, '2026-11-16', '', '11865994', '0.50000000', 3, 900],
        ])
        ->and($campaign->fresh())->name->toBe('Tier 1 pops')->format->toBe('Popunder')->countries->toBe(['US', 'DE'])->devices->toBe(['mobile'])
        ->bid_model->toBe('cpm')->bid_mobile->toBe('0.350000')->bid_desktop->toBe('0.350000')->daily_budget->toBe('50.00')
        ->and(TrafficBlock::query()->orderBy('ref')->get()->map(fn (TrafficBlock $block): array => [$block->level, $block->ref, $block->method])->all())->toBe([
            [TrafficBlockLevel::Zone, '77', TrafficBlockMethod::Panel],
            [TrafficBlockLevel::Site, '9249794', TrafficBlockMethod::Panel],
        ])
        // The campaigns, which say what filters to ask for, are read once a turn.
        ->and(Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/api/v1/campaigns?')))->toHaveCount(1);
});

it('opens a dollar account whose days are counted in the zone it is described with', function (string $currency, string $zone, ?TrafficConnectorFailure $failure) {
    $filters = [];
    goAdServerNetwork($filters, currency: $currency, zone: $zone);
    $verify = fn () => goAdServer()->verify($this->session);

    $failure === null
        ? expect($verify())->label->toBe('user@example.com')->currency->toBe('USD')
        : expect($verify)->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
})->with([
    'dollars' => ['usd', 'Europe/Amsterdam', null],
    'a zone with the same days' => ['usd', 'CET', null],
    'euros' => ['eur', 'Europe/Amsterdam', TrafficConnectorFailure::Currency],
    'other days' => ['usd', 'UTC', TrafficConnectorFailure::UnexpectedResponse],
]);

it('reads every page of a day, and says when its rows don’t add up to the whole', function (float $total, bool $complete) {
    $asked = [];
    Http::fake(['*/advertiser/stats*' => function (Request $request) use (&$asked, $total) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $asked[] = $query['page'];
        $all = array_map(fn (int $source): array => goAdServerRow(445071, "s{$source}", 1, 0.1, 0, 10), range(1, 5));

        return Http::response(goAdServerReport('2026-11-16', array_slice($all, ((int) $query['page'] - 1) * 2, 2), total: $total, rowsInAll: 5));
    }]);

    $report = goAdServer()->spendForDay($this->session, '2026-11-16', ['445071']);

    expect($asked)->toBe(['1', '2', '3'])
        ->and(array_column($report->rows, 'site'))->toBe(['s1', 's2', 's3', 's4', 's5'])
        ->and($report->complete)->toBe($complete);
})->with(['whole' => [0.5, true], 'a row short' => [0.6, false]]);

it('takes no rows for a day with no spend, and refuses a report of another shape', function (Closure $spoil, bool $refused = true) {
    Http::fake(['*' => Http::response($spoil(goAdServerReport('2026-11-16', [goAdServerRow(445071, 'a1b2', 1, 1.25, 0, 2500)])))]);
    $day = fn () => goAdServer()->spendForDay($this->session, '2026-11-16', ['445071']);

    $refused
        ? expect($day)->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse))
        : expect($day())->complete->toBeTrue()->rows->toBe([]);
})->with([
    'nothing spent' => [fn (array $report): array => goAdServerReport('2026-11-16', []), false],
    'no rows' => [fn (array $report): array => array_diff_key($report, ['rows' => true])],
    'no total' => [fn (array $report): array => array_diff_key($report, ['totals' => true])],
    'the last seven days, for a date it doesn’t take' => [fn (array $report): array => [...$report, 'from' => '2026-11-10']],
    'no zone of its days' => [fn (array $report): array => array_diff_key($report, ['timezone' => true])],
    'no campaign' => [fn (array $report): array => array_replace_recursive($report, ['rows' => [['campaign' => ['id' => null]]]])],
    'no source' => [fn (array $report): array => array_replace_recursive($report, ['rows' => [['subid' => null]]])],
    'no ad zone' => [fn (array $report): array => array_replace_recursive($report, ['rows' => [['adzone' => null]]])],
    'no cost' => [fn (array $report): array => array_replace_recursive($report, ['rows' => [['paid' => null]]])],
]);

it('reads of a campaign what it says of itself, leaving out one the account doesn’t have', function (array $says, array $expected) {
    $filters = [];
    goAdServerNetwork($filters, campaign: $says);

    expect(array_map(fn ($campaign): array => [$campaign->id, $campaign->countries, $campaign->devices, $campaign->bidModel, $campaign->bidMobile, $campaign->dailyBudget], goAdServer()->campaigns($this->session, ['404', 'a click made up', '445071'])))->toBe([['445071', ...$expected]]);
})->with([
    'a price a click, everywhere on everything, no limit' => [['selling_type' => 0, 'bid_min' => 0.005, 'bid_max' => 0.005, 'countries' => '0', 'device_type_ids' => '0', 'use_daily_budget' => false], [[], [], 'click', '0.005000', '0.00']],
    'narrowed by region, on a television, other bids for other ads' => [['countries' => '0', 'regions' => '528006', 'device_type_ids' => '1,6', 'bid_min' => 0.2], [null, null, null, null, '50.00']],
    'a price a conversion' => [['selling_type' => 2, 'device_type_ids' => '1,2,3'], [['US', 'DE'], ['desktop', 'mobile'], null, null, '50.00']],
]);

it('blocks in a filter of the campaign’s own, made when there is none, and takes off nothing other campaigns share', function () {
    $filters = [
        // Shared with another campaign, for all of them, and one switched off in the panel.
        31 => goAdServerFilter('subid_excl', ['shared'], [445071, 7]),
        32 => goAdServerFilter('subid_excl', ['everywhere'], [], adType: 0),
        33 => goAdServerFilter('subid_excl', ['idle'], [445071], active: false),
    ];
    goAdServerNetwork($filters);
    $apply = fn (array $add, array $remove) => goAdServer()->applyBlockDelta($this->session, '445071', TrafficBlockLevel::Site, $add, $remove);

    expect($apply(['a/1', 'idle', 'shared', "two\nlines"], []))->applied->toBeFalse()->httpStatus->toBe(201)->listed->toBe(['shared', 'everywhere', 'a/1', 'idle'])
        ->and(sentToGoAdServer())->toBe([['POST', '/filters', ['type' => 'subid_excl', 'name' => 'RateGuru campaign 445071 20261117120000', 'ad_type' => 11, 'campaign_type' => 'ron', 'campaign_ids' => [445071], 'items' => ['a/1', 'idle']]]])
        // The next goes to the same one, and what is shared stays blocked.
        ->and($apply(['b2'], ['a/1', 'shared', 'nowhere']))->applied->toBeFalse()->httpStatus->toBe(200)->listed->toBe(['shared', 'everywhere', 'idle', 'b2'])
        ->and(array_slice(sentToGoAdServer(), 1))->toBe([
            ['DELETE', '/filters/subid_excl/900/items/a%2F1', []],
            ['POST', '/filters/subid_excl/900/items', ['items' => ['b2']]],
        ])
        ->and($filters[31]['items'])->toBe(['shared'])
        ->and($filters[33]['items'])->toBe(['idle']);
});

it('blocks an ad zone by its number, and nothing on a campaign it wasn’t told the ad type of', function () {
    $filters = [];
    goAdServerNetwork($filters);
    $apply = fn (array $add) => goAdServer()->applyBlockDelta($this->session, '445071', TrafficBlockLevel::Zone, $add, []);

    expect($apply(['11865993', 'cats.example.com']))->applied->toBeFalse()->listed->toBe(['11865993'])
        ->and($filters[900]['type'])->toBe('adzone_excl');

    $filters = [];
    Http::swap(new Factory);
    goAdServerNetwork($filters, campaign: ['ad_type' => 0]);

    // A filter without one would block for every campaign.
    expect(fn () => $apply(['11865993']))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse))
        ->and($filters)->toBe([]);
});

it('leaves alone a campaign with a list of what to allow, and one whose list it can’t read', function (array $filter, TrafficConnectorFailure $failure) {
    $filters = [31 => [...goAdServerFilter('subid_excl', ['shared'], [445071]), ...$filter]];
    goAdServerNetwork($filters);

    expect(fn () => goAdServer()->applyBlockDelta($this->session, '445071', TrafficBlockLevel::Site, ['a1b2'], []))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure))
        ->and(sentToGoAdServer())->toBe([]);

    $read = goAdServer()->blockLists($this->session, ['445071', '404', 'a click made up', '7'], TrafficBlockLevel::Site);

    expect($read->lists)->toBe([7 => []])
        ->and($read->failure?->campaignId)->toBe($failure === TrafficConnectorFailure::Unsupported ? null : '445071');
})->with([
    'sources to allow' => [['type' => 'subid_incl'], TrafficConnectorFailure::Unsupported],
    'no word of whether it is on' => [['is_active' => null], TrafficConnectorFailure::UnexpectedResponse],
    'no items' => [['items' => null], TrafficConnectorFailure::UnexpectedResponse],
]);

/** ReachEffect's connector, as the registry gives it for a turn. */
function goAdServer(): GoAdServerConnector
{
    return app(ConnectorRegistry::class)->connector(TrafficConnector::ReachEffect);
}

/** A row of `GET /advertiser/stats` by campaign, source and ad zone. */
function goAdServerRow(int $campaign, string $source, int $zone, float $paid, int $clicks, int $views): array
{
    return ['campaign' => ['id' => $campaign, 'name' => "Campaign {$campaign}"], 'subid' => $source, 'adzone' => ['id' => $zone, 'name' => (string) $zone], 'views' => $views, 'clicks' => $clicks, 'paid' => $paid];
}

/** @param  list<array<string, mixed>>  $rows */
function goAdServerReport(string $day, array $rows, ?float $total = null, ?int $rowsInAll = null, string $zone = 'Europe/Amsterdam'): array
{
    return ['from' => $day, 'to' => $day, 'group_by' => ['campaign', 'subid', 'adzone'], 'rows' => $rows, 'totals' => ['views' => 0, 'clicks' => 0, 'paid' => $total ?? array_sum(array_column($rows, 'paid'))], 'total_rows' => $rowsInAll ?? count($rows), 'page' => 1, 'per_page' => 1000, 'timezone' => $zone];
}

/**
 * A filter as `GET /filters/{type}/{id}` gives it.
 *
 * @param  list<string>  $items
 * @param  list<int>  $campaigns  those it lists; none for every one of its ad type
 */
function goAdServerFilter(string $type, array $items, array $campaigns, int $adType = 11, bool $active = true): array
{
    return ['type' => $type, 'name' => 'Junk', 'ad_type' => $adType, 'is_active' => $active, 'items' => $items, 'campaign_ids' => array_map('strval', $campaigns), 'campaign_type' => 'ron'];
}

/** @return list<array{0: string, 1: string, 2: array<string, mixed>}> the changes of filters sent, in their order */
function sentToGoAdServer(): array
{
    return Http::recorded(fn (Request $request): bool => $request->method() !== 'GET')
        ->map(fn (array $pair): array => [$pair[0]->method(), str_replace('https://panel.reacheffect.com/api/v1', '', $pair[0]->url()), $pair[0]->data()])->values()->all();
}

/**
 * ReachEffect's panel with two run-of-network campaigns, 445071 in what it
 * says of itself and 7, and the filters given, by ID, changed as the calls
 * change them. A new filter is number 900.
 *
 * @param  array<int, array<string, mixed>>  $filters
 * @param  array<string, list<array<string, mixed>>>  $rows  a day's report
 * @param  array<string, mixed>  $campaign  what it says over the file's own example
 */
function goAdServerNetwork(array &$filters, array $rows = [], array $campaign = [], string $currency = 'usd', string $zone = 'Europe/Amsterdam'): void
{
    Http::fake(['panel.reacheffect.com/api/v1/*' => function (Request $request) use (&$filters, $rows, $campaign, $currency, $zone) {
        $path = str_replace('/api/v1', '', (string) parse_url($request->url(), PHP_URL_PATH));
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $missing = Http::response(['error' => 'not_found', 'message' => 'Not found'], 404);
        $reach = fn (array $filter): string => match (true) {
            $filter['ad_type'] === 0 => 'all_campaigns',
            $filter['campaign_ids'] === [] => 'all_campaigns_of_ad_type',
            default => 'listed_campaigns',
        };

        if ($path === '/account') {
            return Http::response(['api_key' => ['id' => 3, 'scopes' => ['account.read']], 'company' => '', 'email' => 'user@example.com', 'name' => 'Jane Doe', 'system_id' => 4, 'user_id' => 1]);
        }

        if ($path === '/funds') {
            return Http::response(['balance' => 123.45, 'currency' => $currency]);
        }

        if ($path === '/advertiser/stats') {
            return Http::response(goAdServerReport($query['from'], $rows[$query['from']] ?? [], zone: $zone));
        }

        if ($path === '/campaigns') {
            return Http::response(['data' => [
                ['id' => 445071, 'name' => 'Tier 1 pops', 'campaign_type' => 'ron', 'ad_type' => 11, 'ad_type_label' => 'Popunder', 'selling_type' => 1, 'daily_budget' => 50, 'use_daily_budget' => true, 'countries' => 'US,DE', 'regions' => '0', 'device_type_ids' => '3', 'bid_min' => 0.35, 'bid_max' => 0.35, ...$campaign],
                ['id' => 7, 'name' => 'Another site', 'campaign_type' => 'ron', 'ad_type' => 2, 'selling_type' => 1],
            ], 'page' => 1, 'per_page' => 200, 'total_rows' => 2]);
        }

        if (preg_match('#^/campaigns/ron/(\d+)/filters$#', $path, $of) === 1) {
            $reaching = array_filter($filters, fn (array $filter): bool => $filter['items'] !== [] && ($reach($filter) === 'listed_campaigns' ? in_array($of[1], $filter['campaign_ids'], true) : in_array($filter['ad_type'], [0, $of[1] === '7' ? 2 : 11], true)));

            return Http::response(['campaign_id' => (int) $of[1], 'campaign_type' => 'ron', 'filters' => array_values(array_map(fn (array $filter, int $id): array => ['filter_id' => $id, 'filter_type' => $filter['type'], 'name' => $filter['name'], 'mode' => 'exclude', 'target' => 'subid', 'active' => $filter['is_active'], 'applies_to' => $reach($filter), 'managed_in' => 'filters'], $reaching, array_keys($reaching)))]);
        }

        if ($path === '/filters') {
            $filters[900] = [...goAdServerFilter($request->data()['type'], $request->data()['items'], $request->data()['campaign_ids'], $request->data()['ad_type']), 'name' => $request->data()['name']];

            return Http::response(['id' => 900, ...$filters[900]], 201);
        }

        if (preg_match('#^/filters/([a-z_]+)/(\d+)(?:/items(?:/(.+))?)?$#', $path, $of) !== 1 || ($filters[(int) $of[2]]['type'] ?? null) !== $of[1]) {
            return $missing;
        }

        $id = (int) $of[2];

        if ($request->method() === 'DELETE') {
            $filters[$id]['items'] = array_values(array_diff($filters[$id]['items'], [rawurldecode($of[3])]));
        } elseif ($request->method() === 'POST') {
            $filters[$id]['items'] = array_values(array_unique([...$filters[$id]['items'], ...$request->data()['items']]));
        }

        return Http::response(['id' => $id, ...$filters[$id], 'applies_to' => $reach($filters[$id])]);
    }]);
}
