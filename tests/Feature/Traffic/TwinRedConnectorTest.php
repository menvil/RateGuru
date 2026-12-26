<?php

use App\Actions\Traffic\SyncTrafficNetworkAction;
use App\Enums\TrafficConnectionStatus;
use App\Enums\TrafficConnector;
use App\Enums\TrafficConnectorFailure;
use App\Models\TrafficApiConnection;
use App\Models\TrafficCampaign;
use App\Models\TrafficSource;
use App\Models\TrafficSpendDay;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorSession;
use App\Services\Traffic\Connectors\TwinRedConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * TwinRed answers here as its API file shows it (OpenAPI 1.0, read in its
 * panel on 26 December 2026): a session of an hour, a report's rows bare in a
 * list with their `dimensions` and `measures`, costs as numbers there and
 * other money as text.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['client_id' => 'id', 'client_secret' => 'secret', 'advertiser_id' => '1234']);
    $this->connector = new TwinRedConnector;
});

afterEach(function () {
    // Nothing is ever changed there: all that is sent is the key, for a session.
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET' && ! str_ends_with($request->url(), '/api/v1/oauth2/token'));
});

it('reads a turn: each day by campaign and site, held to what each campaign cost, and what the campaigns are', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::TwinRed, 'preset_key' => 'twinred', 'link_params' => config('traffic_presets.presets.twinred.link_params')]);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::TwinRed, 'credentials' => $this->session->credentials(), 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '55', 'name' => null, 'countries' => ['US']]);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => 'a click made up']);
    // Campaign 7 is of the same account, sent elsewhere.
    twinRed([twinRedCampaign(), twinRedCampaign(['id' => 7])], ['2026-11-16' => [55 => ['somesite.com' => 1.25, '' => 0.5], 7 => ['somesite.com' => 4]]]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 12:10:00')
        ->and(TrafficSpendDay::query()->orderByDesc('amount')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '2026-11-16', 'somesite.com', '', '1.25000000', 12, 1200],
            // Traffic of no known site still cost the campaign its money.
            [$campaign->id, '2026-11-16', '', '', '0.50000000', 12, 1200],
        ])
        ->and($campaign->fresh())->name->toBe('Demo Campaign')->format->toBe('Popunder')->countries->toBe(['US'])
        ->bid_model->toBe('cpm')->bid_mobile->toBe('1.500000')->bid_desktop->toBe('1.500000')->daily_budget->toBe('50.00');

    // The session, two reports for each of two days, the campaigns.
    Http::assertSentCount(6);
});

it('signs in once an hour, with the ID and the secret in the header and in the body', function () {
    twinRed([]);
    $signIns = fn (): int => Http::recorded(fn (Request $request): bool => $request->method() === 'POST' && $request->isForm()
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('id:secret'))
        && $request->data() === ['grant_type' => 'client_credentials', 'client_id' => 'id', 'client_secret' => 'secret'])->count();

    expect($this->connector->verify($this->session))->label->toBe('TwinRed account')->currency->toBe('USD');
    $this->travel(58)->minutes();
    $this->connector->verify($this->session);
    expect($signIns())->toBe(1);
    $this->travel(2)->minutes();
    $this->connector->verify($this->session);
    expect($signIns())->toBe(2);
});

it('says a key TwinRed won’t take is refused, and so is an advertiser’s number it doesn’t know', function (string $refusing, int $status, TrafficConnectorFailure $failure) {
    twinRed([]);
    $this->connector->verify($this->session);
    Http::swap(new Factory);
    Http::fake([$refusing => Http::response(['message' => 'No'], $status)]);
    $session = $refusing === '*/oauth2/token' ? new ConnectorSession(['client_id' => 'id', 'client_secret' => 'wrong', 'advertiser_id' => '1234']) : $this->session;

    expect(fn () => $this->connector->verify($session))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
})->with([
    'a key it doesn’t know' => ['*/oauth2/token', 401, TrafficConnectorFailure::Auth],
    'the same, as OAuth has it' => ['*/oauth2/token', 400, TrafficConnectorFailure::Auth],
    'a number that is none' => ['*/advertisers/1234/balance', 400, TrafficConnectorFailure::Auth],
    'a number of no advertiser' => ['*/advertisers/1234/balance', 404, TrafficConnectorFailure::Auth],
    'down' => ['*/advertisers/1234/balance', 500, TrafficConnectorFailure::Unavailable],
]);

it('takes a day without rows for one without spend, and a day for whole only once its sites add up to it', function () {
    twinRed([], ['2026-11-16' => [55 => ['somesite.com' => 1.25]]], costOf: [55 => 2]);

    expect($this->connector->spendForDay($this->session, '2026-11-15', ['55']))->rows->toBe([])->complete->toBeTrue()
        ->and($this->connector->spendForDay($this->session, '2026-11-16', ['55']))->complete->toBeFalse()
        ->rows->toHaveCount(2)->rows->{1}->toMatchArray(['site' => '', 'amount' => '0.75000000']);
});

it('reads nothing from an answer that isn’t the one documented', function (array $answer) {
    twinRed([]);
    $this->connector->verify($this->session);
    Http::swap(new Factory);
    Http::fake(['*/stats/advertisers/1234*' => Http::response($answer)]);

    expect(fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['55']))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
})->with([
    'a message' => [['message' => 'Come back later']],
    'no dimensions' => [[['measures' => ['cost' => 1, 'clicks' => 1, 'impressions' => 1]]]],
    'one dimension of the two' => [[['dimensions' => ['campaign_id' => '55'], 'measures' => ['cost' => 1, 'clicks' => 1, 'impressions' => 1]]]],
    'the campaign by its name' => [[['dimensions' => ['campaign' => 'Demo Campaign', 'source_site' => 'somesite.com'], 'measures' => ['cost' => 1, 'clicks' => 1, 'impressions' => 1]]]],
    'no cost' => [[['dimensions' => ['campaign_id' => '55', 'source_site' => 'somesite.com'], 'measures' => ['clicks' => 1, 'impressions' => 1]]]],
]);

