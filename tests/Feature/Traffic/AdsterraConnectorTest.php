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
use App\Services\Traffic\Connectors\AdsterraConnector;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorSession;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * Adsterra answers here as its API file shows it
 * (https://docs.adsterratools.com/docs/public/v3/partners-api.yml, 3.0.0,
 * read 25 December 2026): a report's rows under `items`, a blacklist under
 * `placement_ids`, or `[]` for a campaign without one.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['api_token' => 't']);
    $this->connector = new AdsterraConnector;
});

afterEach(function () {
    // Never a bid, a budget, a campaign started or paused, nor money: what is written is the placements a campaign blocks, and nothing beside them.
    Http::assertNotSent(fn (Request $request): bool => ! $request->hasHeader('X-API-Key', 't') || ($request->method() !== 'GET' && ($request->method() !== 'POST'
        || preg_match('#/linking/blacklist(/delete)?\.json$#', $request->url()) !== 1 || array_keys($request->data()) !== ['campaign_ids', 'placement_ids'])));
});

it('reads a turn: a day by campaign and placement in one report, what the campaigns say of themselves and what they block', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::Adsterra, 'preset_key' => 'adsterra', 'link_params' => config('traffic_presets.presets.adsterra.link_params')]);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::Adsterra, 'credentials' => ['api_token' => 't'], 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null]);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => 'a click made up']);
    $blacklists = [555 => [9155590]];
    adsterraNetwork($blacklists, rows: ['2026-11-16' => [
        adsterraRow('2026-11-16', 555, 68294924, 1.25, 40, 2500),
        adsterraRow('2026-11-16', 555, 'jIEehYsLHgLlIpDHshzwQNfMqyXJAspO', 0.5, 0, 900),
        // Of the same account, sent elsewhere.
        adsterraRow('2026-11-16', 999, 68294924, 4, 1, 1),
    ]]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->block_lists_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->and(TrafficSpendDay::query()->orderByDesc('amount')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '2026-11-16', '', '68294924', '1.25000000', 40, 2500],
            [$campaign->id, '2026-11-16', '', 'jIEehYsLHgLlIpDHshzwQNfMqyXJAspO', '0.50000000', 0, 900],
        ])
        ->and($campaign->fresh())->name->toBe('Tier 1 popunder')->format->toBe('Popunder')->countries->toBe(['US', 'GB'])
        ->bid_model->toBe('cpm')->bid_mobile->toBe('0.350000')->bid_desktop->toBe('0.350000')->daily_budget->toBe('50.00')
        ->and(TrafficBlock::query()->sole())->level->toBe(TrafficBlockLevel::Zone)->ref->toBe('9155590')->method->toBe(TrafficBlockMethod::Panel);
});

it('says a day isn’t whole while a row is missing or its statistics weren’t brought up to date after it', function (array $says, bool $complete) {
    Http::fake(['*' => Http::response([...adsterraReport([adsterraRow('2026-11-16', 555, 68294924, 1.25, 40, 2500)]), ...$says])]);

    expect($this->connector->spendForDay($this->session, '2026-11-16', ['555']))->complete->toBe($complete)->rows->toHaveCount(1);
})->with([
    'whole' => [[], true],
    'a row missing' => [['itemCount' => 2], false],
    'read before the day was over' => [['dbLastUpdateTime' => '2026-11-16 23:45:17'], false],
]);

it('takes no rows for a day with no spend, and asks nothing with no campaign to ask about', function () {
    Http::fake(['*' => Http::response(adsterraReport([]))]);

    expect($this->connector->spendForDay($this->session, '2026-11-16', ['555']))->complete->toBeTrue()->rows->toBe([])
        ->and($this->connector->spendForDay($this->session, '2026-11-16', ['a click made up']))->rows->toBe([]);
    Http::assertSentCount(1);
});

it('refuses a report of another shape, never taking it for a day with no spend', function (array $spoiled, array $row = []) {
    $of = array_filter([...adsterraRow('2026-11-16', 555, 68294924, 1.25, 40, 2500), ...$row], fn (mixed $value): bool => $value !== null);
    Http::fake(['*' => Http::response([...adsterraReport([$of]), ...$spoiled])]);

    expect(fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['555']))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
})->with([
    'no rows' => [['items' => null]],
    'no count of them' => [['itemCount' => null]],
    'a count of rows that aren’t there' => [['items' => [], 'itemCount' => 2]],
    'days of another zone' => [['timezone' => 'GMT+03:00']],
    'another day' => [[], ['date' => '2026-11-15']],
    'no campaign' => [[], ['campaign' => null]],
    'no placement' => [[], ['placement' => null]],
    'no cost' => [[], ['spent' => null]],
]);

