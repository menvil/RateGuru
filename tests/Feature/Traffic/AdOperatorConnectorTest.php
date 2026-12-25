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
use App\Services\Traffic\Connectors\AdOperatorConnector;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorSession;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * AdOperator answers here as its API file shows it
 * (https://api.adoperator.com/openapi.yml, 1.1, read 25 December 2026): a
 * report under `items` with every amount in a string, a campaign under
 * `data`, and one list of subids a campaign, of those to allow or to block.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['api_token' => 't']);
    $this->connector = new AdOperatorConnector;
});

afterEach(function () {
    // Never a bid, a budget, a campaign started or paused, nor money, nor the list of what a campaign allows: what is written is the subids it blocks.
    Http::assertNotSent(fn (Request $request): bool => ! $request->hasHeader('Authorization', 'Bearer t') || ($request->method() !== 'GET'
        && (! in_array($request->method(), ['PATCH', 'PUT'], true) || preg_match('#/v1/advertisers/campaigns/\d+/targeting/subid/exclude$#', $request->url()) !== 1 || array_keys($request->data()) !== ['subid'])));
});

it('reads a turn: a day by campaign and subid in one report, what the campaigns say of themselves and what they block', function () {
    [$connection, $campaign] = adOperatorSource();
    $campaigns = [555 => ['exclude' => ['99542_1']]];
    adOperatorNetwork($campaigns, rows: ['2026-11-16' => [
        adOperatorRow('2026-11-16', 555, 'abcdefg', '1.2500000000', 40, 2500),
        adOperatorRow('2026-11-16', 555, '', '0.5', 0, 900),
        // Of the same account, sent elsewhere.
        adOperatorRow('2026-11-16', 999, 'abcdefg', '4', 1, 1),
    ]]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->block_lists_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 12:15:00')
        ->and(TrafficSpendDay::query()->orderByDesc('amount')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '2026-11-16', 'abcdefg', '', '1.25000000', 40, 2500],
            [$campaign->id, '2026-11-16', '', '', '0.50000000', 0, 900],
        ])
        ->and($campaign->fresh())->name->toBe('Tier 1 pops')->format->toBe('Popunder')->countries->toBe(['US', 'DE'])
        ->bid_model->toBe('click')->bid_mobile->toBe('0.002000')->bid_desktop->toBe('0.002000')->daily_budget->toBe('50.00')
        ->and(TrafficBlock::query()->sole())->level->toBe(TrafficBlockLevel::Site)->ref->toBe('99542_1')->method->toBe(TrafficBlockMethod::Panel);
});

it('goes on reading the spend for an account whose token opens nothing else, and stops for one it doesn’t open that to', function () {
    [$connection] = adOperatorSource();
    $campaigns = [555 => []];
    $closed = '#/v1/advertisers/campaigns/#';
    adOperatorNetwork($campaigns, rows: ['2026-11-16' => [adOperatorRow('2026-11-16', 555, 'abcdefg', '1.25', 40, 2500)]], closed: $closed);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBe('rejected')->block_lists_error->toBe('rejected')->spend_closed_through->toBe('2026-11-16')
        ->and(TrafficSpendDay::query()->count())->toBe(1);

    $closed = '#/v2/#';
    app(SyncTrafficNetworkAction::class)->handle($connection->fresh(), CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::NeedsAttention)->last_error->toBe('auth');
});

it('reads every page of a day in one order, and says when its rows don’t add up to the whole', function (string $total, bool $complete) {
    $asked = [];
    Http::fake(['*/v2/advertisers/reports*' => function (Request $request) use (&$asked, $total) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $asked[] = [$query['page'], $query['sortBy'], $query['groupBy']];
        $all = array_map(fn (int $subid): array => adOperatorRow('2026-11-16', 555, "s{$subid}", '0.1', 1, 10), range(1, 5));

        return Http::response(adOperatorReport(array_slice($all, ((int) $query['page'] - 1) * 2, 2), $total, 5));
    }]);

    $report = $this->connector->spendForDay($this->session, '2026-11-16', ['555']);
    $order = ['campaign' => 'asc', 'subid' => 'asc'];

    expect($asked)->toBe(array_map(fn (string $page): array => [$page, $order, ['date', 'campaign', 'subid']], ['1', '2', '3']))
        ->and(array_column($report->rows, 'site'))->toBe(['s1', 's2', 's3', 's4', 's5'])
        ->and($report->complete)->toBe($complete);
})->with(['whole' => ['0.5', true], 'a row short' => ['0.6', false]]);

