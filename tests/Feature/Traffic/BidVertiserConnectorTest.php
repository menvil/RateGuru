<?php

use App\Actions\Traffic\SyncTrafficNetworkAction;
use App\Enums\TrafficConnectionStatus;
use App\Enums\TrafficConnector;
use App\Enums\TrafficConnectorFailure;
use App\Models\TrafficApiConnection;
use App\Models\TrafficCampaign;
use App\Models\TrafficSource;
use App\Models\TrafficSpendDay;
use App\Services\Traffic\Connectors\BidVertiserConnector;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorSession;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * BidVertiser answers here as its API file says it does
 * (https://api.swaggerhub.com/apis/BidVertiser/Advertisers/2.5-oas3), the
 * report's CAMPAGINS spelled as there; and refuses as it does without a key,
 * with HTTP 200.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['api_key' => 'k']);
    $this->connector = new BidVertiserConnector;
});

it('reads a day a turn by campaign, so that no report is asked for twice within the hour, and what the campaigns are', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::BidVertiser, 'preset_key' => 'bidvertiser', 'link_params' => config('traffic_presets.presets.bidvertiser.link_params')]);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::BidVertiser, 'credentials' => ['api_key' => 'k'], 'backfill_cursor' => null, 'day_turn' => 1]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null, 'countries' => ['US']]);
    bidVertiser([bidVertiserCampaign(), bidVertiserCampaign(['ID' => '999'])], ['11/16/2026' => [555 => [1.25, 40], 999 => [4, 90]], '11/17/2026' => [555 => [0.5, 10]]]);

    $reports = fn (): array => Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'REPORTS'))->map(fn (array $pair): array => $pair[0]->data())->values()->all();

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($reports())->toBe([['START_DATE' => '11/16/2026', 'END_DATE' => '11/16/2026']])
        ->and($connection->fresh()->next_sync_at->toDateTimeString())->toBe('2026-11-17 13:05:00');

    $this->travel(65)->minutes();
    app(SyncTrafficNetworkAction::class)->handle($connection->fresh(), CarbonImmutable::now());

    expect($reports()[1])->toBe(['START_DATE' => '11/17/2026', 'END_DATE' => '11/17/2026'])
        ->and($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->and(TrafficSpendDay::query()->orderBy('network_day')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '2026-11-16', '', '', '1.25000000', 40, null],
            [$campaign->id, '2026-11-17', '', '', '0.50000000', 10, null],
        ])
        ->and($campaign->fresh())->name->toBe('US adult popunder')->format->toBe('Popunder')->countries->toBe(['US'])->devices->toBe(['mobile'])
        ->bid_model->toBe('click')->bid_mobile->toBe('0.002000')->daily_budget->toBe('50.00');
    // Two calls a turn, and nothing changed there.
    Http::assertSentCount(4);
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET' && ! str_ends_with($request->url(), '/0/REPORTS/'));
});

it('takes a day without campaigns for one without spend, and an answer of another shape for no report', function (array $results, bool $read) {
    Http::fake(['*/0/REPORTS/' => Http::response(['BDV_API' => ['API TYPE' => 'REPORTS', 'ACCOUNT ID' => '77', 'RESULTS' => $results]])]);
    $day = fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['555']);

    $read
        ? expect($day())->rows->toBe([])->complete->toBeTrue()
        : expect($day)->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
})->with([
    'none' => [['CAMPAGINS' => []], true],
    'spelled as elsewhere in the file' => [['CAMPAIGNS' => []], true],
    'no list of them' => [[], false],
    'a campaign without its ID' => [['CAMPAGINS' => [['COST' => ['AMOUNT' => 1, 'UNITS' => 'USD'], 'VISITS' => 1]]], false],
    'one without its cost' => [['CAMPAGINS' => [['ID' => 555, 'VISITS' => 1]]], false],
    'a cost without its unit' => [['CAMPAGINS' => [['ID' => 555, 'COST' => ['AMOUNT' => 1], 'VISITS' => 1]]], false],
]);

it('names the account, and refuses one whose balance isn’t in dollars', function () {
    Http::fake(['*/BALANCE/' => Http::sequence()
        ->push(['BDV_API' => ['API TYPE' => 'BALANCE', 'ACCOUNT ID' => '77', 'RESULTS' => ['BALANCE' => ['AMOUNT' => 100, 'UNITS' => 'USD']]]])
        ->push(['BDV_API' => ['API TYPE' => 'BALANCE', 'ACCOUNT ID' => '77', 'RESULTS' => ['BALANCE' => ['AMOUNT' => 100, 'UNITS' => 'EUR']]]])]);

    expect($this->connector->verify($this->session))->label->toBe('BidVertiser account 77')->currency->toBe('USD')
        ->and(fn () => $this->connector->verify($this->session))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::Currency));
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('api_key', 'k'));
});

