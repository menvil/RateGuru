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
use App\Services\Traffic\Connectors\AdKernelConnector;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorRegistry;
use App\Services\Traffic\Connectors\ConnectorSession;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * AdKernel answers here as its help says it does, at Yeesshh's panel
 * (https://login.yeesshh.com/advertiser/api/help, saved 26 December 2026) and
 * at EZmob's (printed 21 July 2025): what is asked for under `response`, a
 * refusal in `status`, a campaign's lists as text with a feed or a feed's
 * SubID on a line. A report comes as Yeesshh's own server gave an empty one,
 * its rows under `list` and their total beside it; what a row says is as a
 * client of version 6 reads it.
 */

beforeEach(function () {
    // 14:00 in the Pacific time both networks are asked by.
    $this->travelTo(CarbonImmutable::parse('2026-11-17 22:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['user_token' => 'ut-1']);
});

afterEach(function () {
    // Never a bid, a budget, a campaign made, started or paused, nor money: what is written is a campaign's own name beside its lists of feeds.
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET'
        && ($request->method() !== 'PUT' || preg_match('#/advertiser/api/Campaign/\d+\?#', $request->url()) !== 1 || array_diff(array_keys($request->data()), ['name', 'feed_block_list', 'feedlist_mode', 'feedlist']) !== []));
});

it('reads a turn: a day by campaign, feed and SubID in one report, what the campaigns say of themselves and what they block', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::Yeesshh, 'preset_key' => 'yeesshh', 'reporting_timezone' => 'America/Los_Angeles', 'link_params' => config('traffic_presets.presets.yeesshh.link_params')]);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::Yeesshh, 'credentials' => ['user_token' => 'ut-1'], 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null]);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '404']);
    $lists = adKernelLists("2022\n1011.bad\n.anywhere");
    adKernelNetwork($lists, rows: ['2026-11-16' => [
        adKernelRow(555, 1011, 'abc', 1.25, 2500),
        adKernelRow(555, 1011, '<blank>', 0.0005, 3),
        // Of the same account, sent elsewhere.
        adKernelRow(7, 1011, 'abc', 4, 10),
    ]]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->block_lists_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->and(TrafficSpendDay::query()->orderByDesc('amount')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '2026-11-16', '1011', '1011.abc', '1.25000000', 2500, 0],
            [$campaign->id, '2026-11-16', '1011', '', '0.00050000', 3, 0],
        ])
        ->and($campaign->fresh())->name->toBe('Tier 1 pops')->daily_budget->toBe('50.00')
        ->and(TrafficBlock::query()->orderBy('ref')->get()->map(fn (TrafficBlock $block): array => [$block->level, $block->ref, $block->method])->all())->toBe([
            [TrafficBlockLevel::Zone, '1011.bad', TrafficBlockMethod::Panel],
            [TrafficBlockLevel::Site, '2022', TrafficBlockMethod::Panel],
        ])
        // The campaigns are listed once a turn.
        ->and(Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/api/Campaign?')))->toHaveCount(1);
});

it('asks each network at its own panel, by the version its help is written for, for days of one time zone', function (TrafficConnector $network, string $panel, string $version) {
    $lists = adKernelLists();
    adKernelNetwork($lists);

    expect(adKernel($network)->verify($this->session))->label->toBe('Jane Doe')->currency->toBe('USD')
        ->and(adKernel($network)->spendForDay($this->session, '2026-11-16', ['555']))->complete->toBeTrue()->rows->toBe([]);

    Http::assertSentCount(2);
    Http::assertNotSent(fn (Request $request): bool => ! str_starts_with($request->url(), $panel.'/api/') || adKernelQuery($request)['version'] !== $version || adKernelQuery($request)['userToken'] !== 'ut-1');
    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), $panel.'/api/AdvertiserReports/campaign,feed,pubsubid?')
        && adKernelQuery($request)['filters'] === 'date:2026-11-16_2026-11-16;time_zone:America/Los_Angeles' && adKernelQuery($request)['range'] === '0-20000');
})->with([
    'Yeesshh' => [TrafficConnector::Yeesshh, 'https://login.yeesshh.com/advertiser', '6'],
    'EZmob' => [TrafficConnector::EZmob, 'https://adk.ezmob.com/advertiser', '4'],
]);