it('takes no rows for a day with no spend, and refuses a report of another shape', function (Closure $spoil, bool $refused = true) {
    Http::fake(['*' => Http::response($spoil(adOperatorReport([adOperatorRow('2026-11-16', 555, 'abcdefg', '1.25', 40, 2500)])))]);
    $day = fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['555']);

    $refused
        ? expect($day)->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse))
        : expect($day())->complete->toBeTrue()->rows->toBe([]);
})->with([
    'nothing spent' => [fn (array $report): array => ['items' => [], 'total' => ['cost' => null], 'meta' => ['totalItems' => 0]], false],
    'no rows' => [fn (array $report): array => array_diff_key($report, ['items' => true])],
    'no count of them' => [fn (array $report): array => array_diff_key($report, ['meta' => true])],
    'no total' => [fn (array $report): array => array_diff_key($report, ['total' => true])],
    'another day' => [fn (array $report): array => array_replace_recursive($report, ['items' => [['date' => '2026-11-15']]])],
    'a campaign by its name' => [fn (array $report): array => array_replace_recursive($report, ['items' => [['campaign' => 'Tier 1 pops']]])],
    'no subid' => [fn (array $report): array => array_replace_recursive($report, ['items' => [['subid' => null]]])],
    'no cost' => [fn (array $report): array => array_replace_recursive($report, ['items' => [['cost' => null]]])],
]);

it('opens an account whose balance and report its token reads, and says a token refused is refused', function () {
    $campaigns = [];
    $closed = null;
    adOperatorNetwork($campaigns, closed: $closed);

    expect($this->connector->verify($this->session))->currency->toBe('USD');

    foreach (['#/balance$#', '#/v2/advertisers/reports#'] as $closed) {
        expect(fn () => $this->connector->verify($this->session))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::Auth));
    }
});

it('reads of a campaign what it says of itself, leaving out one the account doesn’t have', function (array $says, array $expected) {
    $campaigns = [555 => $says];
    adOperatorNetwork($campaigns);

    expect(array_map(fn ($campaign): array => [$campaign->id, $campaign->format, $campaign->countries, $campaign->bidMobile, $campaign->dailyBudget], $this->connector->campaigns($this->session, ['404', 'a click made up', '555'])))->toBe([['555', ...$expected]]);
})->with([
    'every country, no limit' => [['type' => 3, 'countries' => [], 'countries_mode' => null, 'budget_daily' => 0], ['In-page push', [], '0.002000', '0.00']],
    'a region alone' => [['type' => 2, 'countries' => [], 'regions' => [['id' => 5332921, 'name' => 'California', 'country_id' => 'US']]], ['Push', null, '0.002000', '50.00']],
    'everywhere but some countries' => [['countries_mode' => 'BLACKLIST'], ['Popunder', null, '0.002000', '50.00']],
]);

it('adds the subids it blocks, and takes one off by sending the list without it', function () {
    $campaigns = [555 => ['exclude' => ['99542_1', 'abcdefg']]];
    adOperatorNetwork($campaigns);
    $apply = fn (array $add, array $remove) => $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, $add, $remove);

    // One is on it already, and one is no subid: neither is sent.
    expect($apply(['abcdefg', '123456', "two\nlines"], ['nowhere']))->applied->toBeFalse()->httpStatus->toBe(200)->listed->toBe(['99542_1', 'abcdefg', '123456'])
        ->and($apply(['777'], ['99542_1', 'abcdefg']))->applied->toBeTrue()->listed->toBe(['123456', '777'])
        ->and($apply([], ['123456', '777']))->applied->toBeTrue()->listed->toBe([])
        ->and($apply([], ['777']))->applied->toBeTrue()->httpStatus->toBeNull()
        ->and(sentToAdOperator())->toBe([
            ['PATCH', ['subid' => ['123456']]],
            ['PUT', ['subid' => ['123456', '777']]],
            ['PUT', ['subid' => []]],
        ]);
});

it('leaves alone a campaign that lists the subids to allow, and one whose list it can’t read', function (array $lists, TrafficConnectorFailure $failure) {
    $campaigns = [555 => $lists, 556 => []];
    adOperatorNetwork($campaigns);

    expect(fn () => $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['123456'], []))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure))
        ->and(sentToAdOperator())->toBe([]);

    $read = $this->connector->blockLists($this->session, ['555', '404', 'a click made up', '556'], TrafficBlockLevel::Site);

    expect($read->lists)->toBe([556 => []])
        ->and($read->failure?->campaignId)->toBe($failure === TrafficConnectorFailure::Unsupported ? null : '555');
})->with([
    'subids to allow' => [['include' => ['abcdefg']], TrafficConnectorFailure::Unsupported],
    'no list' => [['exclude' => null], TrafficConnectorFailure::UnexpectedResponse],
]);

