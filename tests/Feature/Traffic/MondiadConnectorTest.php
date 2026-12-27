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
use App\Services\Traffic\Connectors\MondiadConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * Mondiad answers here as its API file shows it
 * (https://docs.api.members.mondiad.com/, 1.0, read 25 December 2026): a
 * session of a minute, a report a page at a time with `meta`, campaigns bare
 * in a list, and HTTP 404 with words for a day with nothing in it.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['client_id' => 'id', 'client_secret' => 'secret']);
    $this->connector = new MondiadConnector;
});

afterEach(function () {
    // Never a bid, a budget, a campaign started or paused, nor money: what is written is a list of the zones or SubIDs a campaign blocks, and nothing beside it.
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET' && match (str_replace('https://gw.api.members.mondiad.com/api/1.0', '', $request->url())) {
        '/auth/login' => false,
        '/advertising/campaign/update' => ! in_array(array_keys($request->data()), [['id', 'zoneIdListMode', 'zoneIdList'], ['id', 'sourceTargetingMode', 'sourceTargeting']], true),
        default => true,
    });
});

it('reads a turn: each day’s campaigns, then by zone those that cost something, what the campaigns say of themselves and what they block', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::Mondiad, 'preset_key' => 'mondiad', 'link_params' => config('traffic_presets.presets.mondiad.link_params')]);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::Mondiad, 'credentials' => ['client_id' => 'id', 'client_secret' => 'secret'], 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '42', 'name' => null]);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '404']);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => 'a click made up']);
    $campaigns = [42 => ['zoneIdList' => [468], 'subIdList' => ['2466stq4pdlbd78lqusfituvko']]];
    // Campaign 7 is of the same account, sent elsewhere.
    mondiadNetwork($campaigns, ['2026-11-16' => [42 => [['zoneId' => 548, 'spent' => 1.25, 'impressions' => 2500, 'clicks' => 0], ['zoneId' => null, 'spent' => 0.5, 'impressions' => 900, 'clicks' => 3]], 7 => [['zoneId' => 1, 'spent' => 4]]]]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->block_lists_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 12:15:00')
        ->and(TrafficSpendDay::query()->orderByDesc('amount')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '2026-11-16', '548', '', '1.25000000', 0, 2500],
            // Traffic of no zone still cost the campaign its money.
            [$campaign->id, '2026-11-16', '', '', '0.50000000', 3, 900],
        ])
        ->and($campaign->fresh())->name->toBe('Tier 1 popunder')->format->toBe('Popunder')->countries->toBe(['US', 'DE'])
        ->bid_model->toBe('click')->bid_mobile->toBe('0.002000')->bid_desktop->toBe('0.002000')->daily_budget->toBe('25.00')
        ->and(TrafficBlock::query()->orderBy('level')->get()->map(fn (TrafficBlock $block): array => [$block->level, $block->ref, $block->method])->all())->toBe([
            [TrafficBlockLevel::Site, '468', TrafficBlockMethod::Panel],
            [TrafficBlockLevel::Zone, '2466stq4pdlbd78lqusfituvko', TrafficBlockMethod::Panel],
        ]);
});

it('signs in for a session, again once it is about to end, and says a key it won’t take is refused', function (int $status) {
    $campaigns = [];
    mondiadNetwork($campaigns);

    expect($this->connector->verify($this->session))->label->toBe('email@example.com')->currency->toBe('USD');
    $this->travel(44)->seconds();
    $this->connector->verify($this->session);
    $signIns = fn (): int => Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/auth/login') && $request->data() === ['clientId' => 'id', 'clientSecret' => 'secret'])->count();
    expect($signIns())->toBe(1);
    $this->travel(2)->seconds();
    $this->connector->verify($this->session);
    expect($signIns())->toBe(2);

    Http::swap(new Factory);
    Http::fake(['*/auth/login' => Http::response(['message' => 'Some parameters are not valid', 'status' => (string) $status], $status)]);

    expect(fn () => $this->connector->verify(new ConnectorSession(['client_id' => 'id', 'client_secret' => 'secret'])))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::Auth));
})->with(['refused' => [401], 'of a wrong form' => [400]]);

