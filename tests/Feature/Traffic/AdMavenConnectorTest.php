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
use App\Models\TrafficVisit;
use App\Services\Traffic\Connectors\AdMavenConnector;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorSession;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * AdMaven answers here as its API file does
 * (https://advertisers.ad-maven.com/api/docs/swagger.json, 1.0.0): what is
 * asked for under `message`, a report as its columns and rows, a blocked list
 * as its `values` and, holding any, `include`; and refuses as it does without
 * a key, `{"type":"error","message":…}`.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['api_key' => 'k']);
    $this->connector = new AdMavenConnector;
});

afterEach(function () {
    // Never a bid, a budget, a campaign started or paused, nor the account's lists: reports are asked for, and what is written is the sources a campaign blocks — never ones to allow.
    Http::assertNotSent(fn (Request $request): bool => match (true) {
        $request->method() === 'GET', $request->method() === 'POST' && str_ends_with($request->url(), '/api/public/reports') => false,
        preg_match('#/api/public/targeting/(sub_)?source_id\?#', $request->url()) !== 1 => true,
        default => $request->method() === 'PUT' && $request->data()['include'] !== false,
    });
});

it('reads a turn: a day by campaign and sub-source, what the campaigns say of themselves and whom they block', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::AdMaven, 'preset_key' => 'admaven', 'link_params' => config('traffic_presets.presets.admaven.link_params')]);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::AdMaven, 'credentials' => ['api_key' => 'k'], 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null]);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => 'made-up']);
    $campaigns = [555 => ['source_id' => ['700'], 'sub_source_id' => ['85712_9']], 556 => []];
    mavenNetwork($campaigns, fn (string $day): array => $day !== '2026-11-16' ? [] : [
        ['campaign_id' => 555, 'sub_source_id' => '123456_-1', 'cost' => 1.25, 'redirects' => 2500],
        ['campaign_id' => 555, 'sub_source_id' => '85712_59193', 'cost' => '0.5', 'redirects' => 900],
        // Of the same account, sent elsewhere.
        ['campaign_id' => 556, 'sub_source_id' => '85712_59193', 'cost' => 4, 'redirects' => 10],
    ]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->block_lists_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 12:15:00')
        ->and(TrafficSpendDay::query()->orderBy('site_ref')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '2026-11-16', '123456', '123456_-1', '1.25000000', null, 2500],
            [$campaign->id, '2026-11-16', '85712', '85712_59193', '0.50000000', null, 900],
        ])
        ->and($campaign->fresh())->name->toBe('Tier 1 pop')->format->toBe('Popunder')->countries->toBe(['US', 'GB'])
        ->bid_model->toBe('cpm')->bid_mobile->toBe('0.500000')->bid_desktop->toBe('0.500000')->daily_budget->toBe('50.00')
        ->and(TrafficBlock::query()->orderBy('ref')->get()->map(fn (TrafficBlock $block): array => [$block->level, $block->ref, $block->method])->all())->toBe([
            [TrafficBlockLevel::Site, '700', TrafficBlockMethod::Panel],
            [TrafficBlockLevel::Zone, '85712_9', TrafficBlockMethod::Panel],
        ]);
    // Two breakdowns are the most a report takes.
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer k') && $request->data() === ['filters' => ['from_date' => '2026-11-16', 'to_date' => '2026-11-16'], 'group_by' => ['campaign_id', 'sub_source_id'], 'columns' => ['cost', 'redirects']]);
    Http::assertSent(fn (Request $request): bool => ($request->data()['group_by'] ?? null) === ['campaign_id'] && $request->data()['columns'] === ['cost']);
});

