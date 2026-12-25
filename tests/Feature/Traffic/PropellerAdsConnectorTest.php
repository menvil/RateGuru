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
use App\Services\Traffic\Connectors\PropellerAdsConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * PropellerAds answers here as its API file shows it
 * (https://ssp-api.propellerads.com/v5/docs/adv/specs.yaml, 5.0, read 25
 * December 2026), with the `zone_id` that clients of live accounts found in a
 * row of its report: a report under `items`, a list under `result`, a
 * campaign's zones under `zone`.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['api_token' => 't']);
    $this->connector = new PropellerAdsConnector;
});

afterEach(function () {
    // Never a bid, a budget, a campaign started or paused, nor money, nor the zones a campaign allows: what is written is those it forbids.
    Http::assertNotSent(fn (Request $request): bool => ! $request->hasHeader('Authorization', 'Bearer t') || ($request->method() !== 'GET'
        && (! in_array($request->method(), ['PATCH', 'PUT'], true) || preg_match('#/adv/campaigns/\d+/targeting/exclude/zone$#', $request->url()) !== 1 || array_keys($request->data()) !== ['zone'])));
});

it('reads a turn: a day by campaign and zone in one report, what the campaigns say of themselves and what they forbid', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::PropellerAds, 'reporting_timezone' => 'UTC']);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::PropellerAds, 'credentials' => ['api_token' => 't'], 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null]);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => 'a click made up']);
    // Another account's, named by a click made up: refused with 403, and never taken for a token refused.
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '403']);
    $forbidden = ['9155590'];
    propellerAdsNetwork($forbidden, rows: ['2026-11-16' => [
        propellerAdsRow(555, 68294, 1.250004, 40, 2500),
        propellerAdsRow(555, 68295, 0.0004, 0, 9),
        // Of the same account, sent elsewhere.
        propellerAdsRow(999, 68294, 4, 1, 1),
    ]]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->block_lists_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 12:10:00')
        ->and(TrafficSpendDay::query()->orderByDesc('amount')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '2026-11-16', '', '68294', '1.25000400', 40, 2500],
            [$campaign->id, '2026-11-16', '', '68295', '0.00040000', 0, 9],
        ])
        ->and($campaign->fresh())->name->toBe('Tier 1 pops')->format->toBeNull()->countries->toBe(['US', 'DE'])
        ->bid_model->toBe('cpm')->bid_mobile->toBe('1.200000')->bid_desktop->toBe('1.200000')->daily_budget->toBe('50.00')
        ->and(TrafficBlock::query()->sole())->level->toBe(TrafficBlockLevel::Zone)->ref->toBe('9155590')->method->toBe(TrafficBlockMethod::Panel);
});

it('reads every page of a day, and says when its rows don’t add up to the whole', function (float $total, bool $complete) {
    $asked = [];
    Http::fake(['*/adv/statistics*' => function (Request $request) use (&$asked, $total) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $asked[] = $query['page'];
        $all = array_map(fn (int $zone): array => propellerAdsRow(555, $zone, 0.1, 1, 10), range(1, 5));

        return Http::response([...propellerAdsReport(array_slice($all, ((int) $query['page'] - 1) * 2, 2)), 'totals' => ['money' => $total], 'total_items' => 5]);
    }]);

    $report = $this->connector->spendForDay($this->session, '2026-11-16', ['555']);

    expect($asked)->toBe(['1', '2', '3'])
        ->and(array_column($report->rows, 'zone'))->toBe(['1', '2', '3', '4', '5'])
        ->and($report->complete)->toBe($complete);
})->with(['whole' => [0.5, true], 'a row short' => [0.6, false]]);

it('takes no rows for a day with no spend, and refuses a report of another shape', function (Closure $spoil, bool $refused = true) {
    Http::fake(['*' => Http::response($spoil(propellerAdsReport([propellerAdsRow(555, 68294, 1.25, 40, 2500)])))]);
    $day = fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['555']);

    $refused
        ? expect($day)->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse))
        : expect($day())->complete->toBeTrue()->rows->toBe([]);
})->with([
    'nothing spent' => [fn (array $report): array => ['items' => [], 'totals' => [], 'total_items' => 0], false],
    'no rows' => [fn (array $report): array => array_diff_key($report, ['items' => true])],
    'no count of them' => [fn (array $report): array => array_diff_key($report, ['total_items' => true])],
    'a page missing' => [fn (array $report): array => ['items' => [], 'total_items' => 5] + $report],
    'no total' => [fn (array $report): array => array_diff_key($report, ['totals' => true])],
    'no campaign' => [fn (array $report): array => array_replace_recursive($report, ['items' => [['campaign_id' => null]]])],
    'no zone' => [fn (array $report): array => array_replace_recursive($report, ['items' => [['zone_id' => null]]])],
    'no cost' => [fn (array $report): array => array_replace_recursive($report, ['items' => [['money' => null]]])],
]);

