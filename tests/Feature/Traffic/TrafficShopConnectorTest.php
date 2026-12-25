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
use App\Services\Traffic\Connectors\TrafficShopConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * TrafficShop answers here as its documentation shows it
 * (https://api.trafficshop.com/docs/advertisers/api_data.json, 1.1.0): a
 * report's rows as values alone under its headers, impressions as text, a
 * campaign's black lists beside its countries, their domains in pages.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['api_key' => 'k']);
    $this->connector = new TrafficShopConnector;
});

afterEach(function () {
    // Nothing is written there but domains on and off black lists.
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET'
        && ($request->method() !== 'PUT' || preg_match('#/domain_filters/blacklist/\d+/domains/(add|delete)$#', $request->url()) !== 1 || array_keys($request->data()) !== ['domains']));
});

it('reads a turn: a day by campaign and the number of its sites, what the campaigns are and whom their black lists hold', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::TrafficShop, 'preset_key' => 'trafficshop', 'reporting_timezone' => 'Europe/Amsterdam', 'link_params' => config('traffic_presets.presets.trafficshop.link_params')]);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::TrafficShop, 'credentials' => ['api_key' => 'k'], 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '10742', 'name' => null]);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '404']);
    $lists = [1 => ['bad.example.com', 'worse.example.com']];
    trafficShop($lists, [10742 => trafficShopCampaign([1])], ['2026-11-16' => [
        [10742, 11712, '2601', 3, 5.58449],
        [10742, 11713, '90', 0, 0.04],
        // Of the same account, sent elsewhere.
        [99, 11712, '10', 1, 2],
    ]]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->block_lists_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->and(TrafficSpendDay::query()->orderBy('zone_ref')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '2026-11-16', '', '11712', '5.58449000', 3, 2601],
            [$campaign->id, '2026-11-16', '', '11713', '0.04000000', 0, 90],
        ])
        ->and($campaign->fresh())->name->toBe('Tier 1')->format->toBe('Mobile popunder')->countries->toBe(['CA', 'US'])->bid_model->toBe('cpm')->bid_mobile->toBe('1.250000')
        ->and(TrafficBlock::query()->orderBy('ref')->pluck('method', 'ref')->all())->toBe(['bad.example.com' => TrafficBlockMethod::Panel, 'worse.example.com' => TrafficBlockMethod::Panel]);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'start-date=2026-11-16&end-date=2026-11-16&dimensions=campaignId%2CsiteId&metrics=impressions%2Cclicks%2Cspent')
        && str_contains($request->url(), 'timezone=Europe%2FAmsterdam') && $request->hasHeader('Authorization', 'Bearer k'));
});

it('reads a long day page by page, and closes it once its rows add up to the whole', function (float $total, bool $complete) {
    $rows = array_map(fn (int $site): array => [10742, $site, '10', 1, 0.1], range(1, 5));
    Http::fake(['*/analytics*' => fn (Request $request) => trafficShopReport(array_slice($rows, (int) $request->data()['start-index'], 2), 5, $total)]);

    $report = $this->connector->spendForDay($this->session, '2026-11-16', ['10742']);

    expect(array_column($report->rows, 'zone'))->toBe(['1', '2', '3', '4', '5'])
        ->and($report->complete)->toBe($complete);
    Http::assertSentCount(3);
})->with(['whole' => [0.5, true], 'a row short' => [0.6, false]]);

it('takes a day without rows for one without spend, and an answer of another shape for no report', function (array $spoiled, bool $read) {
    Http::fake(['*/analytics*' => Http::response([...trafficShopReport([[10742, 11712, '10', 1, 0.1]], 1, 0.1, raw: true), ...$spoiled])]);
    $day = fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['10742']);

    $read
        ? expect($day())->rows->toBe([])->complete->toBeTrue()
        : expect($day)->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
})->with([
    'nothing spent' => [['rows' => [], 'totalResults' => 0, 'totalsForAllResults' => []], true],
    'no rows' => [['rows' => null], false],
    'rows missing' => [['rows' => [], 'totalResults' => 3], false],
    'no count of rows' => [['totalResults' => null], false],
    'other columns' => [['columnHeaders' => [['name' => 'siteId'], ['name' => 'campaignId'], ['name' => 'impressions'], ['name' => 'clicks'], ['name' => 'spent']]], false],
    'a row short of a value' => [['rows' => [[10742, 11712, '10', 1]]], false],
    'no site' => [['rows' => [[10742, null, '10', 1, 0.1]]], false],
    'no cost' => [['rows' => [[10742, 11712, '10', 1, null]]], false],
]);