it('takes a day nothing was spent for one, holds a day to what its campaigns cost, and an answer of another shape for no report', function (mixed $bySource, mixed $byCampaign, ?bool $complete) {
    Http::fake(['*/api/public/reports' => fn (Request $request) => Http::response(count($request->data()['group_by']) === 2 ? $bySource : $byCampaign)]);
    $day = fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['555']);

    $complete === null
        ? expect($day)->toThrow(mavenFailure(TrafficConnectorFailure::UnexpectedResponse))
        : expect($day())->complete->toBe($complete)->rows->toHaveCount(count($bySource['message']['rows']) + ($complete ? 0 : 1));
})->with(function () {
    $rows = fn (array ...$rows): array => mavenAnswer(['columns' => [], 'rows' => $rows]);
    $row = ['campaign_id' => 555, 'sub_source_id' => '7_a', 'cost' => 1, 'redirects' => 10];

    return [
        'nothing spent' => [$rows(), $rows(), true],
        'whole' => [$rows($row), $rows(['campaign_id' => 555, 'cost' => 1]), true],
        'a source short' => [$rows($row), $rows(['campaign_id' => 555, 'cost' => 1.5]), false],
        'nothing said' => [mavenAnswer(null), $rows(), null],
        'no rows' => [mavenAnswer(['columns' => []]), $rows(), null],
        'no message' => [['type' => 'fetched'], $rows(), null],
        'a sub-source without its source' => [$rows([...$row, 'sub_source_id' => '59193']), $rows(), null],
        'no cost' => [$rows(array_diff_key($row, ['cost' => true])), $rows(), null],
        'a campaign by its name' => [$rows($row), $rows(['campaign_id' => 'Tier 1 pop', 'cost' => 1]), null],
    ];
});

it('asks for no day before the first of last month, which the network would refuse', function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-01 12:00:00'));

    expect($this->connector->spendForDay($this->session, '2027-01-31', ['555']))->rows->toBe([])->complete->toBeFalse()->told->toBeFalse();
    Http::assertNothingSent();
});

it('refuses a daily budget it is told of without its amount, never taking it for none', function () {
    $campaigns = [555 => ['caps' => [['type' => 'budget', 'period' => 'daily']]]];
    mavenNetwork($campaigns);

    expect(fn () => $this->connector->campaigns($this->session, ['555']))->toThrow(mavenFailure(TrafficConnectorFailure::UnexpectedResponse));
});

it('leaves the figures of a day AdMaven no longer reports as they are when it is read back', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::AdMaven]);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::AdMaven, 'credentials' => ['api_key' => 'k'], 'backfill_cursor' => '2026-09-30']);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    TrafficVisit::factory()->create(['source_id' => $source->id, 'campaign_id' => $campaign->id, 'network_day' => '2026-09-30']);
    $kept = TrafficSpendDay::factory()->create(['source_id' => $source->id, 'campaign_id' => $campaign->id, 'network_day' => '2026-09-30', 'origin' => 'api', 'amount' => '1.25']);
    $campaigns = [555 => []];
    mavenNetwork($campaigns);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect(TrafficSpendDay::query()->sole()->id)->toBe($kept->id)
        ->and($connection->fresh())->last_error->toBeNull()->backfill_cursor->toBe('2026-10-03');
});

it('tells a dollar account by its balance, and reads why it was refused, whatever the status', function (mixed $answer, int $status, ?TrafficConnectorFailure $failure) {
    Http::fake(['*/api/public/available_balance' => Http::response($answer, $status)]);

    $failure === null
        ? expect($this->connector->verify($this->session))->label->toBe('AdMaven account')->currency->toBe('USD')
        : expect(fn () => $this->connector->verify($this->session))->toThrow(mavenFailure($failure));
})->with([
    'a debt' => [mavenAnswer(-12.5), 200, null],
    'no balance' => [mavenAnswer(null), 200, TrafficConnectorFailure::UnexpectedResponse],
    'no key' => [['type' => 'error', 'request_time' => 0, 'message' => 'Token Not Found'], 401, TrafficConnectorFailure::Auth],
    'no key, sent as well done' => [['type' => 'error', 'request_time' => 0, 'message' => 'Token Not Found'], 200, TrafficConnectorFailure::Auth],
    'something else, sent as well done' => [['type' => 'error', 'request_time' => 0, 'message' => 'Bad request'], 200, TrafficConnectorFailure::Rejected],
    'too many calls' => [['type' => 'error', 'request_time' => 1, 'message' => 'Rate limit exceeded: 600 requests per minute'], 429, TrafficConnectorFailure::RateLimited],
]);