it('opens an account whose report its token reads, and says a token refused is refused', function () {
    // As it answered a call without a token, 25 December 2026.
    Http::fake(['*/adv/statistics*' => Http::sequence([Http::response(propellerAdsReport([])), Http::response(['errors' => ['Invalid credentials.']], 401)])]);

    expect($this->connector->verify($this->session))->currency->toBe('USD')
        ->and(fn () => $this->connector->verify($this->session))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::Auth));
});

it('reads of a campaign what it says of itself, leaving out one the account doesn’t have', function (array $says, array $rates, array $expected) {
    $forbidden = [];
    propellerAdsNetwork($forbidden, campaign: $says, rates: $rates);

    expect(array_map(fn ($campaign): array => [$campaign->id, $campaign->countries, $campaign->bidModel, $campaign->bidMobile, $campaign->dailyBudget], $this->connector->campaigns($this->session, ['404', 'a click made up', '99999999999', '555'])))->toBe([['555', ...$expected]]);
})->with([
    'a price a click, no limit' => [['rate_model' => 'scpc', 'limit_daily_amount' => null], [[['us'], 0.03]], [['US'], 'click', '0.030000', '0.00']],
    'other rates for other countries' => [[], [[['us', 'ca'], 1.2], [['de'], 0.8]], [['US', 'CA', 'DE'], null, null, '50.00']],
    'a price a conversion' => [['rate_model' => 'cpag'], [[['us'], 3]], [['US'], null, null, '50.00']],
    'no rate in force' => [[], [], [null, null, null, '50.00']],
]);

it('adds zones as they are, and takes one off by sending the rest', function () {
    $forbidden = ['7393002', '78392942'];
    propellerAdsNetwork($forbidden);

    $added = $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['78392942', '94525424', 'cats.example.com'], ['11111']);

    // 78392942 is on it already and 11111 isn't; what is no zone's number isn't sent.
    expect($added)->httpStatus->toBe(200)->listed->toBe(['7393002', '78392942', '94525424'])
        ->and($this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['16120703'], ['7393002']))->applied->toBeTrue()->listed->toBe(['78392942', '94525424', '16120703'])
        ->and($this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['16120703'], ['7393002']))->applied->toBeTrue()->httpStatus->toBeNull()
        ->and(Http::recorded(fn (Request $request): bool => $request->method() !== 'GET')->map(fn (array $pair): array => [$pair[0]->method(), $pair[0]->data()['zone']])->values()->all())->toBe([
            ['PATCH', ['94525424']],
            ['PUT', ['78392942', '94525424', '16120703']],
        ]);
});

it('says why a change isn’t made: a list that is full, a campaign archived there', function () {
    $forbidden = array_map('strval', range(1, 5000));
    propellerAdsNetwork($forbidden, writes: 403);
    $change = fn (array $add, array $remove) => fn () => $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, $add, $remove);

    expect($change(['5001'], []))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::LimitReached))
        // Never for a token refused, which would stop the whole connection.
        ->and($change(['5001'], ['1']))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::Rejected));
});

it('leaves alone a campaign that lists zones to allow, and one whose list it can’t read', function (array $lists, TrafficConnectorFailure $failure) {
    $forbidden = ['7393002'];
    propellerAdsNetwork($forbidden, answers: $lists);
    $read = $this->connector->blockLists($this->session, ['404', '403', 'a click made up', '555'], TrafficBlockLevel::Zone);

    expect($read->lists)->toBe([])
        ->and($read->failure?->campaignId)->toBe($failure === TrafficConnectorFailure::Unsupported ? null : '555')
        ->and(fn () => $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['94525424'], []))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
})->with([
    'zones to allow' => [['include' => ['zone' => ['1', '2']]], TrafficConnectorFailure::Unsupported],
    'no list to allow' => [['include' => ['items' => []]], TrafficConnectorFailure::UnexpectedResponse],
    'no list to forbid' => [['exclude' => ['items' => []]], TrafficConnectorFailure::UnexpectedResponse],
    'a zone that says nothing' => [['exclude' => ['zone' => ['1', null]]], TrafficConnectorFailure::UnexpectedResponse],
]);