it('opens an account by its balance, and says a refused token is refused', function () {
    Http::fake(['*/balance.json' => Http::sequence([Http::response(['item' => '1999.97']), Http::response(['message' => 'Invalid token provided'], 403), Http::response(['items' => []])])]);

    expect($this->connector->verify($this->session))->currency->toBe('USD')
        ->and(fn () => $this->connector->verify($this->session))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::Auth))
        ->and(fn () => $this->connector->verify($this->session))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
});

it('reads of a campaign what it says of itself, leaving out one the account doesn’t have', function (array $says, array $expected) {
    $blacklists = [];
    adsterraNetwork($blacklists, campaign: $says);

    expect(array_map(fn ($campaign): array => [$campaign->id, $campaign->format, $campaign->countries, $campaign->bidModel, $campaign->bidMobile, $campaign->dailyBudget], $this->connector->campaigns($this->session, ['404', '555'])))->toBe([['555', ...$expected]]);
})->with([
    'a price a click for every country' => [['format' => 'nv', 'pricing_type' => 'CPC', 'pricing_settings' => [['price' => 0.39, 'country_code' => 'GLOBAL']]], ['Native banner', [], 'click', '0.390000', '50.00']],
    'other prices for other countries, no limit' => [['pricing_settings' => [['price' => 0.35, 'country_code' => 'US'], ['price' => 0.49, 'country_code' => 'DE']], 'daily_budget_limit' => 0], ['Popunder', ['US', 'DE'], null, null, '0.00']],
    'a price a conversion, a code it doesn’t explain' => [['format' => 'xx', 'pricing_type' => 'CPA', 'pricing_settings' => [['price' => 5, 'country_code' => 'US']]], ['xx', ['US'], null, null, '50.00']],
    'a price without its country' => [['pricing_settings' => [['price' => 0.35, 'country_code' => 'US'], ['price' => 0.35]]], ['Popunder', null, 'cpm', '0.350000', '50.00']],
]);

it('blocks placements and takes them off, those of each kind apart, and sends none that is no placement', function () {
    $blacklists = [555 => [7393002, 78392942]];
    adsterraNetwork($blacklists);
    $resold = '25d55ad283aa400af464c76d713c07ad';

    $result = $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['78392942', '94525424', '16120703', $resold, '1', '2147483647', 'cats.example.com'], ['7393002', '11111']);

    // 78392942 is on it already and 11111 isn't: neither is sent. The resold one the campaign refuses, and the others go all the same.
    expect($result)->applied->toBeFalse()->listed->toBe(['78392942', '94525424', '16120703'])
        ->and(sentToAdsterra())->toBe([
            ['/linking/blacklist/delete.json', ['campaign_ids' => [555], 'placement_ids' => [7393002]]],
            ['/linking/blacklist.json', ['campaign_ids' => [555], 'placement_ids' => [94525424, 16120703]]],
            ['/linking/blacklist.json', ['campaign_ids' => [555], 'placement_ids' => [$resold]]],
        ])
        ->and($this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['94525424'], ['7393002']))->applied->toBeTrue()->httpStatus->toBeNull();
});

it('blocks on a campaign with nothing blocked, whichever way it says so', function (mixed $none) {
    $blacklists = [555 => $none];
    adsterraNetwork($blacklists);

    expect($this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['7393002'], []))->applied->toBeTrue()->httpStatus->toBe(200)->listed->toBe(['7393002']);
})->with(['an empty list' => [[]], 'null, on resold traffic' => [null]]);

it('leaves alone a campaign with a whitelist, and one whose list it can’t read', function (array $lists, TrafficConnectorFailure $failure) {
    $blacklists = [555 => [7393002], 556 => []];
    adsterraNetwork($blacklists, answers: $lists);

    expect(fn () => $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['94525424'], []))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure))
        ->and(sentToAdsterra())->toBe([]);

    $read = $this->connector->blockLists($this->session, ['555', '404', 'a click made up', '556'], TrafficBlockLevel::Zone);

    expect($read->lists)->toBe([556 => []])
        ->and($read->failure?->campaignId)->toBe($failure === TrafficConnectorFailure::Unsupported ? null : '555');
})->with([
    'placements to allow' => [['555/linking/whitelist' => ['placement_ids' => [1, 2]]], TrafficConnectorFailure::Unsupported],
    'an answer without its list' => [['555/linking/blacklist' => ['items' => [7393002]]], TrafficConnectorFailure::UnexpectedResponse],
    'a placement that says nothing' => [['555/linking/blacklist' => ['placement_ids' => [7393002, null]]], TrafficConnectorFailure::UnexpectedResponse],
]);