it('reads a campaign for what it says of itself, from the list of them all', function (array $says, array $expected) {
    $campaigns = [555 => $says, 556 => []];
    mavenNetwork($campaigns);

    $read = $this->connector->campaigns($this->session, ['made-up', '404', '555']);

    expect(array_map(fn ($campaign): array => [$campaign->id, $campaign->format, $campaign->countries, $campaign->bidModel, $campaign->bidMobile, $campaign->dailyBudget], $read))->toBe([['555', ...$expected]]);
    Http::assertSent(fn (Request $request): bool => str_ends_with(urldecode($request->url()), '/campaign?id=all&fields=name,ad_format,pricing_model,rates,caps'));
})->with([
    'worldwide, by the click' => [['ad_format' => 'push', 'pricing_model' => 'cpc', 'rates' => [['bid' => 0.002, 'in_page_bid' => null]]], ['Push', [], 'click', '0.002000', '50.00']],
    'a bid for each kind of push' => [['ad_format' => 'push', 'pricing_model' => 'cpc', 'rates' => [['countries' => ['US'], 'bid' => 0.002, 'in_page_bid' => 0.001]]], ['Push', ['US'], null, null, '50.00']],
    'other bids for other countries' => [['rates' => [['countries' => ['US'], 'bid' => 0.5], ['countries' => ['GB', 'US'], 'bid' => 0.2]]], ['Popunder', ['US', 'GB'], null, null, '50.00']],
    'what a conversion may cost' => [['pricing_model' => 'smart cpa'], ['Popunder', ['US', 'GB'], null, null, '50.00']],
    'a cap of impressions and one for good' => [['caps' => [['type' => 'impressions', 'value' => 10000, 'period' => 'daily'], ['type' => 'budget', 'value' => 900, 'period' => 'global']]], ['Popunder', ['US', 'GB'], 'cpm', '0.500000', '0']],
    'nothing of its rates and caps' => [['rates' => null, 'caps' => null], ['Popunder', null, null, null, null]],
]);

it('blocks sources and sub-sources, saying each time they are ones to block, and sends none written as none of the network’s', function (TrafficBlockLevel $level, string $key, array $listed, array $add, array $sent) {
    $campaigns = [555 => [$key => $listed]];
    mavenNetwork($campaigns);

    $result = $this->connector->applyBlockDelta($this->session, '555', $level, [...$add, $listed[1], 'all', 'cats.example.com'], [$listed[0], 'all']);

    expect($result)->applied->toBeFalse()->listed->toBe([$listed[1], ...$sent])
        ->and(mavenChanges())->toBe([
            ['DELETE', $key, ['id' => '555', 'values' => $listed[0]], []],
            ['PUT', $key, ['mode' => 'add'], ['id' => 555, 'values' => $sent, 'include' => false]],
        ])
        ->and($this->connector->applyBlockDelta($this->session, '555', $level, $sent, [$listed[0]]))->applied->toBeTrue()->httpStatus->toBeNull();
})->with([
    'sources' => [TrafficBlockLevel::Site, 'source_id', ['7', '8'], ['12', '13'], ['12', '13']],
    'sub-sources' => [TrafficBlockLevel::Zone, 'sub_source_id', ['7_a', '8_-1'], ['12_b', '12'], ['12_b']],
]);

it('sends sources refused together again by halves, so that one the network doesn’t take costs the others nothing', function () {
    $campaigns = [555 => []];
    mavenNetwork($campaigns, refused: '13');

    expect($this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['12', '13', '14', '15'], []))->applied->toBeFalse()->listed->toBe(['12', '14', '15'])
        ->and(array_map(fn (array $change): array => $change[3]['values'], mavenChanges()))->toBe([['12', '13', '14', '15'], ['12', '13'], ['12'], ['13'], ['14', '15']]);
});

it('leaves alone a list to allow, and one it can’t read', function (mixed $list, TrafficConnectorFailure $failure) {
    Http::fake([
        '*/targeting/source_id?id=555' => Http::response(mavenAnswer($list)),
        '*/targeting/source_id?id=556' => Http::response(mavenAnswer(['values' => []])),
        '*/targeting/source_id?id=404' => Http::response(['type' => 'error', 'message' => 'Campaign not found'], 400),
    ]);

    expect(fn () => $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['12'], []))->toThrow(mavenFailure($failure))
        ->and(mavenChanges())->toBe([]);

    $read = $this->connector->blockLists($this->session, ['555', '404', 'made-up', '556'], TrafficBlockLevel::Site);

    expect($read->lists)->toBe([556 => []])
        ->and($read->failure?->campaignId)->toBe($failure === TrafficConnectorFailure::Unsupported ? null : '555');
})->with([
    'sources to allow' => [['values' => ['7'], 'include' => true], TrafficConnectorFailure::Unsupported],
    'neither said' => [['values' => ['7']], TrafficConnectorFailure::UnexpectedResponse],
    'no list' => [null, TrafficConnectorFailure::UnexpectedResponse],
]);

