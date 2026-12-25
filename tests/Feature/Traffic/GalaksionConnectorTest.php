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
use App\Services\Traffic\Connectors\GalaksionConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * Galaksion answers here as its API file shows it
 * (https://ssp2-api.galaksion.com/api/v1/doc, 1.0.0, read 25 December 2026),
 * a report's rows as a client of a live account found them: the campaign's
 * ID in `campaignId`, its name beside it in `campaign`.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['api_key' => 'k']);
    $this->connector = new GalaksionConnector;
});

afterEach(function () {
    // Never a bid, a budget, a campaign started or paused, nor money: what is written is the zones a campaign excludes. Without a JSON content type a GET is refused too.
    Http::assertNotSent(fn (Request $request): bool => ! $request->hasHeader('X-Auth-Token', 'k') || ! $request->hasHeader('Content-Type', 'application/json') || ($request->method() !== 'GET'
        && ($request->method() !== 'PATCH' || array_keys($request->data()) !== ['id', 'name', 'targeting'] || $request->data()['targeting']['zoneLimitationsExclude'] !== true)));
});

it('reads a turn: a day by campaign and zone in one report, what the campaigns say of themselves and what they exclude', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::Galaksion, 'reporting_timezone' => 'UTC']);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::Galaksion, 'credentials' => ['api_key' => 'k'], 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null]);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => 'a click made up']);
    $targeting = ['zoneLimitations' => [9155590], 'zoneLimitationsExclude' => true];
    galaksionNetwork($targeting, rows: ['2026-11-16' => [
        // Of the same account, sent elsewhere.
        galaksionRow(999, 68294, 4, 1, 1),
        galaksionRow(555, 68294, 1.25, 40, 2500),
        galaksionRow(555, 68295, 0.5, 0, 900),
    ]]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->block_lists_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 12:15:00')
        ->and(TrafficSpendDay::query()->orderByDesc('amount')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '2026-11-16', '', '68294', '1.25000000', 40, 2500],
            [$campaign->id, '2026-11-16', '', '68295', '0.50000000', 0, 900],
        ])
        ->and($campaign->fresh())->name->toBe('Tier 1 pops')->format->toBe('Popunder')->countries->toBe(['US', 'DE'])->devices->toBe(['mobile'])
        ->bid_model->toBe('cpm')->bid_mobile->toBe('0.700000')->bid_desktop->toBe('0.700000')->daily_budget->toBe('50.00')
        ->and(TrafficBlock::query()->sole())->level->toBe(TrafficBlockLevel::Zone)->ref->toBe('9155590')->method->toBe(TrafficBlockMethod::Panel);
});

it('reads every page of a day, and says when a row came twice for another', function (bool $twice) {
    // 10,000 rows a page: the last one of the first page is on the second again.
    $all = array_map(fn (int $zone): array => galaksionRow(555, $zone, 0.01, 0, 1), range(1, 10_002));
    Http::fake(['*' => function (Request $request) use ($all, $twice) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $from = (int) $query['offset'];

        return Http::response(['rows' => array_slice($all, $twice && $from > 0 ? $from - 1 : $from, $from > 0 ? 2 : 10_000), 'total' => [], 'countTotal' => 10_002, 'countRows' => 10_000]);
    }]);

    expect($this->connector->spendForDay($this->session, '2026-11-16', ['555']))->complete->toBe(! $twice)->rows->toHaveCount($twice ? 10_001 : 10_002);
    Http::assertSentCount(2);
})->with(['each once' => false, 'one twice' => true]);

it('takes no rows for a day with no spend, and refuses a report of another shape', function (Closure $spoil, bool $refused = true) {
    Http::fake(['*' => Http::response($spoil(galaksionReport([galaksionRow(555, 68294, 1.25, 40, 2500)])))]);
    $day = fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['555']);

    $refused
        ? expect($day)->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse))
        : expect($day())->complete->toBeTrue()->rows->toBe([]);
})->with([
    'nothing spent' => [fn (array $report): array => galaksionReport([]), false],
    'no rows' => [fn (array $report): array => array_diff_key($report, ['rows' => true])],
    'no count of them' => [fn (array $report): array => array_diff_key($report, ['countTotal' => true])],
    'no campaign but by name' => [fn (array $report): array => array_replace_recursive($report, ['rows' => [['campaignId' => null]]])],
    'no zone' => [fn (array $report): array => array_replace_recursive($report, ['rows' => [['zone' => null]]])],
    'no cost' => [fn (array $report): array => array_replace_recursive($report, ['rows' => [['money' => null]]])],
]);

