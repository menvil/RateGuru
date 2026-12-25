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
use App\Services\Traffic\Connectors\KadamConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * Kadam answers here as its API file does
 * (https://partners.kadam.net/api-doc/openapi.json, 1.4.0): everything under
 * `data`, a report's cells as objects with a `value`; and refuses as it does
 * without a token, with HTTP 200, `code` 0 and words.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['api_token' => 't']);
    $this->connector = new KadamConnector;
});

afterEach(function () {
    // Never a bid, a budget, a campaign started or paused, nor money: what is written is the sites a campaign blocks, and nothing beside them.
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET' && ($request->method() !== 'POST' || match (true) {
        str_ends_with($request->url(), '/custom-reports/data') => false,
        preg_match('#/stats/sites/(un)?block$#', $request->url()) === 1 => array_keys($request->data()) !== ['campaignIds', 'zones'],
        default => true,
    }));
});

it('reads a turn: a day by campaign and site in one report, what the campaigns say of themselves and whom they block', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::Kadam, 'preset_key' => 'kadam', 'link_params' => config('traffic_presets.presets.kadam.link_params')]);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::Kadam, 'credentials' => ['api_token' => 't'], 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null]);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '777']);
    $campaigns = [555 => ['sites' => ['mode' => 0, 'list' => [40]]]];
    kadamNetwork($campaigns, fn (string $day): array => $day !== '2026-11-16' ? [] : [
        kadamRow($day, 555, 7, 1.25, 40, 2500),
        kadamRow($day, 555, 8, 0.5, 10, 900),
        // Of the same account, sent elsewhere.
        kadamRow($day, 999, 7, 4, 1, 1),
    ]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->block_lists_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 12:10:00')
        ->and(TrafficSpendDay::query()->orderBy('site_ref')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '2026-11-16', '7', '', '1.25000000', 40, 2500],
            [$campaign->id, '2026-11-16', '8', '', '0.50000000', 10, 900],
        ])
        ->and($campaign->fresh())->name->toBe('Tier 1 popunder')->format->toBe('Popunder')->countries->toBe(['US', 'DE'])
        ->bid_model->toBe('click')->bid_mobile->toBe('0.025000')->bid_desktop->toBe('0.025000')->daily_budget->toBe('50.00')
        ->and(TrafficBlock::query()->sole())->level->toBe(TrafficBlockLevel::Site)->ref->toBe('40')->method->toBe(TrafficBlockMethod::Panel);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/stats/sites'));
});

it('reads every page of a day, by the size the network gives a page, and closes it once its rows add up to the whole', function (float $total, bool $complete) {
    $asked = [];
    Http::fake(['*/custom-reports/data' => function (Request $request) use (&$asked, $total) {
        $asked[] = $request->data()['page'];
        $all = array_map(fn (int $site): array => kadamRow('2026-11-16', 555, $site, 0.1, 1, 10), range(1, 5));

        return kadamAnswer(['rows' => array_slice($all, ($request->data()['page'] - 1) * 2, 2), 'totalRows' => 5, 'total' => ['id' => '1', 'time_day' => 'fullResult', 'finance_moneyOut' => ['value' => $total]], 'page' => $request->data()['page'], 'perPage' => 2]);
    }]);

    $report = $this->connector->spendForDay($this->session, '2026-11-16', ['555']);

    expect($asked)->toBe([1, 2, 3])
        ->and(array_column($report->rows, 'site'))->toBe(['1', '2', '3', '4', '5'])
        ->and($report->complete)->toBe($complete);
    Http::assertSent(fn (Request $request): bool => $request->data()['filters'] === ['dateFrom' => '2026-11-16', 'dateTo' => '2026-11-16', 'timezone' => 0, 'filters' => []]);
})->with(['whole' => [0.5, true], 'a row short' => [0.6, false]]);