it('names the account by its login, and takes a key refused for one', function () {
    $lists = [];
    trafficShop($lists);

    expect($this->connector->verify($this->session))->label->toBe('owner')->currency->toBe('USD')
        ->and(fn () => $this->connector->verify(new ConnectorSession(['api_key' => 'another'])))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::Auth));
});

it('puts domains on the campaign’s first black list and takes them off every one of its lists', function () {
    $lists = [1 => ['a.example.com', 'b.example.com'], 2 => ['b.example.com', 'c.example.com'], 3 => ['d.example.com']];
    trafficShop($lists, [10742 => trafficShopCampaign([1, 2])], page: 1);

    $result = $this->connector->applyBlockDelta($this->session, '10742', TrafficBlockLevel::Site, ['c.example.com', 'new.example.com', '11712'], ['b.example.com', 'gone.example.com']);

    // c is on one of them already, "gone" on none, and a number is no domain: none of them is sent.
    expect($result)->applied->toBeFalse()->httpStatus->toBe(200)->listed->toBe(['a.example.com', 'new.example.com', 'c.example.com'])
        ->and($lists)->toBe([1 => ['a.example.com', 'new.example.com'], 2 => ['c.example.com'], 3 => ['d.example.com']])
        ->and($this->connector->applyBlockDelta($this->session, '10742', TrafficBlockLevel::Site, ['new.example.com'], ['b.example.com']))->applied->toBeTrue()->httpStatus->toBeNull();
});

it('blocks nothing for a campaign without a black list, and leaves alone one that lists the domains to allow', function (array $targeting, ?array $read, TrafficConnectorFailure $failure) {
    $lists = [1 => ['a.example.com']];
    trafficShop($lists, [10742 => ['targeting' => $targeting] + trafficShopCampaign([1]), 10743 => trafficShopCampaign([1])]);

    $result = $this->connector->blockLists($this->session, ['10742', '404', '403', 'made-up', '10743'], TrafficBlockLevel::Site);

    expect($result->lists)->toBe(($read === null ? [] : [10742 => $read]) + [10743 => ['a.example.com']])
        ->and($result->failure?->campaignId)->toBe($failure === TrafficConnectorFailure::UnexpectedResponse ? '10742' : null)
        ->and(fn () => $this->connector->applyBlockDelta($this->session, '10742', TrafficBlockLevel::Site, ['new.example.com'], []))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
})->with([
    'no list' => [['domain_filters' => []], [], TrafficConnectorFailure::NoList],
    'a white list' => [['domain_filters' => [['id' => 1, 'type' => 'blacklist', 'name' => 'Bad'], ['id' => 2, 'type' => 'whitelist', 'name' => 'Good']]], null, TrafficConnectorFailure::Unsupported],
    'its lists not said' => [['countries' => []], null, TrafficConnectorFailure::UnexpectedResponse],
    'a list of another kind' => [['domain_filters' => [['id' => 1, 'type' => 'pricelist', 'name' => '?']]], null, TrafficConnectorFailure::UnexpectedResponse],
]);

it('says a list it was refused, and never takes that for a campaign it doesn’t have', function () {
    Http::fake([
        '*/campaigns/10742' => Http::response(trafficShopCampaign([1])),
        '*/domains?*' => Http::response(['error' => 'Forbidden'], 403),
    ]);

    expect($this->connector->blockLists($this->session, ['10742'], TrafficBlockLevel::Site))->lists->toBe([])->failure->failure->toBe(TrafficConnectorFailure::UnexpectedResponse);
});

it('reads no list it can’t read whole', function (array $answer) {
    Http::fake([
        '*/campaigns/10742' => Http::response(trafficShopCampaign([1])),
        '*/domains?*' => Http::response($answer),
    ]);

    expect($this->connector->blockLists($this->session, ['10742'], TrafficBlockLevel::Site)->failure?->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse);
})->with([
    'no domains' => [['total' => 0, 'current_page' => 1, 'count_pages' => 1]],
    'the first page for every one' => [['domains' => ['a.example.com'], 'total' => 2, 'current_page' => 1, 'count_pages' => 2]],
    'fewer than it says' => [['domains' => [], 'total' => 2, 'current_page' => 1, 'count_pages' => 1]],
]);