it('tells a refused key from a limit reached by the words of the answer', function (int $status, array $refusal, TrafficConnectorFailure $spend, TrafficConnectorFailure $verify) {
    Http::fake(['*' => Http::response(['BDV_API' => $refusal], $status)]);

    expect(fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['555']))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($spend))
        ->and(fn () => $this->connector->verify($this->session))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($verify));
})->with([
    'no key, as it answers today' => [200, ['ERROR' => ['ACTION' => 'BALANCE', 'NOTE' => 'Missing Headers', 'ADVICE' => '', 'ID' => 1]], TrafficConnectorFailure::Auth, TrafficConnectorFailure::Auth],
    'a limit' => [200, ['ERROR' => ['NOTE' => 'Reports are limited to 1 type of report per 1 hour per campaign', 'ID' => 9]], TrafficConnectorFailure::RateLimited, TrafficConnectorFailure::RateLimited],
    'a limit, refused as the file says' => [403, ['ID' => 9, 'NOTE' => 'Token calls exceeded'], TrafficConnectorFailure::RateLimited, TrafficConnectorFailure::RateLimited],
    'words it doesn’t know' => [200, ['ERROR' => ['NOTE' => 'Access denied', 'ID' => 3]], TrafficConnectorFailure::Rejected, TrafficConnectorFailure::Auth],
]);

it('reads a budget of nought, which is no limit, and nothing it has no word for', function () {
    bidVertiser([bidVertiserCampaign(['AD' => ['MEDIA' => 'TABLET', 'SOURCE' => 'PORN', 'TYPE' => 'VIDEO'], 'DAILY BUDGET' => ['AMOUNT' => 0, 'UNITS' => 'USD']])]);

    expect($this->connector->campaigns($this->session, ['555', '404']))->toHaveCount(1)
        ->{0}->dailyBudget->toBe('0.00')->{0}->devices->toBeNull()->{0}->format->toBeNull();
});

/** A campaign of `GET /CAMPAIGNS/`, as the file lists its fields. */
function bidVertiserCampaign(array $says = []): array
{
    return [
        'ID' => '555', 'NAME' => 'US adult popunder', 'AD' => ['MEDIA' => 'MOBILE', 'SOURCE' => 'PORN', 'TYPE' => 'POP-UNDER'],
        'STATUS' => [['DAY_PARTING' => false, 'ID' => 1, 'NOTE' => 'RUNNING']], 'EDITORIAL_REVIEW' => ['RESULT' => 'APPROVED'], 'URL' => 'https://rateguru.test/',
        'BID' => ['AMOUNT' => 0.002, 'UNITS' => 'USD'], 'DAILY BUDGET' => ['AMOUNT' => 50, 'UNITS' => 'USD'], ...$says,
    ];
}

/**
 * BidVertiser for the key "k": its campaigns, and what each cost and how many
 * visits it sent, by day.
 *
 * @param  list<array<string, mixed>>  $campaigns
 * @param  array<string, array<int, array{0: float|int, 1: int}>>  $spent
 */
function bidVertiser(array $campaigns, array $spent = []): void
{
    Http::fake(['my.bidvertiser.com/bdv/bidvertiser/api/adv/*' => function (Request $request) use ($campaigns, $spent) {
        $found = $spent[$request->data()['START_DATE'] ?? ''] ?? [];

        return Http::response(['BDV_API' => match (true) {
            ! $request->hasHeader('api_key', 'k') => ['ERROR' => ['ACTION' => 'CAMPAIGNS', 'NOTE' => 'Missing Headers', 'ADVICE' => '', 'ID' => 1]],
            str_ends_with($request->url(), '/CAMPAIGNS/') => ['API TYPE' => 'CAMPAIGNS', 'ACCOUNT ID' => '77', 'ACTION' => 'LIST', 'RESULTS' => ['CAMPAIGNS' => $campaigns]],
            default => ['API TYPE' => 'REPORTS', 'ACCOUNT ID' => '77', 'RESULTS' => ['CAMPAGINS' => array_map(fn (int $id): array => [
                'ID' => $id, 'NAME' => 'US adult popunder', 'COST' => ['AMOUNT' => $found[$id][0], 'UNITS' => 'USD'], 'VISITS' => $found[$id][1], 'REQUESTS' => 9000, 'CTR' => ['AMOUNT' => 0.4, 'UNITS' => '%'],
            ], array_keys($found))]],
        }]);
    }]);
}
