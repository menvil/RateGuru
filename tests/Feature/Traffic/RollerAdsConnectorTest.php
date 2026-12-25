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
use App\Services\Traffic\Connectors\RollerAdsConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * RollerAds answers here as its API file shows it
 * (https://api.rollerads.com/v2/docs-json, 2.0, read 25 December 2026) with
 * the header that takes the balance off: a report's rows with the fields of
 * its breakdown alone, a campaign with what it is narrowed by under
 * `targetings`, an allow and a deny list each.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['access_token' => 't']);
    $this->connector = new RollerAdsConnector;
});

afterEach(function () {
    // Never a bid, a budget, a campaign started or paused, nor money: what is written is the feeds and zones a campaign blocks, and none to allow.
    Http::assertNotSent(fn (Request $request): bool => ! $request->hasHeader('X-ACCESS-TOKEN', 't') || ! $request->hasHeader('X-Response-Balance', 'off') || ($request->method() !== 'GET'
        && ($request->method() !== 'POST' || preg_match('#/campaigns/\d+/(feed|zone)$#', $request->url()) !== 1 || array_keys($request->data()) !== ['allow', 'deny'] || $request->data()['allow'] !== [])));
});

it('reads a turn: a day by campaign and zone in one report, what the campaigns say of themselves and what they block', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::RollerAds, 'reporting_timezone' => 'UTC']);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::RollerAds, 'credentials' => ['access_token' => 't'], 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null]);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => 'a click made up']);
    // Another account's, named by a click made up: refused with 403, and never taken for a token refused.
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '403']);
    $denied = ['account' => [71], 'zone' => [9155590]];
    rollerAdsNetwork($denied, rows: ['2026-11-16' => [
        rollerAdsRow(555, 68294924, 1.25, 40, 2500),
        rollerAdsRow(555, 68294925, 0.5, 0, 900),
        // Of the same account, sent elsewhere.
        rollerAdsRow(999, 68294924, 4, 1, 1),
    ]]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->block_lists_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 12:10:00')
        ->and(TrafficSpendDay::query()->orderByDesc('amount')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '2026-11-16', '', '68294924', '1.25000000', 40, 2500],
            [$campaign->id, '2026-11-16', '', '68294925', '0.50000000', 0, 900],
        ])
        ->and($campaign->fresh())->name->toBe('Tier 1 pops')->format->toBe('Popunder')->countries->toBe(['US', 'GB'])->devices->toBe(['mobile'])
        ->bid_model->toBe('cpm')->bid_mobile->toBe('0.350000')->bid_desktop->toBe('0.350000')->daily_budget->toBe('50.00')
        ->and(TrafficBlock::query()->orderBy('ref')->get()->map(fn (TrafficBlock $block): array => [$block->level, $block->ref, $block->method])->all())->toBe([
            [TrafficBlockLevel::Site, '71', TrafficBlockMethod::Panel],
            [TrafficBlockLevel::Zone, '9155590', TrafficBlockMethod::Panel],
        ]);
});

it('takes no rows for a day with no spend, says when one is missing, and refuses a report of another shape', function (Closure $spoil, ?bool $complete = null, int $rows = 0) {
    Http::fake(['*' => Http::response($spoil(rollerAdsReport([rollerAdsRow(555, 68294924, 1.25, 40, 2500)])))]);
    $day = fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['555', 'a click made up']);

    $complete === null
        ? expect($day)->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse))
        : expect($day())->complete->toBe($complete)->rows->toHaveCount($rows);
})->with([
    'nothing spent' => [fn (array $report): array => rollerAdsReport([]), true, 0],
    'a row missing' => [fn (array $report): array => ['rows_count' => 2] + $report, false, 1],
    'wrapped with the balance' => [fn (array $report): array => ['balance_current' => 10.5, 'response' => $report]],
    'no count of the rows' => [fn (array $report): array => array_diff_key($report, ['rows_count' => true])],
    'no campaign' => [fn (array $report): array => array_replace_recursive($report, ['rows' => [['campaign_id' => null]]])],
    'no zone' => [fn (array $report): array => array_replace_recursive($report, ['rows' => [['zone_id' => null]]])],
    'no cost' => [fn (array $report): array => array_replace_recursive($report, ['rows' => [['amt_imoney' => null]]])],
]);