it('shows a campaign’s bid only where it has one', function () {
    $lists = [];
    $campaign = trafficShopCampaign([]);
    unset($campaign['campaign']['bid']);
    trafficShop($lists, [10742 => $campaign]);

    expect($this->connector->campaigns($this->session, ['10742'])[0])->bidModel->toBeNull()->bidMobile->toBeNull()->format->toBe('Mobile popunder');
});

/** An answer of `GET /campaigns/{id}`, with the black lists attached to it. */
function trafficShopCampaign(array $lists): array
{
    return [
        'campaign' => ['id' => 10742, 'name' => 'Tier 1', 'status' => 'active', 'type' => 'mobile_popunder', 'cost_model' => 'cpm', 'bid' => 1.25, 'created_at' => '2026-11-01 16:28:41 UTC+01:00'],
        'targeting' => [
            'domain_filters' => array_map(fn (int $id): array => ['id' => $id, 'type' => 'blacklist', 'name' => 'List '.$id], $lists),
            'countries' => [['id' => 38, 'code' => 'CA', 'name' => 'Canada'], ['id' => 226, 'code' => 'US', 'name' => 'United States']],
            'languages' => [['id' => 1, 'name' => 'English']],
        ],
    ];
}

/** An answer of `GET /analytics` by campaign and site: the rows given, of so many. */
function trafficShopReport(array $rows, int $of, float $spent, bool $raw = false): mixed
{
    $report = [
        'itemsPerPage' => 1000, 'totalResults' => $of,
        'columnHeaders' => [['name' => 'campaignId'], ['name' => 'siteId'], ['name' => 'impressions'], ['name' => 'clicks'], ['name' => 'spent']],
        'totalsForAllResults' => ['impressions' => '100', 'clicks' => '10', 'spent' => $spent], 'rows' => $rows,
    ];

    return $raw ? $report : Http::response($report);
}

/**
 * TrafficShop for the key "k": its campaigns, its black lists by ID, changed
 * as the calls change them, and each day's rows. A campaign it doesn't have
 * is refused with a 404, and number 403 as someone else's.
 *
 * @param  array<int, list<string>>  $lists
 * @param  array<int, array<string, mixed>>  $campaigns
 * @param  array<string, list<list<mixed>>>  $days
 * @param  int|null  $page  how many domains it gives a page, whatever it is asked for
 */
function trafficShop(array &$lists, array $campaigns = [], array $days = [], ?int $page = null): void
{
    Http::fake(['api.trafficshop.com/v1/advertisers/*' => function (Request $request) use (&$lists, $campaigns, $days, $page) {
        $path = str_replace('/v1/advertisers', '', (string) parse_url($request->url(), PHP_URL_PATH));

        if (! $request->hasHeader('Authorization', 'Bearer k')) {
            return Http::response(['name' => 'Unauthorized', 'message' => 'Your request was made with invalid credentials.', 'code' => 0, 'status' => 401], 401);
        }

        if ($path === '/me') {
            return Http::response(['advertiser' => ['login' => 'owner', 'status' => 'normal', 'balance' => 100]]);
        }

        if ($path === '/analytics') {
            $rows = $days[$request->data()['start-date']] ?? [];

            return trafficShopReport($rows, count($rows), array_sum(array_column($rows, 4)));
        }

        if (preg_match('#^/domain_filters/blacklist/(\d+)/domains(?:/(add|delete))?$#', $path, $asked) === 1) {
            $list = $lists[$asked[1]];

            if (isset($asked[2])) {
                $lists[$asked[1]] = array_values($asked[2] === 'add' ? array_unique([...$list, ...$request->data()['domains']]) : array_diff($list, $request->data()['domains']));

                return Http::response([$asked[2] === 'add' ? 'added' : 'removed' => count($request->data()['domains'])]);
            }

            $limit = $page ?? (int) $request->data()['limit'];
            $current = (int) $request->data()['page'];

            return Http::response(['domains' => array_slice($list, ($current - 1) * $limit, $limit), 'total' => count($list), 'current_page' => $current, 'count_pages' => (int) ceil(count($list) / $limit), 'limit' => $limit]);
        }

        $id = (int) basename($path);

        return isset($campaigns[$id])
            ? Http::response(array_replace_recursive($campaigns[$id], ['campaign' => ['id' => $id]]))
            : Http::response(['error' => $id === 403 ? 'Forbidden' : 'ObjectNotFound'], $id === 403 ? 403 : 404);
    }]);
}
