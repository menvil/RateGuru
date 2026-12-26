<?php

use App\Actions\Traffic\SyncTrafficNetworkAction;
use App\Enums\TrafficConnectionStatus;
use App\Enums\TrafficConnector;
use App\Enums\TrafficConnectorFailure;
use App\Models\TrafficApiConnection;
use App\Models\TrafficCampaign;
use App\Models\TrafficSource;
use App\Models\TrafficSpendDay;
use App\Services\Traffic\Connectors\ClickAdillaConnector;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorSession;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * ClickAdilla answers here as its API file shows it (OpenAPI 2.7.1, read in
 * its panel on 26 December 2026): everything under `data`, statistics by one
 * thing at a time, campaigns fifteen a page with `meta`. Onclicka is taken to
 * answer the same at an address of its own.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['api_token' => 't']);
    $this->connector = new ClickAdillaConnector('https://core.clickadilla.com/api/v1');
});

afterEach(function () {
    // Nothing is ever changed there.
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
});

it('reads a turn of either network at its own address: each day’s campaigns, by site those that cost something, and what they are', function (TrafficConnector $network, string $host) {
    $source = TrafficSource::factory()->create(['connector' => $network, 'preset_key' => $network->value, 'link_params' => config("traffic_presets.presets.{$network->value}.link_params")]);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => $network, 'credentials' => ['api_token' => 't'], 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '50', 'name' => null, 'countries' => ['US']]);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => 'a click made up']);
    // Campaign 7 is of the same account, sent elsewhere.
    clickAdilla([clickAdillaCampaign()], ['2026-11-16' => [50 => ['cats.example.com' => 1.25, '' => 0.5], 7 => ['dogs.example.com' => 4]]], $host);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 12:15:00')
        ->and(TrafficSpendDay::query()->orderByDesc('amount')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '2026-11-16', 'cats.example.com', '', '1.25000000', 30, 60],
            // Traffic of no known site still cost the campaign its money.
            [$campaign->id, '2026-11-16', '', '', '0.50000000', 30, 60],
        ])
        ->and($campaign->fresh())->name->toBe('EU popunder')->format->toBe('Popunder')->countries->toBe(['US'])
        ->bid_model->toBe('cpm')->bid_mobile->toBe('3.700000')->bid_desktop->toBe('3.700000')->daily_budget->toBe('25.00');

    // Two days' campaigns, one campaign's sites, one page of campaigns.
    Http::assertSentCount(4);
})->with([
    [TrafficConnector::ClickAdilla, 'core.clickadilla.com'],
    [TrafficConnector::Onclicka, 'core.onclicka.com'],
]);

it('names the account a token opens, and says one it won’t take is refused', function () {
    clickAdilla([]);

    expect($this->connector->verify($this->session))->label->toBe('ads@example.com')->currency->toBe('USD')
        ->and(fn () => $this->connector->verify(new ConnectorSession(['api_token' => 'another'])))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::Auth));
});

it('takes a day without rows for one without spend, and a day for whole only once its sites add up to it', function () {
    clickAdilla([], ['2026-11-16' => [50 => ['cats.example.com' => 1.25]]], costOf: [50 => 2]);

    expect($this->connector->spendForDay($this->session, '2026-11-15', ['50']))->rows->toBe([])->complete->toBeTrue()
        ->and($this->connector->spendForDay($this->session, '2026-11-16', ['50']))->complete->toBeFalse()
        ->rows->toHaveCount(2)->rows->{1}->toMatchArray(['site' => '', 'amount' => '0.75000000']);
});

it('reads nothing from an answer that isn’t the one documented', function (array $byCampaign, array $bySite) {
    Http::fake(['*group=campaign*' => Http::response($byCampaign), '*group=site*' => Http::response($bySite)]);

    expect(fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['50']))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
})->with([
    'no rows' => [['message' => 'Come back later'], []],
    'the days, by which it groups when it knows no other' => [['data' => [['date' => '2026-11-16', 'cost' => 2]]], []],
    'a campaign without its cost' => [['data' => [['campaign_id' => 50]]], []],
    'sites that name none' => [['data' => [['campaign_id' => 50, 'cost' => 2]]], ['data' => [['cost' => 2, 'clicks' => 1, 'impressions' => 2]]]],
    'a site without its cost' => [['data' => [['campaign_id' => 50, 'cost' => 2]]], ['data' => [['site' => 'cats.example.com', 'clicks' => 1, 'impressions' => 2]]]],
]);

it('looks for the campaigns page by page until it has them, and leaves out those the account doesn’t have', function () {
    clickAdilla(array_map(fn (int $id): array => clickAdillaCampaign(['id' => $id]), range(1, 40)));
    $pages = fn (): int => Http::recorded()->count();

    expect(array_column($this->connector->campaigns($this->session, ['3', '20', 'a click made up']), 'id'))->toBe(['3', '20'])
        ->and($pages())->toBe(2)
        ->and(array_column($this->connector->campaigns($this->session, ['40', '404']), 'id'))->toBe(['40'])
        ->and($pages())->toBe(5)
        ->and($this->connector->campaigns($this->session, ['a click made up']))->toBe([])
        ->and($pages())->toBe(5);
});