it('opens an account by its balance, and says a refused key is refused', function () {
    Http::fake(['*/advertiser/balance' => Http::sequence([Http::response(['balance' => 114.07]), Http::response(['type' => 'AccessDeniedException', 'message' => 'Access denied', 'status' => 403], 403), Http::response(['rows' => []])])]);

    expect($this->connector->verify($this->session))->currency->toBe('USD')
        ->and(fn () => $this->connector->verify($this->session))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::Auth))
        ->and(fn () => $this->connector->verify($this->session))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
});

it('reads of a campaign what it says of itself, leaving out one the account doesn’t have or the API doesn’t show', function (array $says, array $expected) {
    $targeting = [];
    galaksionNetwork($targeting, campaign: $says);

    expect(array_map(fn ($campaign): array => [$campaign->id, $campaign->format, $campaign->countries, $campaign->bidModel, $campaign->bidMobile, $campaign->dailyBudget], $this->connector->campaigns($this->session, ['404', '400', 'a click made up', '555'])))->toBe([['555', ...$expected]]);
})->with([
    'a price a click for every country, no limit' => [['format' => 'native', 'businessModel' => 'SCPC', 'rates' => [galaksionRate([], 0.02)], 'limits' => ['dailyRevenue' => null]], ['Native', [], 'click', '0.020000', '0.00']],
    'other rates for other countries' => [['rates' => [galaksionRate(['US'], 0.7), galaksionRate(['DE'], 0.4)]], ['Popunder', ['US', 'DE'], null, null, '50.00']],
    'a price a conversion' => [['businessModel' => 'CPA'], ['Popunder', ['US', 'DE'], null, null, '50.00']],
    'no rate in force' => [['rates' => [galaksionRate(['US'], 0.7, to: '2026-11-16')]], ['Popunder', null, null, null, '50.00']],
]);

it('excludes zones by sending the whole list, with what else narrows the campaign as it was', function () {
    $targeting = ['platform' => 'mobile', 'os' => ['Android'], 'zoneLimitations' => [7393002, 78392942], 'zoneLimitationsExclude' => true, 'isps' => ['Verizon'], 'ispsExclude' => true, 'cities' => [], 'citiesExclude' => false, 'connections' => ['cellular']];
    galaksionNetwork($targeting);

    $result = $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['78392942', '94525424', '0', '2147483648', 'cats.example.com'], ['7393002', '11111']);

    // 78392942 is on it already and 11111 isn't; what is no zone's number isn't sent.
    expect($result)->httpStatus->toBe(204)->listed->toBe(['78392942', '94525424'])
        ->and(Http::recorded(fn (Request $request): bool => $request->method() === 'PATCH')->sole()[0]->data())->toBe(['id' => 555, 'name' => 'Tier 1 pops', 'targeting' => [
            'isps' => ['Verizon'], 'ispsExclude' => true, 'connections' => ['cellular'], 'zoneLimitations' => [78392942, 94525424], 'zoneLimitationsExclude' => true,
        ]])
        ->and($this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['94525424'], ['7393002']))->applied->toBeTrue()->httpStatus->toBeNull()
        ->and($this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, [], ['78392942', '94525424']))->applied->toBeTrue()->listed->toBe([]);
});