it('reads why it was refused from the answer, whatever it is sent with', function (string $said, int $status, TrafficConnectorFailure $failure) {
    Http::fake(['*' => Http::response(['status' => 'Error', 'message' => $said], $status)]);

    expect(fn () => adKernel()->verify($this->session))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
})->with([
    'the token' => ['Invalid token', 200, TrafficConnectorFailure::Auth],
    'a zone it doesn’t know' => ["Invalid time_zone 'Mars'", 400, TrafficConnectorFailure::Rejected],
    'a filter it doesn’t know' => ["Unknown filter 'planet'", 400, TrafficConnectorFailure::Rejected],
]);

it('refuses a report of another shape, and leaves open a day whose rows don’t add up to its total', function (Closure $spoil, bool $refused = true) {
    Http::fake(['*' => Http::response($spoil(json_decode((string) json_encode(adKernelReport([adKernelRow(555, 1011, 'abc', 1.25, 2500)])), true)))]);
    $day = fn () => adKernel()->spendForDay($this->session, '2026-11-16', ['555']);

    $refused
        ? expect($day)->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse))
        : expect($day())->complete->toBeFalse()->rows->toHaveCount(1);
})->with([
    'a row short' => [fn (array $report): array => array_replace_recursive($report, ['response' => ['total' => ['adv_cost' => 2]]]), false],
    'rows on their own, as an older version gives them' => [fn (array $report): array => ['status' => 'OK', 'response' => ['list' => $report['response']['list']['rows']]]],
    'no total' => [fn (array $report): array => ['status' => 'OK', 'response' => ['list' => $report['response']['list']]]],
    'neither rows nor a total' => [fn (array $report): array => ['status' => 'OK', 'response' => ['list' => ['total' => 0, 'rows' => []]]]],
    'no word of how it went' => [fn (array $report): array => ['response' => $report['response']]],
    'no campaign' => [fn (array $report): array => array_replace_recursive($report, ['response' => ['list' => ['rows' => ['r0' => ['campaign_id' => null]]]]])],
    'no feed' => [fn (array $report): array => array_replace_recursive($report, ['response' => ['list' => ['rows' => ['r0' => ['feed_id' => null]]]]])],
    'no SubID' => [fn (array $report): array => ['status' => 'OK', 'response' => ['list' => ['rows' => ['r0' => array_diff_key($report['response']['list']['rows']['r0'], ['pubsubid' => true])]], 'total' => ['adv_cost' => 1.25]]]],
    'no cost' => [fn (array $report): array => array_replace_recursive($report, ['response' => ['list' => ['rows' => ['r0' => ['adv_cost' => null]]]]])],
]);

it('reads of the campaigns the account has, in pages of 200, their names and budgets', function () {
    $lists = adKernelLists();
    adKernelNetwork($lists, others: 201);

    expect(array_map(fn ($campaign): array => [$campaign->id, $campaign->name, $campaign->dailyBudget], adKernel()->campaigns($this->session, ['404', 'a click made up', '555', '1200'])))->toBe([['1200', 'Another 1200', '0.00'], ['555', 'Tier 1 pops', '50.00']])
        ->and(Http::recorded()->map(fn (array $pair): string => adKernelQuery($pair[0])['range'])->all())->toBe(['0-200', '200-200']);
});