/** Holds a connector's failure to the reason expected. */
function mavenFailure(TrafficConnectorFailure $failure): Closure
{
    return fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure);
}

/** @return array<string, mixed> an answer of AdMaven's, what it holds under `message` */
function mavenAnswer(mixed $message): array
{
    return ['type' => 'fetched', 'request_time' => 484, 'message' => $message];
}

/** @return list<array{0: string, 1: string, 2: array<string, string>, 3: array<string, mixed>}> the changes of block lists sent, in their order: how, of which list, and what was sent in the address and beside it */
function mavenChanges(): array
{
    return Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/targeting/') && $request->method() !== 'GET')
        ->map(function (array $pair): array {
            parse_str((string) parse_url($pair[0]->url(), PHP_URL_QUERY), $query);

            return [$pair[0]->method(), basename((string) parse_url($pair[0]->url(), PHP_URL_PATH)), $query, $pair[0]->method() === 'DELETE' ? [] : $pair[0]->data()];
        })->values()->all();
}

/**
 * AdMaven as its API file describes it: the campaigns given, by ID, each with
 * the fields a test names over the file's and what it blocks under
 * `source_id` and `sub_source_id`, changed as the calls change them.
 *
 * @param  array<int, array<string, mixed>>  $campaigns
 * @param  (Closure(string): list<array<string, mixed>>)|null  $rows  a day's report by campaign and sub-source
 * @param  string|null  $refused  a source no change is taken with
 */
function mavenNetwork(array &$campaigns, ?Closure $rows = null, ?string $refused = null): void
{
    Http::fake(['advertisers.ad-maven.com/api/public/*' => function (Request $request) use (&$campaigns, $rows, $refused) {
        $path = str_replace('/api/public', '', (string) parse_url($request->url(), PHP_URL_PATH));
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        if ($path === '/reports') {
            $found = $rows === null ? [] : $rows($request->data()['filters']['from_date']);

            if ($request->data()['group_by'] === ['campaign_id']) {
                $found = collect($found)->groupBy('campaign_id')->map(fn ($rows, int $id): array => ['campaign_id' => $id, 'cost' => $rows->sum(fn (array $row): float => (float) $row['cost'])])->values()->all();
            }

            return Http::response(mavenAnswer(['columns' => [...$request->data()['group_by'], ...$request->data()['columns']], 'rows' => $found]));
        }

        if ($path === '/campaign') {
            return Http::response(mavenAnswer(array_map(fn (int $id): array => [
                'id' => $id, 'name' => 'Tier 1 pop', 'ad_format' => 'pop', 'pricing_model' => 'cpm',
                'rates' => [['countries' => ['US', 'GB'], 'bid' => 0.5]], 'caps' => [['type' => 'budget', 'value' => 50, 'period' => 'daily', 'behaviour' => 'distributed']],
                ...array_diff_key($campaigns[$id], ['source_id' => true, 'sub_source_id' => true]),
            ], array_keys($campaigns))));
        }

        $list = basename($path);
        $id = (int) ($query['id'] ?? $request->data()['id']);

        if (! isset($campaigns[$id])) {
            return Http::response(['type' => 'error', 'message' => 'Campaign not found'], 404);
        }

        $were = $campaigns[$id][$list] ?? [];

        if ($request->method() === 'PUT' && in_array($refused, $request->data()['values'], true)) {
            return Http::response(['type' => 'error', 'message' => 'Invalid source'], 400);
        }

        $campaigns[$id][$list] = array_values(match ($request->method()) {
            'PUT' => array_unique([...$were, ...$request->data()['values']]),
            'DELETE' => array_diff($were, explode(',', $query['values'])),
            default => $were,
        });

        return Http::response(mavenAnswer($request->method() !== 'GET' ? null : ['values' => $campaigns[$id][$list], ...($campaigns[$id][$list] === [] ? [] : ['include' => false])]));
    }]);
}