/** @return array{0: TrafficApiConnection, 1: TrafficCampaign} a connected source, and the campaign it saw a click of */
function adOperatorSource(): array
{
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::AdOperator, 'preset_key' => 'adoperator', 'link_params' => config('traffic_presets.presets.adoperator.link_params')]);

    return [
        TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::AdOperator, 'credentials' => ['api_token' => 't'], 'backfill_cursor' => null]),
        TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null]),
    ];
}

/** A row of `GET /v2/advertisers/reports` by date, campaign and subid. */
function adOperatorRow(string $day, int $campaign, string $subid, string $cost, int $clicks, int $impressions): array
{
    return ['date' => $day, 'campaign' => $campaign, 'subid' => $subid, 'impressions' => $impressions, 'clicks' => $clicks, 'cost' => $cost, 'conversions' => 0, 'conv_value' => '0', 'cpc' => null, 'ctr_imp' => '0.027', 'cr' => null];
}

/** @param  list<array<string, mixed>>  $rows */
function adOperatorReport(array $rows, ?string $total = null, ?int $rowsInAll = null): array
{
    return ['items' => $rows, 'total' => ['cost' => $total ?? (string) array_sum(array_map(fn (array $row): float => (float) $row['cost'], $rows))], 'meta' => ['totalItems' => $rowsInAll ?? count($rows), 'totalPages' => 1, 'perPage' => 1000, 'curPage' => 1, 'nextPage' => null]];
}

/** @return list<array{0: string, 1: array<string, mixed>}> the changes of the lists sent, in their order */
function sentToAdOperator(): array
{
    return Http::recorded(fn (Request $request): bool => $request->method() !== 'GET')->map(fn (array $pair): array => [$pair[0]->method(), $pair[0]->data()])->values()->all();
}

/**
 * AdOperator with the campaigns given, by ID, each with the fields a test
 * names over the file's and its lists of subids, changed as the calls
 * change them. The addresses matching `closed` are closed to the token.
 *
 * @param  array<int, array<string, mixed>>  $campaigns
 * @param  array<string, list<array<string, mixed>>>  $rows  a day's report
 */
function adOperatorNetwork(array &$campaigns, array $rows = [], ?string &$closed = null): void
{
    Http::fake(['api.adoperator.com/*' => function (Request $request) use (&$campaigns, $rows, &$closed) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        if ($closed !== null && preg_match($closed, $path) === 1) {
            return Http::response(['ok' => false, 'error' => ['type' => 'INSUFFICIENT_PRIVILEGES', 'message' => 'Not allowed for your API role']], 403);
        }

        if ($path === '/v1/advertisers/balance') {
            return Http::response(['ok' => true, 'data' => 235.985488]);
        }

        if ($path === '/v2/advertisers/reports') {
            return Http::response(adOperatorReport($query['dateFrom'] === $query['dateTo'] ? $rows[$query['dateFrom']] ?? [] : []));
        }

        preg_match('#^/v1/advertisers/campaigns/(\d+)(?:/targeting/subid/(include|exclude))?$#', $path, $of);
        $id = (int) $of[1];

        if (! isset($campaigns[$id])) {
            return Http::response(['ok' => false, 'error' => ['type' => 'NOT_FOUND', 'message' => 'Campaign not found']], 404);
        }

        if (! isset($of[2])) {
            return Http::response(['ok' => true, 'data' => ['id' => $id, 'enabled' => true, 'name' => 'Tier 1 pops', 'type' => 1, 'status' => 2, 'bid' => 0.002, 'budget_total' => 1000, 'budget_daily' => 50, 'countries' => ['US', 'DE'], 'countries_mode' => 'WHITELIST', 'cities' => [], 'regions' => [], ...$campaigns[$id]]]);
        }

        if ($request->method() === 'GET') {
            return Http::response(['subid' => array_key_exists($of[2], $campaigns[$id]) ? $campaigns[$id][$of[2]] : []]);
        }

        $campaigns[$id]['exclude'] = $request->method() === 'PATCH' ? [...$campaigns[$id]['exclude'] ?? [], ...$request->data()['subid']] : $request->data()['subid'];

        return Http::response(['ok' => true, 'updated' => $id]);
    }]);
}