/** A row of `GET /adv/statistics` by campaign and zone. */
function propellerAdsRow(int $campaign, int $zone, float $money, int $clicks, int $impressions): array
{
    return ['campaign_id' => $campaign, 'zone_id' => $zone, 'impressions' => $impressions, 'clicks' => $clicks, 'conversions' => 0, 'money' => $money, 'payout' => 0, 'spent' => round($money, 3), 'vat' => 0, 'spent_with_vat' => round($money, 3), 'cpm' => 0.5, 'cpc' => 0.03];
}

/** @param  list<array<string, mixed>>  $rows */
function propellerAdsReport(array $rows): array
{
    return ['items' => $rows, 'totals' => ['money' => array_sum(array_column($rows, 'money'))], 'per_page' => 20000, 'total_pages' => 1, 'total_items' => count($rows), 'vat_percent' => 0, 'user_has_campaigns' => true];
}

/**
 * PropellerAds with one campaign, 555, in what it says of itself, and the
 * zones it forbids, changed as the calls change them.
 *
 * @param  list<string>  $forbidden
 * @param  array<string, list<array<string, mixed>>>  $rows  a day's report
 * @param  array<string, mixed>  $campaign  what it says over the file's own example
 * @param  list<array{0: list<string>, 1: float}>  $rates  the countries and the price of each
 * @param  array<string, mixed>  $answers  by the list, in place of what the network would answer
 */
function propellerAdsNetwork(array &$forbidden, array $rows = [], array $campaign = [], array $rates = [[['us'], 1.2], [['de'], 1.2]], array $answers = [], int $writes = 200): void
{
    Http::fake(['ssp-api.propellerads.com/v5/adv/*' => function (Request $request) use (&$forbidden, $rows, $campaign, $rates, $answers, $writes) {
        $path = substr((string) parse_url($request->url(), PHP_URL_PATH), strlen('/v5/adv/'));
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $list = fn (array $rows): array => ['result' => $rows, 'meta' => ['total_items' => count($rows), 'total_pages' => $rows === [] ? 0 : 1, 'page_size' => 100, 'page' => 1]];

        if ($path === 'statistics') {
            $day = substr($query['day_from'], 0, 10);
            $asked = [$query['group_by'], $query['day_from'], $query['day_to'], $query['tz']] === [['campaign_id', 'zone_id'], "{$day} 00:00:00", "{$day} 23:59:59", '+0000'];

            return $asked ? Http::response(propellerAdsReport($rows[$day] ?? [])) : Http::response(['tz' => ['The value you selected is not a valid choice.']], 400);
        }

        if ($path === 'campaigns') {
            return Http::response($list(in_array('555', $query['id'], true) ? [['id' => 555, 'direction_id' => 2, 'name' => 'Tier 1 pops', 'rate_model' => 'scpm', 'status' => 6, 'is_archived' => 0, 'limit_daily_amount' => 50, 'limit_total_amount' => null, ...$campaign]] : []));
        }

        if ($path === 'campaigns/rates/') {
            return $query['campaign_ids'] === ['555'] && $query['only_active'] === '1'
                ? Http::response($list(array_map(fn (array $rate): array => ['id' => 12345, 'campaign_id' => 555, 'countries' => $rate[0], 'amount' => $rate[1], 'started_at' => 1513864800, 'finished_at' => null], $rates)))
                : Http::response(['message' => 'Validation failed', 'errors' => []], 400);
        }

        if ($request->method() !== 'GET') {
            if ($writes === 200) {
                $forbidden = $request->method() === 'PUT' ? $request->data()['zone'] : [...$forbidden, ...$request->data()['zone']];
            }

            return Http::response($writes === 200 ? $request->data() : ['message' => 'Access denied'], $writes);
        }

        return match ($path) {
            'campaigns/555/targeting/include/zone' => Http::response($answers['include'] ?? ['zone' => []]),
            'campaigns/555/targeting/exclude/zone' => Http::response($answers['exclude'] ?? ['zone' => $forbidden]),
            'campaigns/403/targeting/include/zone' => Http::response(['message' => 'Access denied'], 403),
            default => Http::response(['message' => 'Not found'], 404),
        };
    }]);
}