it('leaves alone a campaign that lists zones to allow, and one whose list it can’t read', function (array $targeting, ?TrafficConnectorFailure $failure) {
    galaksionNetwork($targeting);
    $read = $this->connector->blockLists($this->session, ['404', 'a click made up', '555'], TrafficBlockLevel::Zone);

    expect($read->lists)->toBe($failure === null ? [555 => []] : [])
        ->and($read->failure?->campaignId)->toBe($failure === TrafficConnectorFailure::UnexpectedResponse ? '555' : null);

    if ($failure !== null) {
        expect(fn () => $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['94525424'], []))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PATCH');
    }
})->with([
    'every zone' => [['zoneLimitations' => [], 'zoneLimitationsExclude' => false], null],
    'zones to allow' => [['zoneLimitations' => [1, 2], 'zoneLimitationsExclude' => false], TrafficConnectorFailure::Unsupported],
    'no list' => [['platform' => 'mobile'], TrafficConnectorFailure::UnexpectedResponse],
    'a zone that says nothing' => [['zoneLimitations' => [1, null], 'zoneLimitationsExclude' => true], TrafficConnectorFailure::UnexpectedResponse],
]);

/** A row of `GET /advertiser/statistics` by campaign and zone. */
function galaksionRow(int $campaign, int $zone, float $spent, int $clicks, int $impressions): array
{
    return ['campaignId' => $campaign, 'campaign' => "{$campaign} - Tier 1 pops", 'zone' => $zone, 'impressions' => $impressions, 'clicks' => $clicks, 'conversions' => 0, 'money' => $spent, 'cpm' => 0.5, 'cpc' => 0.03, 'ctr' => 1.6];
}

/** @param  list<array<string, mixed>>  $rows */
function galaksionReport(array $rows): array
{
    return ['rows' => $rows, 'total' => ['money' => array_sum(array_column($rows, 'money'))], 'countTotal' => count($rows), 'countRows' => count($rows)];
}

/** @param  list<string>  $geo */
function galaksionRate(array $geo, float $price, string $to = '2027-11-17'): array
{
    return ['geo' => $geo, 'price' => $price, 'cpaGoal' => null, 'dateFrom' => '2026-11-01', 'dateTo' => $to];
}

/**
 * Galaksion with one campaign, 555, in what it says of itself, its targeting
 * changed as the calls change it.
 *
 * @param  array<string, mixed>  $targeting
 * @param  array<string, list<array<string, mixed>>>  $rows  a day's report
 * @param  array<string, mixed>  $campaign  what it says over the file's own example
 */
function galaksionNetwork(array &$targeting, array $rows = [], array $campaign = []): void
{
    Http::fake(['ssp2-api.galaksion.com/api/v1/advertiser/*' => function (Request $request) use (&$targeting, $rows, $campaign) {
        $path = substr((string) parse_url($request->url(), PHP_URL_PATH), strlen('/api/v1/advertiser/'));
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        if ($path === 'statistics') {
            $day = substr($query['dateFrom'], 0, 10);
            $asked = [$query['dateFrom'], $query['dateTo'], $query['groupBy'], $query['orderBy']] === ["{$day} 00:00:00", "{$day} 23:59:59", ['campaign', 'zone'], ['field' => 'money', 'direction' => 'desc']];

            return $asked ? Http::response(galaksionReport($rows[$day] ?? [])) : Http::response(['type' => 'ValidationException', 'message' => 'Bad request', 'status' => 400, 'errors' => []], 400);
        }

        if ($request->method() === 'PATCH') {
            $targeting = [...$targeting, ...$request->data()['targeting']];

            return Http::response(null, 204);
        }

        return match ($path) {
            'campaigns/555' => Http::response([
                'id' => 555, 'name' => 'Tier 1 pops', 'businessModel' => 'SCPM', 'status' => ['label' => 'Active', 'value' => 'active'], 'createdAt' => '2026-11-01', 'format' => 'pops', 'link' => 'https://example.com/?cid={click_id}',
                'targeting' => ['platform' => 'mobile', ...$targeting],
                // The first ended when the campaign got the other two.
                'rates' => [galaksionRate(['US', 'FR'], 0.9, to: '2026-11-10'), galaksionRate(['us'], 0.7), galaksionRate(['DE'], 0.7)],
                'limits' => ['dailyImpression' => null, 'totalImpression' => null, 'dailyRevenue' => 50, 'totalRevenue' => null],
                ...$campaign,
            ]),
            'campaigns/400' => Http::response(['type' => 'BadRequestException', 'message' => 'Format error', 'status' => 400], 400),
            default => Http::response(['type' => 'NotFoundException', 'message' => 'Campaign not found', 'status' => 404], 404),
        };
    }]);
}
