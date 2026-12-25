<?php

use App\Actions\Traffic\AllocateSpendDayAction;
use App\Actions\Traffic\ConnectTrafficApiAction;
use App\Actions\Traffic\SyncTrafficNetworkAction;
use App\Enums\TrafficConnectionStatus;
use App\Enums\TrafficConnector;
use App\Enums\TrafficConnectorFailure;
use App\Enums\TrafficSpendMode;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Models\TrafficApiConnection;
use App\Models\TrafficCampaign;
use App\Models\TrafficSource;
use App\Models\TrafficSpendDay;
use App\Models\TrafficVisit;
use App\Models\User;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorRegistry;
use App\Services\Traffic\Connectors\ConnectorSession;
use App\Services\Traffic\Connectors\TrafficJunkyConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * TrafficJunky answers here as its two API files describe it (api-docs.json
 * and v2/api-v2-docs.json, read 25 December 2026): what campaigns cost over
 * the days asked for from the first, what they are from the second.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
});

afterEach(function () {
    // Never a bid, a budget, a source, a campaign started or paused: nothing is written there.
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
});

it('reads what each campaign cost on a day, and shares it out among the campaign’s clicks by their bids', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::TrafficJunky, 'spend_mode' => TrafficSpendMode::Api, 'reporting_timezone' => 'America/New_York']);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::TrafficJunky, 'credentials' => ['api_token' => 't'], 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '1000144181', 'name' => null, 'bid_mobile' => '0.500000']);
    $visit = fn (string $spot, string $cost): TrafficVisit => TrafficVisit::factory()->create([
        'source_id' => $source->id, 'campaign_id' => $campaign->id, 'zone_ref' => $spot, 'cost' => $cost, 'spend_estimated' => true,
        'arrived_at' => CarbonImmutable::parse('2026-11-16 15:00', 'America/New_York')->utc(), 'network_day' => '2026-11-16',
    ]);
    $dear = $visit('11', '0.003');
    $cheap = $visit('12', '0.001');
    trafficJunky(fn (string $day): array => $day !== '16/11/2026' ? [] : [trafficJunkyRow(1000144181, 12.4, 40, '25,300'), trafficJunkyRow(999, 3, 1, '10')]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());
    app(AllocateSpendDayAction::class)->handle($source, '2026-11-16', CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->and(TrafficSpendDay::query()->sole())->campaign_id->toBe($campaign->id)->site_ref->toBe('')->zone_ref->toBe('')
        ->amount->toBe('12.40000000')->reported_clicks->toBe(40)->reported_impressions->toBe(25300)
        ->and($dear->fresh()->spend)->toBe('9.30000000')
        ->and($cheap->fresh()->spend)->toBe('3.10000000')
        ->and($campaign->fresh())->name->toBe('Tier 1 native')->format->toBe('Display')->countries->toBe(['US', 'CA'])->devices->toBe(['mobile'])
        ->daily_budget->toBe('250.00')->bid_mobile->toBe('0.500000');
});

it('checks a token with both versions of the API before it keeps it', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::TrafficJunky]);
    trafficJunky();

    expect(app(ConnectTrafficApiAction::class)->connect(User::factory()->admin()->create(), $source, ['api_token' => 't'])->account_label)->toBe('owner');
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/api/v2/campaigns') && $request->hasHeader('Authorization', 'Bearer t'));
});

it('refuses a token its second version doesn’t take', function () {
    Http::fake([
        'api.trafficjunky.com/api/member.json' => Http::response(['username' => 'owner']),
        'api.trafficjunky.com/api/v2/*' => Http::response(['message' => 'Unauthenticated.'], 401),
    ]);
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::TrafficJunky]);

    expect(fn () => app(ConnectTrafficApiAction::class)->connect(User::factory()->admin()->create(), $source, ['api_token' => 't']))
        ->toThrow(CannotManageTrafficException::class, TrafficConnectorFailure::Auth->message());
});