it('reads every page of a report, by the size the network gives a page, and says when the zones don’t add up to the day', function (float $cost, bool $complete) {
    $asked = [];
    Http::fake([
        '*/auth/login' => mondiadSession(),
        '*breakdown=CAMPAIGN*' => Http::response(mondiadPage([mondiadRow(['campaignId' => 42, 'campaignName' => 'Pop', 'spent' => $cost])], 1)),
        '*breakdown=ZONE_ID*' => function (Request $request) use (&$asked) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $asked[] = $query['page'];
            $all = array_map(fn (int $zone): array => mondiadRow(['zoneId' => $zone, 'spent' => 0.1]), range(1, 5));

            return Http::response(mondiadPage(array_slice($all, (int) $query['page'] * 2, 2), 5));
        },
    ]);

    $report = $this->connector->spendForDay($this->session, '2026-11-16', ['42']);

    expect($asked)->toBe(['0', '1', '2'])
        ->and(array_column($report->rows, 'site'))->toBe([...['1', '2', '3', '4', '5'], ...($complete ? [] : [''])])
        ->and($report->complete)->toBe($complete);
})->with(['whole' => [0.5, true], 'a zone short' => [0.6, false]]);

it('takes the network’s own words for a day with no spend, and nothing else', function (mixed $answer, int $status, ?TrafficConnectorFailure $failure) {
    Http::fake(['*/auth/login' => mondiadSession(), '*' => Http::response($answer, $status)]);
    $day = fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['42']);

    $failure === null
        ? expect($day())->complete->toBeTrue()->rows->toBe([])
        : expect($day)->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
})->with([
    'its words' => [['message' => 'No results found for the requested parameters', 'status' => '404'], 404, null],
    'an address that isn’t there' => [['message' => 'no Route matched with those values'], 404, TrafficConnectorFailure::UnexpectedResponse],
    'no rows' => [['meta' => ['totalRows' => 1, 'totalPages' => 1], 'status' => '200'], 200, TrafficConnectorFailure::UnexpectedResponse],
    'no count of rows' => [['data' => [], 'status' => '200'], 200, TrafficConnectorFailure::UnexpectedResponse],
    'rows missing' => [['data' => [], 'meta' => ['totalRows' => 3, 'totalPages' => 1]], 200, TrafficConnectorFailure::UnexpectedResponse],
    'no campaign' => [['data' => [['spent' => 1.25]], 'meta' => ['totalRows' => 1, 'totalPages' => 1]], 200, TrafficConnectorFailure::UnexpectedResponse],
    'no cost' => [['data' => [['campaignId' => 42]], 'meta' => ['totalRows' => 1, 'totalPages' => 1]], 200, TrafficConnectorFailure::UnexpectedResponse],
    // The campaign costs something, and its rows by zone name none.
    'no zone' => [['data' => [['campaignId' => 42, 'spent' => 1.25, 'clicks' => 0, 'impressions' => 1]], 'meta' => ['totalRows' => 1, 'totalPages' => 1]], 200, TrafficConnectorFailure::UnexpectedResponse],
]);

it('reads of a campaign what it says of itself, leaving out one the account doesn’t have', function (array $says, array $expected) {
    $campaigns = [42 => $says];
    mondiadNetwork($campaigns);

    expect(array_map(fn ($campaign): array => [$campaign->id, $campaign->format, $campaign->countries, $campaign->bidModel, $campaign->bidMobile, $campaign->dailyBudget], $this->connector->campaigns($this->session, ['404', 'a click made up', '42'])))->toBe([['42', ...$expected]])
        ->and($this->connector->campaigns($this->session, ['404']))->toBe([]);
})->with([
    'a click’s price, everywhere, no limit' => [['adType' => ['IN_PAGE_PUSH'], 'bidType' => 'CPC', 'bid' => 0.1234, 'countryTargeting' => ['ALL'], 'dailyBudget' => null], ['In-page push', [], 'click', '0.123400', '0.00']],
    'a thousand impressions’ price' => [['adType' => ['BANNER'], 'bidType' => 'CPM', 'bid' => 0.4], ['Banner', ['US', 'DE'], 'cpm', '0.400000', '25.00']],
    'a conversion’s target, everywhere but some countries' => [['adType' => ['NATIVE'], 'bidType' => 'CPA', 'bid' => 5, 'countryTargetingMode' => 'BLACK_LIST'], ['Native', null, null, null, '25.00']],
]);