it('reads of a campaign what it says of itself, leaving out one the account doesn’t have', function (array $says, array $expected) {
    twinRed([twinRedCampaign($says)]);

    expect(array_map(fn ($campaign): array => [$campaign->id, $campaign->format, $campaign->bidModel, $campaign->bidMobile, $campaign->dailyBudget], $this->connector->campaigns($this->session, ['404', '55'])))->toBe([['55', ...$expected]]);
})->with([
    'a click’s price, caps on other things' => [['formats' => ['banner', 'slider'], 'bid' => ['type' => 'cpc', 'price' => '0.05'], 'caps' => [['type' => 'impressions', 'interval' => 'day', 'value' => '9000'], ['type' => 'budget', 'interval' => 'month', 'value' => '900.00']]], ['Banner, Video slider', 'click', '0.050000', '0.00']],
    'a price for a conversion, no format' => [['formats' => [], 'bid' => ['type' => 'cpa', 'price' => '5.00']], [null, null, null, '50.00']],
]);

it('says the campaigns can’t be read, and no more, where the key is good for the statistics alone', function (mixed $answer, int $status, TrafficConnectorFailure $failure) {
    twinRed([]);
    $this->connector->verify($this->session);
    Http::swap(new Factory);
    Http::fake(['*/advertisers/1234/campaigns' => Http::response($answer, $status)]);

    expect(fn () => $this->connector->campaigns($this->session, ['55']))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
})->with([
    'closed to it' => [['message' => 'Forbidden'], 403, TrafficConnectorFailure::Rejected],
    'a campaign without its caps' => [[['caps' => null] + twinRedCampaign()], 200, TrafficConnectorFailure::UnexpectedResponse],
]);

/** A campaign of `GET /advertisers/{advertiserID}/campaigns`, as the file shows one. */
function twinRedCampaign(array $says = []): array
{
    return [
        'id' => 55, 'name' => 'Demo Campaign', 'schedule' => ['start_date' => '2026-01-01', 'end_date' => null], 'formats' => ['popunder'], 'status' => 'active',
        'bid' => ['type' => 'cpm', 'price' => '1.50'], 'price_type' => 'dynamic', 'budget_distribution' => 'even',
        'caps' => [['type' => 'budget', 'interval' => 'hour', 'value' => '5.00'], ['type' => 'budget', 'interval' => 'day', 'value' => '50.00']],
        'frequency_caps' => [['interval' => 'day', 'interval_duration' => 1, 'limit' => 3]], ...$says,
    ];
}

/**
 * TwinRed for advertiser 1234: its campaigns, and what each spent on every
 * site, by day.
 *
 * @param  list<array<string, mixed>>  $campaigns
 * @param  array<string, array<int, array<string, float|int>>>  $spent  by day, campaign and site
 * @param  array<int, float|int>  $costOf  what a campaign cost, where its sites don't add up to it
 */
function twinRed(array $campaigns, array $spent = [], array $costOf = []): void
{
    Http::fake(['control.twinred.com/api/v1/*' => function (Request $request) use ($campaigns, $spent, $costOf) {
        $path = str_replace('/api/v1', '', (string) parse_url($request->url(), PHP_URL_PATH));

        if ($path === '/oauth2/token') {
            return Http::response(['access_token' => 'eyJhbGciOiJIUzI1NiJ9', 'token_type' => 'bearer', 'expires_in' => 3600]);
        }

        if (! $request->hasHeader('Authorization', 'Bearer eyJhbGciOiJIUzI1NiJ9')) {
            return Http::response(['message' => 'Unauthorized'], 401);
        }

        $row = fn (array $dimensions, float|int $cost): array => ['id' => '234', 'dimensions' => $dimensions, 'measures' => ['impressions' => 1200, 'views' => 1100, 'clicks' => 12, 'ecpm' => 0.58, 'conversions' => 0, 'cost' => $cost, 'conversion_value' => 0]];
        $reported = function (string $query) use ($spent, $costOf, $row): ?array {
            if (preg_match('/^dimensions=campaign_id(&dimensions=source_site)?&startDate=([\d-]+)&endDate=\2$/', $query, $asked) !== 1) {
                return null;
            }

            $rows = [];

            foreach ($spent[$asked[2]] ?? [] as $campaign => $sites) {
                $rows = [...$rows, ...($asked[1] === ''
                    ? [$row(['campaign_id' => (string) $campaign], $costOf[$campaign] ?? array_sum($sites))]
                    : array_map(fn (string $site): array => $row(['campaign_id' => (string) $campaign, 'source_site' => $site], $sites[$site]), array_keys($sites)))];
            }

            return $rows;
        };

        return match ($path) {
            '/advertisers/1234/balance' => Http::response(['balance' => '1000.00', 'live_spend' => '1.00', 'out_of_funds_amount' => '0.00', 'available_spend' => '999.00']),
            '/advertisers/1234/campaigns' => Http::response($campaigns),
            '/stats/advertisers/1234' => Http::response($reported((string) parse_url($request->url(), PHP_URL_QUERY)) ?? ['message' => 'Invalid'], $reported((string) parse_url($request->url(), PHP_URL_QUERY)) === null ? 400 : 200),
            default => Http::response(['message' => 'Not found'], 404),
        };
    }]);
}