it('opens a dollar account, and says what is wrong with another', function (array $who, ?TrafficConnectorFailure $failure) {
    Http::fake(['*/whoami' => Http::response($who)]);

    $failure === null
        ? expect($this->connector->verify($this->session))->label->toBe('RollerAds account 42')->currency->toBe('USD')
        : expect(fn () => $this->connector->verify($this->session))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
})->with([
    'in dollars' => [['is_logged_in' => true, 'account' => ['account_id' => 42, 'account_currency' => 'USD']], null],
    'in euros' => [['is_logged_in' => true, 'account' => ['account_id' => 42, 'account_currency' => 'EUR']], TrafficConnectorFailure::Currency],
    // As it answered a call without a token, 25 December 2026.
    'a token it doesn’t know' => [['is_logged_in' => false], TrafficConnectorFailure::Auth],
    'no account' => [['is_logged_in' => true], TrafficConnectorFailure::UnexpectedResponse],
]);

it('reads of a campaign what it says of itself, asking for none the account doesn’t list', function (array $says, array $expected) {
    $denied = [];
    rollerAdsNetwork($denied, campaign: $says);

    expect(array_map(fn ($campaign): array => [$campaign->id, $campaign->format, $campaign->countries, $campaign->devices, $campaign->bidModel, $campaign->bidMobile, $campaign->dailyBudget], $this->connector->campaigns($this->session, ['404', 'a click made up', '555'])))->toBe([['555', ...$expected]]);
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/404'));
})->with([
    'a price a click, no limit' => [['format_id' => 7, 'bid_model_id' => 10, 'campaign_bid' => 0.003, 'campaign_spent_day' => 0], ['Direct click', ['US', 'GB'], ['mobile'], 'click', '0.003000', '0.00']],
    'a price a conversion' => [['format_id' => 1, 'bid_model_id' => 7], ['Push', ['US', 'GB'], ['mobile'], null, null, '50.00']],
    'narrowed another way' => [['targetings' => ['geo' => rollerAdsTargeting('geo', ['country' => [1], 'countryType' => false]), 'device' => rollerAdsTargeting('device', ['type' => ['desktop', 'smart fridge']])]], ['Popunder', null, null, 'cpm', '0.350000', '50.00']],
    'a country it doesn’t name' => [['targetings' => ['geo' => rollerAdsTargeting('geo', ['country' => [1, 999], 'countryType' => true])]], ['Popunder', null, null, 'cpm', '0.350000', '50.00']],
]);

it('blocks by sending the whole list, and says when one let go stays', function (bool $replaces) {
    $denied = ['zone' => [7393002, 78392942]];
    rollerAdsNetwork($denied, replaces: $replaces);

    $added = $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['78392942', '94525424', '0', '4294967296', 'cats.example.com'], ['11111']);

    // 78392942 is on it already and 11111 isn't; what is no zone's number isn't sent.
    expect($added)->httpStatus->toBe(200)->listed->toBe(['7393002', '78392942', '94525424'])
        ->and($this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['71'], []))->applied->toBeTrue()
        ->and($this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, [], ['7393002']))->applied->toBe($replaces)
        ->and(Http::recorded(fn (Request $request): bool => $request->method() === 'POST')->map(fn (array $pair): array => [str($pair[0]->url())->after('/v2')->toString(), $pair[0]->data()['deny']])->values()->all())->toBe([
            ['/campaigns/555/zone', [7393002, 78392942, 94525424]],
            ['/campaigns/555/feed', [71]],
            ['/campaigns/555/zone', [78392942, 94525424]],
        ])
        ->and($this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['94525424'], []))->applied->toBeTrue()->httpStatus->toBeNull();
})->with(['a list that takes the place of the one there' => true, 'one put beside it' => false]);

it('leaves alone a campaign that lists zones to allow, and one whose list it can’t read', function (mixed $zone, ?TrafficConnectorFailure $failure) {
    $denied = [];
    rollerAdsNetwork($denied, campaign: ['targetings' => ['zone' => $zone]]);
    $read = $this->connector->blockLists($this->session, ['404', '403', 'a click made up', '555'], TrafficBlockLevel::Zone);

    expect($read->lists)->toBe($failure === null ? [555 => []] : [])
        ->and($read->failure?->campaignId)->toBe($failure === TrafficConnectorFailure::UnexpectedResponse ? '555' : null);

    if ($failure !== null) {
        expect(fn () => $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['94525424'], []))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
    }
})->with([
    'nothing by zone' => [null, null],
    'every zone' => [rollerAdsTargeting('zone', ['def' => true]), null],
    'zones to allow' => [rollerAdsTargeting('zone', ['allow' => [1, 2], 'def' => false]), TrafficConnectorFailure::Unsupported],
    'no list' => [rollerAdsTargeting('zone', ['blocked' => [1]]), TrafficConnectorFailure::UnexpectedResponse],
    'a list that is nothing' => [rollerAdsTargeting('zone', ['allow' => null, 'deny' => null]), TrafficConnectorFailure::UnexpectedResponse],
    'a zone that says nothing' => [rollerAdsTargeting('zone', ['deny' => [1, null]]), TrafficConnectorFailure::UnexpectedResponse],
    'another shape' => [[7393002], TrafficConnectorFailure::UnexpectedResponse],
]);