it('takes a day nothing was spent for one, a cell that is its value alone, and an answer of another shape for no report', function (Closure $spoil, ?array $rows) {
    $answer = $spoil(['rows' => [kadamRow('2026-11-16', 555, 7, 1.25, 40, 2500)], 'totalRows' => 1, 'total' => ['finance_moneyOut' => ['value' => 1.25]], 'page' => 1, 'perPage' => 500]);
    Http::fake(['*/custom-reports/data' => kadamAnswer($answer)]);
    $day = fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['555']);

    $rows === null
        ? expect($day)->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse))
        : expect($day())->complete->toBeTrue()->rows->toBe($rows);
})->with([
    'nothing spent' => [fn (array $report): array => ['rows' => [], 'totalRows' => 0, 'total' => [], 'page' => 1, 'perPage' => 500], []],
    'values alone, the clicks not said' => [
        fn (array $report): array => [...$report, 'rows' => [['time_day' => '2026-11-16', 'advertiser_campaign' => '555', 'traffic_macros' => '7', 'finance_moneyOut' => '1.25', 'traffic_views' => 2500, 'traffic_clicks' => null]]],
        [['campaign' => '555', 'site' => '7', 'zone' => '', 'amount' => '1.25000000', 'clicks' => null, 'impressions' => 2500]],
    ],
    'no rows' => [fn (array $report): array => array_diff_key($report, ['rows' => true]), null],
    'rows without their total' => [fn (array $report): array => array_diff_key($report, ['total' => true]), null],
    'a total of rows that didn’t come' => [fn (array $report): array => [...$report, 'rows' => [], 'totalRows' => 0], null],
    'no count of rows' => [fn (array $report): array => array_diff_key($report, ['totalRows' => true]), null],
    'rows missing' => [fn (array $report): array => [...$report, 'rows' => [], 'totalRows' => 3], null],
    'another page' => [fn (array $report): array => [...$report, 'page' => 2], null],
    'another day' => [fn (array $report): array => array_replace_recursive($report, ['rows' => [['time_day' => ['value' => '2026-11-15']]]]), null],
    'a campaign by its name' => [fn (array $report): array => array_replace_recursive($report, ['rows' => [['advertiser_campaign' => ['value' => 'Tier 1 (555)']]]]), null],
    'no site' => [fn (array $report): array => array_replace_recursive($report, ['rows' => [['traffic_macros' => ['value' => null]]]]), null],
    'no cost' => [fn (array $report): array => array_replace_recursive($report, ['rows' => [['finance_moneyOut' => ['value' => null]]]]), null],
]);

it('names the account, and refuses one that isn’t in dollars or doesn’t say', function (array $profile, string|TrafficConnectorFailure $expected) {
    Http::fake(['*/me' => kadamAnswer(['id' => 127296, 'balance' => 3698.99, 'timezone' => 3, ...$profile])]);

    is_string($expected)
        ? expect($this->connector->verify($this->session))->label->toBe($expected)->currency->toBe('USD')
        : expect(fn () => $this->connector->verify($this->session))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($expected));
})->with([
    'dollars' => [['currency' => 'usd'], 'Kadam account 127296'],
    'euros' => [['currency' => 'eur'], TrafficConnectorFailure::Currency],
    'not said' => [[], TrafficConnectorFailure::UnexpectedResponse],
]);

it('reads why it was refused from an answer sent with 200', function (array $refusal, TrafficConnectorFailure $failure) {
    Http::fake(['*' => Http::response(['success' => false, ...$refusal])]);

    expect(fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['555']))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
})->with([
    'no token' => [['code' => 0, 'msg' => ['exception' => 'Login Required']], TrafficConnectorFailure::Auth],
    'a wrong token' => [['code' => 0, 'msg' => ['exception' => 'Your request was made with invalid credentials.']], TrafficConnectorFailure::Auth],
    'no access to the API' => [['code' => 403, 'msg' => ['exception' => 'Forbidden']], TrafficConnectorFailure::Auth],
    'too many calls' => [['code' => 429, 'msg' => []], TrafficConnectorFailure::RateLimited],
    'a field it won’t take' => [['code' => 422, 'msg' => ['groups' => ['Unknown group']]], TrafficConnectorFailure::Rejected],
]);