it('reads of a campaign what it says of itself', function (array $says, array $expected) {
    clickAdilla([clickAdillaCampaign($says)]);
    $campaign = $this->connector->campaigns($this->session, ['50'])[0];

    expect([$campaign->format, $campaign->bidModel, $campaign->bidMobile, $campaign->dailyBudget])->toBe($expected);
})->with([
    'a click’s price, no limit' => [['ad_format' => 'web-push', 'pricing_model' => 'cpc', 'price' => 0.02, 'daily_money_limit' => null], ['Push', 'click', '0.020000', '0.00']],
    'a price for an action, a format of another name' => [['ad_format' => 'hologram', 'pricing_model' => 'cpa', 'price' => 5], [null, null, null, '25.00']],
    'no price of its own' => [['price' => null], ['Popunder', null, null, '25.00']],
]);

it('says the campaigns can’t be read, and no more, where the token is good for the statistics alone', function (mixed $answer, int $status, TrafficConnectorFailure $failure) {
    Http::fake(['*' => Http::response($answer, $status)]);

    expect(fn () => $this->connector->campaigns($this->session, ['50']))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
})->with([
    'closed to it' => [['message' => 'Forbidden'], 403, TrafficConnectorFailure::Rejected],
    'pages not counted' => [['data' => []], 200, TrafficConnectorFailure::UnexpectedResponse],
    'pages without end' => [['data' => [], 'meta' => ['current_page' => 1, 'last_page' => 4000]], 200, TrafficConnectorFailure::UnexpectedResponse],
]);

/** A campaign of `GET /campaigns`, as the file shows one. */
function clickAdillaCampaign(array $says = []): array
{
    return [
        'id' => 50, 'name' => 'EU popunder', 'status' => 'active', 'ad_format' => 'popunder', 'ad_format_id' => 2, 'ad_type_id' => 1, 'active_from' => '2026-10-01T00:00:00+00:00', 'active_to' => null,
        'price' => 3.7, 'pricing_model' => 'cpm', 'limit_type' => 'money', 'daily_click_limit' => null, 'daily_impression_limit' => null, 'daily_money_limit' => 25,
        'created_at' => '2026-09-13T13:28:13+00:00', 'updated_at' => '2026-09-25T09:58:31+00:00', 'deleted_at' => null, ...$says,
    ];
}

/**
 * The network for the token "t": its campaigns, and what each spent on every
 * site, by day.
 *
 * @param  list<array<string, mixed>>  $campaigns
 * @param  array<string, array<int, array<string, float|int>>>  $spent  by day, campaign and site
 * @param  array<int, float|int>  $costOf  what a campaign cost, where its sites don't add up to it
 */
function clickAdilla(array $campaigns, array $spent = [], string $host = 'core.clickadilla.com', array $costOf = []): void
{
    Http::fake(["{$host}/api/v1/*" => function (Request $request) use ($campaigns, $spent, $costOf) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $asked);
        $day = ($asked['start_date'] ?? '') === ($asked['end_date'] ?? '') ? $spent[$asked['start_date'] ?? ''] ?? [] : [];
        $figures = fn (float|int $cost): array => ['impressions' => 60, 'clicks' => 30, 'cost' => $cost, 'ctr' => 50];

        return match (true) {
            ! $request->hasHeader('Authorization', 'Bearer t') => Http::response(['message' => 'Unauthenticated.'], 401),
            str_ends_with($request->url(), '/profile') => Http::response(['data' => ['name' => 'Ads', 'email' => 'ads@example.com', 'balance' => 100.5, 'reserved_balance' => 0, 'postback_endpoint' => '']]),
            isset($asked['page']) => Http::response([
                'data' => array_slice($campaigns, 15 * ($asked['page'] - 1), 15),
                'meta' => ['current_page' => (int) $asked['page'], 'last_page' => max(1, (int) ceil(count($campaigns) / 15)), 'per_page' => 15, 'total' => count($campaigns)],
            ]),
            $asked['group'] === 'campaign' => Http::response(['data' => array_map(fn (int $id): array => ['campaign_id' => $id, 'campaign' => 'EU popunder', ...$figures($costOf[$id] ?? array_sum($day[$id]))], array_keys($day))]),
            $asked['group'] === 'site' && count($asked['campaigns']) === 1 => Http::response(['data' => array_map(fn (string $site): array => ['site' => $site, ...$figures($day[$asked['campaigns'][0]][$site])], array_keys($day[$asked['campaigns'][0]] ?? []))]),
            default => Http::response(['code' => 404, 'message' => 'error message'], 404),
        };
    }]);
}