it('blocks on the campaign’s blocklist, and takes off the older list only what is on it alone', function () {
    $lists = adKernelLists("2022\n1011.bad\n.anywhere", mode: 'BLOCK', feedList: "1011.bad\n1011.old\n3033");
    adKernelNetwork($lists);
    $apply = fn (TrafficBlockLevel $level, array $add, array $remove) => adKernel()->applyBlockDelta($this->session, '555', $level, $add, $remove);

    expect($apply(TrafficBlockLevel::Zone, ['1011.new', '1011.bad', '1011.', 'a b', '2022'], ['1011.old']))->applied->toBeFalse()->httpStatus->toBe(200)->listed->toBe(['1011.bad', '1011.new'])
        ->and(sentToAdKernel())->toBe([['name' => 'Tier 1 pops', 'feed_block_list' => "2022\n1011.bad\n.anywhere\n1011.new", 'feedlist_mode' => 'BLOCK', 'feedlist' => "1011.bad\n3033"]])
        ->and($apply(TrafficBlockLevel::Site, ['4044'], ['2022', '3033', '5055']))->applied->toBeTrue()->listed->toBe(['4044'])
        // Of a line both have, the blocklist's goes first: they may be one list.
        ->and($apply(TrafficBlockLevel::Zone, [], ['1011.bad']))->applied->toBeFalse()->listed->toBe(['1011.new', '1011.bad'])
        ->and($apply(TrafficBlockLevel::Zone, [], ['1011.bad', '1011.new']))->applied->toBeTrue()->listed->toBe([])
        ->and(array_slice(sentToAdKernel(), 1))->toBe([
            ['name' => 'Tier 1 pops', 'feed_block_list' => "1011.bad\n.anywhere\n1011.new\n4044", 'feedlist_mode' => 'BLOCK', 'feedlist' => '1011.bad'],
            ['name' => 'Tier 1 pops', 'feed_block_list' => ".anywhere\n1011.new\n4044"],
            ['name' => 'Tier 1 pops', 'feed_block_list' => ".anywhere\n4044", 'feedlist_mode' => null, 'feedlist' => null],
        ]);
});

it('blocks on the one list of a campaign that has no other, giving it a mode with its first line and taking it off with the last', function () {
    $lists = ['feedlist_mode' => null, 'feedlist' => null];
    adKernelNetwork($lists);
    $apply = fn (array $add, array $remove) => adKernel(TrafficConnector::EZmob)->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, $add, $remove);

    expect($apply(['1011.abc'], []))->applied->toBeTrue()->listed->toBe(['1011.abc'])
        ->and($apply([], ['1011.abc']))->applied->toBeTrue()->listed->toBe([])
        // Nothing to change, nothing sent: nor for a place that is no feed's SubID.
        ->and($apply([], ['1011.abc']))->applied->toBeTrue()->httpStatus->toBeNull()
        ->and($apply(['1011.', 'a click made up'], []))->applied->toBeFalse()->httpStatus->toBeNull()
        ->and(sentToAdKernel())->toBe([
            ['name' => 'Tier 1 pops', 'feedlist_mode' => 'BLACKLIST', 'feedlist' => '1011.abc'],
            ['name' => 'Tier 1 pops', 'feedlist_mode' => null, 'feedlist' => null],
        ]);
});

it('leaves alone a campaign with a list of feeds to allow, and one whose lists it can’t read', function (array $lists, TrafficConnectorFailure $failure) {
    adKernelNetwork($lists);

    expect(fn () => adKernel()->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['1011'], []))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure))
        ->and(sentToAdKernel())->toBe([]);

    $read = adKernel()->blockLists($this->session, ['555', '404', 'a click made up'], TrafficBlockLevel::Site);

    expect($read->lists)->toBe([])
        ->and($read->failure?->campaignId)->toBe($failure === TrafficConnectorFailure::Unsupported ? null : '555');
})->with([
    'an allowlist beside the blocklist' => [fn (): array => adKernelLists('2022', allow: '1011'), TrafficConnectorFailure::Unsupported],
    'a list to allow, in the newer help’s word' => [fn (): array => adKernelLists(mode: 'ALLOW', feedList: '1011'), TrafficConnectorFailure::Unsupported],
    'a list to allow, in the older’s' => [['feedlist_mode' => 'WHITELIST', 'feedlist' => '1011'], TrafficConnectorFailure::Unsupported],
    'a mode in another word' => [['feedlist_mode' => 'EXCLUDE', 'feedlist' => '1011'], TrafficConnectorFailure::UnexpectedResponse],
    'no lists' => [[], TrafficConnectorFailure::UnexpectedResponse],
    'a blocklist without the allowlist beside it' => [fn (): array => array_diff_key(adKernelLists('2022'), ['feed_allow_list' => true]), TrafficConnectorFailure::UnexpectedResponse],
    'a list that is no text' => [['feedlist_mode' => 'BLACKLIST', 'feedlist' => ['1011']], TrafficConnectorFailure::UnexpectedResponse],
]);