it('reads a campaign for what it says of itself, leaving out one it doesn’t have, whatever way it says so', function (array $says, array $expected) {
    $campaigns = [555 => $says];
    kadamNetwork($campaigns);

    $read = $this->connector->campaigns($this->session, ['404', '422', '1', 'made-up', '555']);

    expect(array_map(fn ($campaign): array => [$campaign->id, $campaign->countries, $campaign->bidModel, $campaign->bidMobile, $campaign->dailyBudget], $read))->toBe([['555', ...$expected]]);
})->with([
    'every country, by the thousand' => [['cpType' => 2, 'bids' => [['bid' => 1.2, 'leadCost' => 0, 'countries' => []]]], [[], 'cpm', '1.200000', '50.00']],
    'other bids for other countries' => [['bids' => [['bid' => 0.05, 'leadCost' => 0, 'countries' => [34]], ['bid' => 0.01, 'leadCost' => 0, 'countries' => [24, 34]]]], [['US', 'DE'], null, null, '50.00']],
    'a conversion’s cost for a bid, and no limit' => [['cpType' => 4, 'dayMoneyLimit' => 0, 'bids' => [['leadCost' => 5, 'countries' => [34]]]], [['US'], null, null, '0.00']],
    'no limit named' => [['cpType' => 2, 'dayMoneyLimit' => null, 'bids' => [['bid' => 1.2, 'leadCost' => 0, 'countries' => []]]], [[], 'cpm', '1.200000', null]],
    'a country it doesn’t name' => [['bids' => [['bid' => 0.05, 'leadCost' => 0, 'countries' => [34, 99]]]], [null, 'click', '0.050000', '50.00']],
    'bids of another shape' => [['bids' => ['default' => 0.05]], [null, null, null, '50.00']],
]);

it('tells a token refused from a campaign that isn’t the account’s, both with the same code', function (string $says, bool $refused) {
    Http::fake(['*' => Http::response(['success' => false, 'code' => 403, 'msg' => ['exception' => $says]])]);
    $read = fn () => $this->connector->campaigns($this->session, ['555']);

    $refused
        ? expect($read)->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::Auth))
        : expect($read())->toBe([]);
})->with(['the token' => ['Your request was made with invalid credentials.', true], 'the campaign' => ['Forbidden', false]]);

it('blocks sites and takes them off by their IDs, sending only what changes, and none that is no ID', function () {
    $campaigns = [555 => ['sites' => ['mode' => 0, 'list' => [7, 8]]]];
    kadamNetwork($campaigns);

    $result = $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['8', '12', '13', '0', 'cats.example.com'], ['7', '99']);

    // 8 is on it already and 99 isn't: neither is sent.
    expect($result)->applied->toBeFalse()->httpStatus->toBe(200)->listed->toBe(['8', '12', '13'])
        ->and(kadamChanges())->toBe([['unblock', ['campaignIds' => [555], 'zones' => [7]]], ['block', ['campaignIds' => [555], 'zones' => [12, 13]]]])
        ->and($this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['12'], ['7']))->applied->toBeTrue()->httpStatus->toBeNull();
});

it('sends 500 sites a call at most', function () {
    $campaigns = [555 => []];
    kadamNetwork($campaigns);

    $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, array_map('strval', range(1, 501)), []);

    expect(array_map(fn (array $change): int => count($change[1]['zones']), kadamChanges()))->toBe([500, 1]);
});

it('leaves alone a campaign that lists the sites to allow, and one whose list it can’t read', function (array $sites, TrafficConnectorFailure $failure) {
    $campaigns = [555 => ['sites' => $sites], 556 => []];
    kadamNetwork($campaigns);

    expect(fn () => $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['12'], []))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure))
        ->and(kadamChanges())->toBe([]);

    $read = $this->connector->blockLists($this->session, ['555', '404', '1', '556'], TrafficBlockLevel::Site);

    expect($read->lists)->toBe([556 => []])
        ->and($read->failure?->campaignId)->toBe($failure === TrafficConnectorFailure::Unsupported ? null : '555');
})->with([
    'sites to allow' => [['mode' => 1, 'list' => [7]], TrafficConnectorFailure::Unsupported],
    'neither said' => [['list' => [7]], TrafficConnectorFailure::UnexpectedResponse],
    'no list' => [['mode' => 0], TrafficConnectorFailure::UnexpectedResponse],
]);