it('reads the rows whether they come as a list or under their campaigns’ IDs, and no day into an answer that is neither', function (array $answer, ?array $amounts) {
    Http::fake(['api.trafficjunky.com/*' => Http::response($answer)]);
    $read = fn (): array => array_column(trafficJunkyConnector()->spendForDay(new ConnectorSession(['api_token' => 't']), '2026-11-16', ['555', '556'])->rows, 'amount', 'campaign');

    $amounts === null
        ? expect($read)->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse))
        : expect($read())->toBe($amounts);
})->with([
    'a list' => [fn (): array => [trafficJunkyRow(555, 1.5, 3, '900'), trafficJunkyRow(556, 0, 0, '0')], [555 => '1.50000000', 556 => '0.00000000']],
    'by campaign' => [fn (): array => ['555' => trafficJunkyRow(555, 1.5, 3, '900')], [555 => '1.50000000']],
    'a day without spend' => [[], []],
    'one campaign, as the file draws it' => [fn (): array => trafficJunkyRow(555, 1.5, 3, '900'), [555 => '1.50000000']],
    'a message' => [['code' => 400, 'message' => 'Bad dates'], null],
    'no campaign' => [fn (): array => [['campaign_id' => 555, ...array_diff_key(trafficJunkyRow(555, 1.5, 3, '900'), ['campaignId' => true])]], null],
    'no cost' => [fn (): array => [array_diff_key(trafficJunkyRow(555, 1.5, 3, '900'), ['cost' => true])], null],
    'a campaign in two parts' => [fn (): array => [trafficJunkyRow(555, 1.5, 3, '900'), trafficJunkyRow(555, 2, 3, '900')], null],
]);

it('reads the campaigns past the first hundred, a day’s rows from the last one of the page before', function () {
    trafficJunky(
        fn (): array => array_map(fn (int $id): array => trafficJunkyRow($id, 0.1, 1, '10'), range(1, 150)),
        ['bid' => array_map(trafficJunkyCampaign(...), range(1, 150))],
    );
    $session = new ConnectorSession(['api_token' => 't']);

    $report = trafficJunkyConnector()->spendForDay($session, '2026-11-16', array_map('strval', range(1, 150)));

    expect(array_column($report->rows, 'campaign'))->toBe(array_map('strval', range(1, 150)))
        ->and(collect(Http::recorded())->map(fn (array $pair): int => (int) ($pair[0]->data()['offset'] ?? 1))->all())->toBe([1, 100])
        ->and(trafficJunkyConnector()->campaigns($session, ['150'])[0]->id)->toBe('150');
});

it('takes no day for whole when its pages aren’t counted as documented', function (int $given) {
    $page = array_map(fn (int $id): array => trafficJunkyRow($id, 0.1, 1, '10'), range(1, 100));
    Http::fake(['api.trafficjunky.com/*' => fn (Request $request) => Http::response(isset($request->data()['offset']) ? array_slice($page, 0, $given) : $page)]);

    expect(fn () => trafficJunkyConnector()->spendForDay(new ConnectorSession(['api_token' => 't']), '2026-11-16', ['1']))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
})->with(['nothing past the first' => [0], 'the first given again' => [100]]);

it('stops at a list of campaigns that never ends', function () {
    Http::fake(['api.trafficjunky.com/*' => Http::response(['data' => [trafficJunkyCampaign(555)], 'meta' => ['has_more' => true]])]);

    expect(fn () => trafficJunkyConnector()->campaigns(new ConnectorSession(['api_token' => 't']), ['555']))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
});

it('reads of a campaign what it says, and leaves the rest and a campaign it doesn’t list unsaid', function (array $campaign, array $read) {
    trafficJunky(campaigns: ['deal' => [[...trafficJunkyCampaign(555), ...$campaign]]]);

    $campaigns = trafficJunkyConnector()->campaigns(new ConnectorSession(['api_token' => 't']), ['555', '777']);

    expect($campaigns)->toHaveCount(1)
        ->and((array) $campaigns[0])->toMatchArray(['id' => '555', ...$read]);
})->with([
    'every device, no budget' => [['platform_id' => 1, 'daily_budget' => null], ['devices' => [], 'dailyBudget' => null]],
    'a device it has no name for' => [['platform_id' => 9], ['devices' => null]],
    'a format it has no name for' => [['ad_format_id' => 9], ['format' => null]],
    'a city' => [['targetings' => ['geo' => ['include' => [['country' => 'US', 'region' => 'CA', 'city' => 'Fresno'], ['country' => 'US']]]]], ['countries' => ['US']]],
    'no countries' => [['targetings' => ['geo' => null]], ['countries' => null]],
]);

