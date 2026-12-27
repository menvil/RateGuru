<?php

use App\Actions\Traffic\ConnectTrafficApiAction;
use App\Actions\Traffic\SyncTrafficNetworkAction;
use App\Enums\TrafficConnectionStatus;
use App\Enums\TrafficConnector;
use App\Enums\TrafficConnectorFailure;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Models\TrafficApiConnection;
use App\Models\TrafficCampaign;
use App\Models\TrafficSource;
use App\Models\TrafficSpendDay;
use App\Models\User;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorRegistry;
use App\Services\Traffic\Connectors\ConnectorSession;
use App\Services\Traffic\Connectors\JuicyAdsConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * JuicyAds answers here as its documentation shows it
 * (https://api.juicyads.com/docs/v1.txt, read 25 December 2026): every figure
 * as text, the key in the address, a refusal as a code and a message.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
});

it('reads a day’s spend by campaign and site, and what the campaigns are, leaving out those that are no popunders of the account', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::JuicyAds, 'reporting_timezone' => 'America/New_York']);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::JuicyAds, 'credentials' => ['api_key' => 'k'], 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '12345', 'name' => null, 'bid_mobile' => '0.500000']);
    $banner = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '777', 'name' => null]);
    juicyAds([juicyAdsCampaign()], ['12345' => ['2026-11-16' => ['101' => ['1.2500', '4000'], '102' => ['0.0400', '90']]]]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->and(TrafficSpendDay::query()->orderBy('site_ref')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '2026-11-16', '101', '', '1.25000000', null, 4000],
            [$campaign->id, '2026-11-16', '102', '', '0.04000000', null, 90],
        ])
        ->and($campaign->fresh())->name->toBe('US popunder')->format->toBe('Popunder')->countries->toBe(['US'])->bid_mobile->toBe('0.500000')
        ->and($banner->fresh()->synced_at)->toBeNull();

    // The list once a turn, a call for each day, and one for its sites on the day it spent.
    Http::assertSentCount(4);
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
});

it('takes a key JuicyAds knows, and refuses one it doesn’t', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::JuicyAds]);
    $connect = fn (string $key): TrafficApiConnection => app(ConnectTrafficApiAction::class)->connect(User::factory()->admin()->create(), $source, ['api_key' => $key]);
    juicyAds([juicyAdsCampaign()]);

    expect($connect('k')->account_label)->toBe('JuicyAds account')
        ->and(fn () => $connect('another'))->toThrow(CannotManageTrafficException::class, TrafficConnectorFailure::Auth->message());
});

it('takes a day without rows for one without spend, and a day for whole only once its sites add up to it', function () {
    juicyAds([juicyAdsCampaign()], ['12345' => ['2026-11-16' => ['101' => ['1.2500', '4000']]]], ['2026-11-16' => '2.0000']);
    $day = fn (string $day) => juicyAdsConnector()->spendForDay(new ConnectorSession(['api_key' => 'k']), $day, ['12345']);

    expect($day('2026-11-15'))->rows->toBe([])->complete->toBeTrue()
        ->and($day('2026-11-16'))->rows->toHaveCount(2)->complete->toBeFalse();
});

it('reads nothing from an answer that isn’t the one documented', function (array $byDay, array $bySite) {
    Http::fake([
        'api.juicyads.com/campaigns/popunders/k' => Http::response([juicyAdsCampaign()]),
        'api.juicyads.com/*/site' => Http::response($bySite),
        'api.juicyads.com/*' => Http::response($byDay),
    ]);

    expect(fn () => juicyAdsConnector()->spendForDay(new ConnectorSession(['api_key' => 'k']), '2026-11-16', ['12345']))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
})->with([
    'a message' => [['code' => 429, 'message' => 'Come back later'], []],
    'another day' => [[['thedate' => '2026-11-15', 'spend' => '1.2500', 'imps' => '4000']], []],
    'no cost' => [[['thedate' => '2026-11-16', 'imps' => '4000']], []],
    'a site without its cost' => [[['thedate' => '2026-11-16', 'spend' => '1.2500', 'imps' => '4000']], [['site_id' => '101', 'imps' => '4000']]],
    'a site without its ID' => [[['thedate' => '2026-11-16', 'spend' => '1.2500', 'imps' => '4000']], [['spend' => '1.2500', 'imps' => '4000']]],
]);

it('knows a campaign’s countries only where they are written as codes', function (mixed $accepted, ?array $countries) {
    juicyAds([['accepted_countries' => $accepted, 'campaign_name' => null] + juicyAdsCampaign()]);

    expect(juicyAdsConnector()->campaigns(new ConnectorSession(['api_key' => 'k']), ['12345'])[0])->countries->toBe($countries)->name->toBeNull();
})->with([
    'several' => ['US, ca', ['US', 'CA']],
    'every one' => [null, []],
    'in words' => ['United States', null],
]);

/** JuicyAds' connector, as the registry gives it: one for each turn. */
function juicyAdsConnector(): JuicyAdsConnector
{
    return app(ConnectorRegistry::class)->connector(TrafficConnector::JuicyAds);
}

/** A campaign of `GET /campaigns/popunders/{token}`, as the documentation shows one. */
function juicyAdsCampaign(): array
{
    return [
        'id' => '12345', 'campaign_name' => 'US popunder', 'buyer_id' => '1234', 'accepted_countries' => 'US', 'daily_max' => null, 'daily_max_reached' => '0', 'url' => 'https://www.test.com',
        'amount' => '0.0012', 'throttle' => '100', 'active' => '1', 'suspend' => '0', 'hide_campaign' => null, 'lockdate' => '0000-00-00', 'last_active' => null, 'last_modified' => null,
    ];
}

/**
 * JuicyAds as its documentation describes it, for the key "k": its popunder
 * campaigns, and what each site cost and showed, by campaign and day.
 *
 * @param  list<array<string, mixed>>  $campaigns
 * @param  array<string, array<string, array<string, array{0: string, 1: string}>>>  $spent
 * @param  array<string, string>  $costOf  what a day cost, where its sites don't add up to it
 */
function juicyAds(array $campaigns, array $spent = [], array $costOf = []): void
{
    Http::fake(['api.juicyads.com/*' => function (Request $request) use ($campaigns, $spent, $costOf) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        if (! in_array('k', explode('/', $path), true)) {
            return Http::response(['code' => 401, 'message' => 'Unauthorized'], 401);
        }

        if ($path === '/campaigns/popunders/k') {
            return Http::response($campaigns);
        }

        if (preg_match('#^/statistics/popunders/advertiser/k/(\d+)/([\d-]+)/([\d-]+)(/site)?$#', $path, $asked) !== 1 || ! in_array($asked[1], array_column($campaigns, 'id'), true) || $asked[2] !== $asked[3]) {
            return Http::response(['code' => 404, 'message' => 'Page not found'], 404);
        }

        $sites = $spent[$asked[1]][$asked[2]] ?? [];

        return Http::response(match (true) {
            $sites === [] => [],
            isset($asked[4]) => array_map(fn (int|string $site): array => ['site_id' => (string) $site, 'spend' => $sites[$site][0], 'imps' => $sites[$site][1]], array_keys($sites)),
            default => [['thedate' => $asked[2], 'spend' => $costOf[$asked[2]] ?? (string) array_sum(array_column($sites, 0)), 'imps' => (string) array_sum(array_column($sites, 1))]],
        });
    }]);
}