/** An answer of Kadam's, what it holds under `data`. */
function kadamAnswer(array $data): mixed
{
    return Http::response(['success' => true, 'code' => 200, 'msg' => [], 'data' => $data]);
}

/** A row of `POST /custom-reports/data`, each cell an object with its value (CustomReportDataMetric). */
function kadamRow(string $day, int $campaign, int $site, float $spent, int $clicks, int $views): array
{
    return ['id' => '0', ...array_map(fn (mixed $value): array => ['value' => $value, 'diff' => 0, 'percent' => 0, 'compare_value' => 0], [
        'time_day' => $day, 'advertiser_campaign' => $campaign, 'traffic_macros' => $site, 'finance_moneyOut' => $spent, 'traffic_views' => $views, 'traffic_clicks' => $clicks,
    ])];
}

/** @return list<array{0: string, 1: array<string, mixed>}> the changes of block lists sent, in their order: what was done, and what was sent */
function kadamChanges(): array
{
    return Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/stats/sites/'))
        ->map(fn (array $pair): array => [basename($pair[0]->url()), $pair[0]->data()])->values()->all();
}

/**
 * Kadam as its API file describes it: the campaigns given, by ID, each with
 * the fields a test names over the file's, changed as the calls change them.
 * A campaign it doesn't have is refused in words, with HTTP 404 or 422 for
 * the campaigns of those numbers and 200 for any other.
 *
 * @param  array<int, array<string, mixed>>  $campaigns
 * @param  (Closure(string): list<array<string, mixed>>)|null  $rows  a day's report
 */
function kadamNetwork(array &$campaigns, ?Closure $rows = null): void
{
    Http::fake(['partners.kadam.net/api/v1/*' => function (Request $request) use (&$campaigns, $rows) {
        $path = str_replace('https://partners.kadam.net/api/v1', '', $request->url());

        if (! $request->hasHeader('Authorization', 'Bearer t')) {
            return Http::response(['success' => false, 'code' => 0, 'msg' => ['exception' => 'Login Required']]);
        }

        if ($path === '/custom-reports/data') {
            $found = $rows === null ? [] : $rows($request->data()['filters']['dateFrom']);

            return kadamAnswer(['rows' => $found, 'totalRows' => count($found), 'total' => ['id' => '1', 'time_day' => 'fullResult', 'finance_moneyOut' => ['value' => array_sum(array_map(fn (array $row): float => $row['finance_moneyOut']['value'], $found))]], 'page' => $request->data()['page'], 'perPage' => $request->data()['perPage']]);
        }

        if ($path === '/campaigns/options?type=40') {
            return kadamAnswer(['cpTypes' => [['id' => 0, 'label' => 'CPC']], 'countries' => [['id' => 34, 'code' => 'US', 'label' => 'United States', 'tier' => 1], ['id' => 24, 'code' => 'DE', 'label' => 'Germany', 'tier' => 1]]]);
        }

        if (preg_match('#^/stats/sites/(un)?block$#', $path, $change) === 1) {
            foreach ($request->data()['campaignIds'] as $id) {
                $were = $campaigns[$id]['sites']['list'] ?? [];
                $campaigns[$id]['sites'] = ['mode' => 0, 'list' => array_values(isset($change[1]) ? array_diff($were, $request->data()['zones']) : array_unique([...$were, ...$request->data()['zones']]))];
            }

            return kadamAnswer(['campaignsCount' => count($request->data()['campaignIds']), 'sitesCount' => count($request->data()['zones'])]);
        }

        $id = (int) basename($path);

        return isset($campaigns[$id])
            ? kadamAnswer(['id' => $id, 'type' => 40, 'name' => 'Tier 1 popunder', 'cpType' => 0, 'bids' => [['bid' => 0.025, 'leadCost' => 0, 'countries' => [34, 24]]], 'devices' => [3], 'sites' => ['mode' => 0, 'list' => []], 'dayMoneyLimit' => 50, 'status' => 10, ...$campaigns[$id]])
            : Http::response(['success' => false, 'code' => 0, 'msg' => ['exception' => 'Campaign not found']], in_array($id, [404, 422], true) ? $id : 200);
    }]);
}