/** The connector of a network of AdKernel's, as the registry gives it for a turn. */
function adKernel(TrafficConnector $network = TrafficConnector::Yeesshh): AdKernelConnector
{
    return app(ConnectorRegistry::class)->connector($network);
}

/** @return array<string, string> */
function adKernelQuery(Request $request): array
{
    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

    return $query;
}

/** A row of the report by campaign, feed and SubID. */
function adKernelRow(int $campaign, int $feed, ?string $subId, float $cost, int $clicks): array
{
    return ['campaign' => "Campaign {$campaign}", 'campaign_id' => $campaign, 'feed' => "Feed {$feed}", 'feed_id' => $feed, 'pubsubid' => $subId, 'adv_impressions' => 0, 'adv_clicks' => $clicks, 'adv_cost' => $cost];
}

/** @param  list<array<string, mixed>>  $rows */
function adKernelReport(array $rows): array
{
    return ['status' => 'OK', 'response' => [
        'list' => ['total' => count($rows), 'rows' => (object) collect($rows)->mapWithKeys(fn (array $row, int $index): array => ["r{$index}" => $row])->all()],
        'total' => ['adv_impressions' => 0, 'adv_clicks' => array_sum(array_column($rows, 'adv_clicks')), 'adv_cost' => array_sum(array_column($rows, 'adv_cost'))],
    ]];
}

/**
 * The lists of feeds of a campaign by the newer help, a new one's as Yeesshh gives them.
 *
 * @return array<string, string|null>
 */
function adKernelLists(string $block = '', string $allow = '', ?string $mode = null, ?string $feedList = null): array
{
    return ['feedlist_mode' => $mode, 'feedlist' => $feedList, 'feed_block_list' => $block, 'feed_allow_list' => $allow];
}

/** @return list<array<string, mixed>> the changes sent, in their order */
function sentToAdKernel(): array
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'PUT')->map(fn (array $pair): array => $pair[0]->data())->values()->all();
}

/**
 * A panel of AdKernel's with campaign 555, its lists changed as the calls
 * change them, and as many others as given, from 1000 on.
 *
 * @param  array<string, mixed>  $lists
 * @param  array<string, list<array<string, mixed>>>  $rows  a day's report
 */
function adKernelNetwork(array &$lists, array $rows = [], int $others = 0): void
{
    Http::fake(['*' => function (Request $request) use (&$lists, $rows, $others) {
        $resource = (string) preg_replace('#^.*/advertiser/api/#', '', (string) parse_url($request->url(), PHP_URL_PATH));
        $query = adKernelQuery($request);
        $answer = fn (array $response) => Http::response(['status' => 'OK', 'response' => $response]);
        $campaign = ['id' => 555, 'name' => 'Tier 1 pops', 'pricing_model' => 'CPC', 'type' => 'CPV', 'is_active' => true, 'budget_daily' => 50.0];

        if ($resource === 'Account') {
            return $answer(['total' => 1, 'rows' => ['31' => ['id' => 31, 'name' => 'Jane Doe', 'balance' => 12.5]]]);
        }

        if (str_starts_with($resource, 'AdvertiserReports/')) {
            return Http::response(adKernelReport($rows[substr($query['filters'], 5, 10)] ?? []));
        }

        if ($resource === 'Campaign') {
            [$start, $length] = array_map(intval(...), explode('-', $query['range']));
            $all = [...array_map(fn (int $n): array => ['id' => 1000 + $n, 'name' => 'Another '.(1000 + $n), 'budget_daily' => null], $others === 0 ? [] : range(0, $others - 1)), array_intersect_key($campaign, array_flip(explode(',', $query['columns'])))];

            return $answer(['total' => count($all), 'rows' => (object) array_column(array_slice($all, $start, $length), null, 'id')]);
        }

        if ($resource !== 'Campaign/555') {
            return Http::response(['status' => 'Error', 'message' => 'Not found']);
        }

        if ($request->method() === 'PUT') {
            $lists = [...$lists, ...array_diff_key($request->data(), ['name' => true])];

            return $answer(['updated' => [555]]);
        }

        return $answer(['total' => 1, 'rows' => ['555' => [...$campaign, ...$lists]]]);
    }]);
}