/** A row of `GET /statistics/adv` by campaign and zone. */
function rollerAdsRow(int $campaign, int $zone, float $spent, int $clicks, int $impressions): array
{
    return ['campaign_id' => $campaign, 'campaign_title' => 'Tier 1 pops', 'zone_id' => $zone, 'amt_imoney' => $spent, 'cnt_click' => $clicks, 'cnt_conversion' => 0, 'cnt_impression' => $impressions, 'cpa' => 0, 'cpc' => 0.03, 'cpm' => 0.5, 'cr' => 0, 'ctr' => 1.6];
}

/** @param  list<array<string, mixed>>  $rows */
function rollerAdsReport(array $rows): array
{
    return ['group' => 'campaign-zone', 'last_update' => '2026-11-17 11:45:17', 'rows' => $rows, 'summary' => [['amt_imoney' => array_sum(array_column($rows, 'amt_imoney'))]], 'page' => ['current' => 1, 'limit' => 100500, 'max' => 1], 'rows_count' => count($rows)];
}

/** @param  array<string, mixed>  $value */
function rollerAdsTargeting(string $type, array $value): array
{
    return ['targeting_type' => $type, 'targeting_value' => $value];
}

/**
 * RollerAds with one campaign, 555, in what it says of itself, and what it
 * denies by the name of the targeting, changed as the calls change it.
 *
 * @param  array<string, list<int>>  $denied
 * @param  array<string, list<array<string, mixed>>>  $rows  a day's report
 * @param  array<string, mixed>  $campaign  what it says over the file's own example
 */
function rollerAdsNetwork(array &$denied, array $rows = [], array $campaign = [], bool $replaces = true): void
{
    Http::fake(['api.rollerads.com/v2/*' => function (Request $request) use (&$denied, $rows, $campaign, $replaces) {
        $path = substr((string) parse_url($request->url(), PHP_URL_PATH), strlen('/v2/'));
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        if ($path === 'statistics/adv') {
            $asked = preg_match('/\Abw\|(\S+) 00:00:00;\1 23:59:59\z/', $query['filters']['ts'], $day) === 1 && [$query['group'], $query['timezone']] === ['campaign-zone', 'UTC'];

            return $asked ? Http::response(rollerAdsReport($rows[$day[1]] ?? [])) : Http::response(['code' => 'validation'], 400);
        }

        if ($request->method() === 'POST') {
            $type = ['feed' => 'account', 'zone' => 'zone'][basename($path)];
            $denied[$type] = $replaces ? $request->data()['deny'] : array_values(array_unique([...$denied[$type] ?? [], ...$request->data()['deny']]));

            return Http::response(['msg' => 'ok', 'target' => ['allow' => [], 'def' => true, 'deny' => $request->data()['deny']]]);
        }

        return match ($path) {
            'misc/countries' => Http::response([
                ['country' => 'us', 'country_id' => 1, 'country_iso' => 'USA', 'country_iso2' => 'US', 'country_title' => 'United States', 'world_region' => 'NA'],
                ['country' => 'gb', 'country_id' => 2, 'country_iso' => 'GBR', 'country_iso2' => 'GB', 'country_title' => 'United Kingdom', 'world_region' => 'EU'],
            ]),
            'campaigns/list' => Http::response([['bid_model_id' => 2, 'campaign_status' => 'active', 'format_id' => 2, 'account_id' => 42, 'campaign_id' => 555, 'campaign_title' => 'Tier 1 pops']]),
            'campaigns/555' => Http::response([
                'campaign_id' => 555, 'campaign_title' => 'Tier 1 pops', 'campaign_status' => 'active', 'format_id' => 2, 'bid_model_id' => 2, 'campaign_bid' => 0.35, 'campaign_spent_day' => 50, 'campaign_spent_total' => 0,
                'targetings' => [
                    'geo' => rollerAdsTargeting('geo', ['city' => [], 'cityNames' => [], 'cityType' => true, 'country' => [1, 2], 'countryType' => true, 'def' => true, 'region' => [], 'regionNames' => [], 'regionType' => true]),
                    'device' => rollerAdsTargeting('device', ['def' => true, 'os' => ['Android'], 'osVersion' => [], 'type' => ['mobile', 'tablet']]),
                    ...array_map(fn (array $ids): array => rollerAdsTargeting('zone', ['allow' => [], 'def' => true, 'deny' => $ids]), $denied),
                ],
                ...$campaign,
            ]),
            'campaigns/403' => Http::response(['code' => 'forbidden'], 403),
            default => Http::response(['code' => 'not_found'], 404),
        };
    }]);
}