/** TrafficJunky's connector, as the registry gives it. */
function trafficJunkyConnector(): TrafficJunkyConnector
{
    return app(ConnectorRegistry::class)->connector(TrafficConnector::TrafficJunky);
}

/** A row of `GET /api/campaigns/bids/stats.json`: its impressions are the one figure given as text. */
function trafficJunkyRow(int $campaign, float|int $cost, int $clicks, string $impressions): array
{
    return [
        'campaignId' => $campaign, 'campaignName' => 'Tier 1 native', 'campaignType' => 'Bid', 'spots' => [['spotName' => 'PC Footer', 'spotId' => 11]],
        'dailyBudget' => 250, 'dailyBudgetLeft' => 200, 'status' => 'active', 'clicks' => $clicks, 'impressions' => $impressions, 'CTR' => 0, 'CPM' => 0.5, 'cost' => $cost,
        'conversions' => 0, 'bids' => [['placementId' => 5, 'currentBid' => 0.5, 'countryCode' => 'US']],
    ];
}

/** A campaign of `GET /api/v2/campaigns`. */
function trafficJunkyCampaign(int $id): array
{
    return [
        'id' => $id, 'name' => 'Tier 1 native', 'type' => 'bid', 'status' => 'active', 'platform_id' => 3, 'ad_format_id' => 1, 'optimization_type' => null, 'max_cpm' => 1,
        'sources' => [['id' => 1, 'cpm' => ['US' => 0.01, 'CA' => 0.02]]], 'daily_budget' => 250, 'daily_budget_left' => 200,
        'targetings' => ['geo' => ['include' => [['country' => 'US', 'region' => null, 'city' => null], ['country' => 'CA', 'region' => null, 'city' => null]]]],
    ];
}

/**
 * TrafficJunky as its files describe it: a day's rows, counted from 1, and
 * the campaigns of each type.
 *
 * @param  (Closure(string): list<array<string, mixed>>)|null  $rows  by the day as it is asked for
 * @param  array<string, list<array<string, mixed>>>|null  $campaigns
 */
function trafficJunky(?Closure $rows = null, ?array $campaigns = null): void
{
    $campaigns ??= ['bid' => [trafficJunkyCampaign(1000144181)]];

    Http::fake(['api.trafficjunky.com/api/*' => function (Request $request) use ($rows, $campaigns) {
        $asked = $request->data();
        $list = fn (array $entries): array => ['data' => $entries];

        return Http::response(match (parse_url($request->url(), PHP_URL_PATH)) {
            '/api/member.json' => ['id' => 9, 'username' => 'owner', 'current_balance' => 12.5],
            '/api/campaigns/bids/stats.json' => $asked['startDate'] !== $asked['endDate'] ? ['code' => 400] : array_slice($rows === null ? [] : $rows($asked['startDate']), (int) ($asked['offset'] ?? 1) - 1, (int) $asked['limit']),
            '/api/v2/campaigns' => [...$list(array_slice($campaigns[$asked['type']] ?? [], ((int) $asked['page'] - 1) * 100, 100)), 'meta' => ['current_page' => (int) $asked['page'], 'per_page' => 100, 'has_more' => count($campaigns[$asked['type']] ?? []) > (int) $asked['page'] * 100]],
            '/api/v2/ad-formats' => $list([['id' => 1, 'key' => 'display', 'text' => 'Display'], ['id' => 3, 'key' => 'pop', 'text' => 'Pop']]),
            '/api/v2/platforms' => $list([['id' => 1, 'key' => 'all', 'text' => 'All'], ['id' => 2, 'key' => 'desktop', 'text' => 'Desktop'], ['id' => 3, 'key' => 'mobile', 'text' => 'Mobile']]),
        });
    }]);
}