/** A row of `GET /stats.json` by date, campaign and placement. */
function adsterraRow(string $day, int $campaign, int|string $placement, float $spent, int $clicks, int $impressions): array
{
    return ['date' => $day, 'campaign' => $campaign, 'placement' => $placement, 'impressions' => $impressions, 'conversions' => 0, 'clicks' => $clicks, 'ctr' => 0.643, 'cpm' => 0.867, 'spent' => $spent, 'i2c' => 0];
}

/** @param  list<array<string, mixed>>  $rows */
function adsterraReport(array $rows): array
{
    return ['items' => $rows, 'itemCount' => count($rows), 'dbLastUpdateTime' => '2026-11-17 11:45:17', 'dbDateTime' => '2026-11-17 12:00:00', 'timezone' => 'GMT+00:00'];
}

/** @return list<array{0: string, 1: array<string, mixed>}> the changes of blacklists sent, in their order */
function sentToAdsterra(): array
{
    return Http::recorded(fn (Request $request): bool => $request->method() !== 'GET')
        ->map(fn (array $pair): array => [str_replace('https://api3.adsterratools.com/advertiser', '', $pair[0]->url()), $pair[0]->data()])->values()->all();
}

/**
 * Adsterra with one campaign, 555, in what it says of itself, and the
 * blacklists given, by campaign, changed as the calls change them. No
 * campaign here is on resold traffic: placements of its kind are refused,
 * the whole call with them.
 *
 * @param  array<int, list<int|string>|null>  $blacklists
 * @param  array<string, list<array<string, mixed>>>  $rows  a day's report
 * @param  array<string, mixed>  $campaign  what it says over the file's own example
 * @param  array<string, mixed>  $answers  by the campaign and its list, in place of what the network would answer
 */
function adsterraNetwork(array &$blacklists, array $rows = [], array $campaign = [], array $answers = []): void
{
    Http::fake(['api3.adsterratools.com/advertiser/*' => function (Request $request) use (&$blacklists, $rows, $campaign, $answers) {
        $path = substr((string) parse_url($request->url(), PHP_URL_PATH), strlen('/advertiser/'), -strlen('.json'));

        if ($path === 'stats') {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query['group_by'] === ['date', 'campaign', 'placement'] && $query['start_date'] === $query['finish_date']
                ? Http::response(adsterraReport($rows[$query['start_date']] ?? []))
                : Http::response(['code' => 422, 'message' => 'Data validation error'], 422);
        }

        if ($path === 'campaigns') {
            return Http::response(['items' => [
                ['id' => 555, 'alias' => 'Tier 1 popunder', 'active' => 3, 'is_ssp' => 'yes', 'format' => 'pu', 'pricing_type' => 'CPM', 'pricing_settings' => [['price' => 0.35, 'country_code' => 'US'], ['price' => 0.35, 'country_code' => 'UK']], 'total_budget_limit' => 100, 'daily_budget_limit' => 50, ...$campaign],
                ['id' => 999, 'alias' => 'Another site', 'active' => 1, 'format' => 'nv', 'pricing_type' => 'CPC', 'pricing_settings' => [], 'daily_budget_limit' => 0],
            ], 'itemCount' => 2]);
        }

        if ($request->method() === 'POST') {
            ['campaign_ids' => [$id], 'placement_ids' => $placements] = $request->data();

            if (array_filter($placements, 'is_int') !== $placements) {
                return Http::response(['code' => 422, 'message' => 'Data validation error', 'errors' => []], 422);
            }

            $were = $blacklists[$id] ?? [];
            $blacklists[$id] = array_values($path === 'linking/blacklist' ? [...$were, ...$placements] : array_diff($were, $placements));

            return Http::response(['processedPairsCount' => count($placements), 'unprocessedPairs' => []]);
        }

        $of = substr($path, strlen('campaign/'));
        $id = (int) $of;

        return match (true) {
            array_key_exists($of, $answers) => Http::response($answers[$of]),
            ! array_key_exists($id, $blacklists) => Http::response(['code' => 404, 'message' => "'Campaign' entity does not exist", 'data' => null], 404),
            str_ends_with($path, '/whitelist') => Http::response(['placement_ids' => []]),
            default => Http::response($blacklists[$id] === [] ? [] : ['placement_ids' => $blacklists[$id]]),
        };
    }]);
}