it('blocks zones and SubIDs by sending that list whole, the campaign’s other list left alone', function () {
    $campaigns = [42 => ['zoneIdList' => [468, 548], 'subIdList' => null]];
    mondiadNetwork($campaigns);

    // 548 is on the list already and 99 isn't: the list is sent once, without the site that is no zone of the network.
    expect($this->connector->applyBlockDelta($this->session, '42', TrafficBlockLevel::Site, ['548', '36', 'cats.example.com', '99999999999'], ['468', '99']))->applied->toBeFalse()->httpStatus->toBe(200)->listed->toBe(['548', '36'])
        ->and($this->connector->applyBlockDelta($this->session, '42', TrafficBlockLevel::Zone, ['3iogs223ii7huv1rpq7tqndaqg'], []))->applied->toBeTrue()->listed->toBe(['3iogs223ii7huv1rpq7tqndaqg'])
        ->and($this->connector->applyBlockDelta($this->session, '42', TrafficBlockLevel::Zone, [], ['3iogs223ii7huv1rpq7tqndaqg']))->applied->toBeTrue()->listed->toBe([])
        ->and($this->connector->applyBlockDelta($this->session, '42', TrafficBlockLevel::Site, ['36'], ['468']))->applied->toBeTrue()->httpStatus->toBeNull()
        ->and(sentToMondiad())->toBe([
            ['id' => 42, 'zoneIdListMode' => 'blacklist', 'zoneIdList' => [548, 36]],
            ['id' => 42, 'sourceTargetingMode' => 'blacklist', 'sourceTargeting' => ['3iogs223ii7huv1rpq7tqndaqg']],
            ['id' => 42, 'sourceTargetingMode' => 'blacklist', 'sourceTargeting' => []],
        ]);
});

it('leaves alone a campaign that lists the zones to allow, and one whose list it can’t read', function (array $says, array $without, TrafficConnectorFailure $failure) {
    $campaigns = [42 => $says];
    mondiadNetwork($campaigns, without: $without);

    expect(fn () => $this->connector->applyBlockDelta($this->session, '42', TrafficBlockLevel::Site, ['36'], []))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure))
        ->and(sentToMondiad())->toBe([]);

    $read = $this->connector->blockLists($this->session, ['42', '404', 'a click made up'], TrafficBlockLevel::Site);

    expect($read->lists)->toBe([])
        ->and($read->failure?->campaignId)->toBe($failure === TrafficConnectorFailure::Unsupported ? null : '42');
})->with([
    'zones to allow' => [['zoneIdListMode' => 'whitelist', 'zoneIdList' => [36]], [], TrafficConnectorFailure::Unsupported],
    'neither said' => [['zoneIdList' => [36]], ['zoneIdListMode'], TrafficConnectorFailure::UnexpectedResponse],
    'no list' => [[], ['zoneIdList'], TrafficConnectorFailure::UnexpectedResponse],
    'a zone that is no number' => [['zoneIdList' => ['cats.example.com']], [], TrafficConnectorFailure::UnexpectedResponse],
]);

function mondiadSession(): mixed
{
    return Http::response(['data' => ['token' => 'eyJhbGciOiJIUzUxMiJ9', 'refreshToken' => 'ddcbad8d', 'expired' => '2026-11-17T12:01:00Z', 'durationSeconds' => 60, 'scheme' => 'Bearer'], 'message' => 'Ok', 'status' => '200']);
}

/** A row of `GET /report/advertising/campaign`, over the file's own example. */
function mondiadRow(array $says): array
{
    return [...['impressions' => 10, 'clicks' => 1, 'ecpm' => 0.032, 'ctr' => 2.344, 'averageCpc' => 0.1234, 'spent' => 0, 'conversions' => 0, 'revenue' => 0, 'conversionCost' => 0, 'conversionRate' => 0], ...$says];
}

/** @param  list<array<string, mixed>>  $rows */
function mondiadPage(array $rows, int $total): array
{
    return ['meta' => ['totalRows' => $total, 'totalPages' => 1, 'extra' => []], 'data' => $rows, 'message' => 'Ok', 'status' => '200'];
}

/** @return list<array<string, mixed>> the changes of campaigns sent, in their order */
function sentToMondiad(): array
{
    return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/advertising/campaign/update'))->map(fn (array $pair): array => $pair[0]->data())->values()->all();
}

/**
 * Mondiad with the campaigns given, by ID, each saying what a test names over
 * the file's, changed as the calls change them.
 *
 * @param  array<int, array<string, mixed>>  $campaigns
 * @param  array<string, array<int, list<array<string, mixed>>>>  $days  what each day's campaigns spent, by zone
 * @param  list<string>  $without  what its answer about a campaign leaves out
 */
function mondiadNetwork(array &$campaigns, array $days = [], array $without = []): void
{
    Http::fake(['gw.api.members.mondiad.com/api/1.0/*' => function (Request $request) use (&$campaigns, $days, $without) {
        $path = str_replace('/api/1.0', '', (string) parse_url($request->url(), PHP_URL_PATH));
        $address = (string) parse_url($request->url(), PHP_URL_QUERY);
        $none = Http::response(['message' => 'No results found for the requested parameters', 'status' => '404'], 404);

        if ($path === '/auth/login') {
            return mondiadSession();
        }

        if (! $request->hasHeader('Authorization', 'Bearer eyJhbGciOiJIUzUxMiJ9')) {
            return Http::response(['status' => '401', 'message' => 'Unauthorized'], 401);
        }

        if ($path === '/account') {
            return Http::response(['account' => ['accountId' => 42, 'email' => 'email@example.com', 'accountBalance' => 480.36], 'message' => 'Ok', 'status' => '200']);
        }

        if ($path === '/report/advertising/campaign') {
            parse_str($address, $query);
            $day = $query['startDate'] === $query['endDate'] ? $days[$query['startDate']] ?? [] : [];
            $rows = $query['breakdown'] === 'CAMPAIGN'
                ? array_map(fn (int $id): array => mondiadRow(['campaignId' => $id, 'campaignName' => 'Campaign '.$id, 'spent' => array_sum(array_column($day[$id], 'spent'))]), array_keys($day))
                : array_map(mondiadRow(...), $day[(int) $query['campaignId']] ?? []);

            return $rows === [] ? $none : Http::response(mondiadPage($rows, count($rows)));
        }

        if ($path === '/advertising/campaign/update') {
            $sent = $request->data();
            $campaigns[$sent['id']] = [...$campaigns[$sent['id']], ...isset($sent['zoneIdList']) ? ['zoneIdList' => $sent['zoneIdList']] : ['subIdList' => $sent['sourceTargeting']]];

            return Http::response(['id' => $sent['id']]);
        }

        // ids=42&ids=43, as the API asks for them.
        $asked = array_map(fn (string $id): int => (int) str_replace('ids=', '', $id), explode('&', $address));
        $found = array_map(fn (int $id): array => array_diff_key([
            'id' => $id, 'name' => 'Tier 1 popunder', 'status' => 'Running', 'adType' => ['POP'], 'bidType' => 'CPM', 'bid' => 0.002, 'budget' => null, 'dailyBudget' => 25.0,
            'countryTargetingMode' => 'WHITE_LIST', 'countryTargeting' => ['US', 'DE'], 'deviceTargetingMode' => 'WHITE_LIST', 'deviceTargeting' => [0],
            'zoneIdListMode' => 'blacklist', 'zoneIdList' => null, 'subIdListMode' => 'blacklist', 'subIdList' => null, ...$campaigns[$id],
        ], array_flip($without)), array_values(array_intersect($asked, array_keys($campaigns))));

        return $found === [] ? $none : Http::response($found);
    }]);
}
