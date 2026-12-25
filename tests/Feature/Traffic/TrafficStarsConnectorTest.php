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
use App\Services\Traffic\Connectors\TrafficStarsConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * TrafficStars answers here as its documentation does
 * (https://docs.trafficstars.com, read 25 December 2026): one breakdown of
 * the statistics a call, a campaign at the top of its own answer and under
 * `response` in a list, "OK" to a change of what it targets.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['api_key' => 'k']);
    $this->connector = new TrafficStarsConnector;
});

afterEach(function () {
    // Never a bid, a budget, a campaign started or paused: what is written is the sites and spots a campaign targets, and nothing beside them.
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET' && match (true) {
        str_ends_with($request->url(), '/v1/auth/token'), str_ends_with($request->url(), '/v2/campaigns/statistics') => $request->method() !== 'POST',
        preg_match('#/v1\.1/campaigns/\d+/targeting/(in|ex)clude/(sites|spots)$#', $request->url()) === 1 => $request->method() !== 'PATCH' || array_keys($request->data()) !== ['ids'],
        default => true,
    });
});

it('reads a turn: a day by campaign, those that cost something by ad spot, what the campaigns say of themselves and whom they block', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::TrafficStars, 'preset_key' => 'trafficstars']);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::TrafficStars, 'credentials' => ['api_key' => 'k'], 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null]);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '556']);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => 'a click made up']);
    $campaigns = [555 => ['disabled_applications' => [40], 'exclude_spots' => [70, 71]], 556 => []];
    $asked = [];
    starsNetwork($campaigns, function (array $body) use (&$asked): array {
        $asked[] = [$body['date_from'], $body['date_to'], $body['group_by'], $body['campaigns'] ?? 'every one'];

        return match (true) {
            $body['date_from'] !== '2026-11-16' => [],
            $body['group_by'] === 'campaign' => [starsRow(555, 1.75, 50, 3400), starsRow(556, 0, 0, 0), starsRow(999, 4, 1, 1)],
            default => [starsRow(70, 1.25, 40, 2500), starsRow(71, 0.5, 10, 900)],
        };
    });

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    $facts = TrafficSpendDay::query()->where('network_day', '2026-11-16')->orderBy('zone_ref')->get();

    expect($asked)->toBe([['2026-11-17', '2026-11-17', 'campaign', 'every one'], ['2026-11-16', '2026-11-16', 'campaign', 'every one'], ['2026-11-16', '2026-11-16', 'spot', [555]]])
        ->and($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->block_lists_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 12:15:00')
        ->and($facts->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '', '70', '1.25000000', 40, 2500],
            [$campaign->id, '', '71', '0.50000000', 10, 900],
        ])
        ->and($campaign->fresh())->name->toBe('Tier 1 popunder')->format->toBe('Popunder')->countries->toBe(['US', 'CA'])
        ->bid_model->toBe('cpm')->bid_mobile->toBe('1.250000')->bid_desktop->toBe('1.250000')->daily_budget->toBe('25.00')
        ->and(TrafficBlock::query()->orderBy('level')->orderBy('ref')->get()->map(fn (TrafficBlock $block): array => [$block->level, $block->ref, $block->method])->all())->toBe([
            [TrafficBlockLevel::Site, '40', TrafficBlockMethod::Panel],
            [TrafficBlockLevel::Zone, '70', TrafficBlockMethod::Panel],
            [TrafficBlockLevel::Zone, '71', TrafficBlockMethod::Panel],
        ]);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PATCH');
});

it('takes a day nothing was spent for one, and an answer of another shape for no report', function (array $answer, bool $read) {
    Http::fake(['*/v1/auth/token' => starsLogin(), '*/v2/campaigns/statistics' => Http::response($answer)]);
    $day = fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['555']);

    $read
        ? expect($day())->complete->toBeTrue()->rows->toBe([])
        : expect($day)->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
})->with([
    'nothing spent' => [['data' => []], true],
    'no rows' => [['message' => 'Come back later'], false],
    'rows of something else' => [['data' => ['a', 'b']], false],
    'no cost' => [['data' => [array_diff_key(starsRow(555, 1, 1, 1), ['costs' => true])]], false],
    'no ID' => [['data' => [array_diff_key(starsRow(555, 1, 1, 1), ['id' => true])]], false],
]);

it('exchanges the key for a session, and takes a key refused there for one refused, whatever way it is', function () {
    $refuses = null;
    $campaigns = [];
    Http::fake(['*/v1/auth/token' => function (Request $request) use (&$refuses) {
        expect($request->data())->toBe(['grant_type' => 'refresh_token', 'refresh_token' => 'k'])->and($request->isForm())->toBeTrue();

        return $refuses === null ? starsLogin() : Http::response(['status' => $refuses, 'error' => 'invalid_grant'], $refuses);
    }]);
    starsNetwork($campaigns);

    expect($this->connector->verify($this->session))->label->toBe('TrafficStars account 1')->currency->toBe('USD')
        ->and($this->session->get('session_token'))->toBe('s1')
        ->and($this->session->get('session_expires_at'))->toBe(now()->addSeconds(36_000 - 60)->toIso8601String());

    foreach ([400, 401, 422] as $refuses) {
        expect(fn () => $this->connector->verify(new ConnectorSession(['api_key' => 'k'])))
            ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::Auth));
    }
});

it('reads a campaign for what it says of itself, and asks for none by an ID that is no number', function (array $says, array $expected) {
    $campaigns = [555 => $says];
    starsNetwork($campaigns);

    $campaign = $this->connector->campaigns($this->session, ['555', '556', 'made-up'])[0];

    expect([$campaign->countries, $campaign->bidModel, $campaign->bidMobile, $campaign->dailyBudget])->toBe($expected);
    expect($this->connector->campaigns($this->session, ['made-up']))->toBe([]);
    // Asked for none by its ID, the list would be of every campaign.
    expect(Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/v1.1/campaigns'))->map(fn (array $pair): string => $pair[0]->url())->values()->all())
        ->toBe(['https://api.trafficstars.com/v1.1/campaigns?id=555&id=556']);
})->with([
    'every country, by the click' => [['countries' => null, 'geo_targets' => [], 'pricing_model' => 'cpc', 'price' => 0.02], [[], 'click', '0.020000', '25.00']],
    'regions of a country, by the action' => [['countries' => [], 'geo_targets' => ['US.1222', 'US.4332'], 'pricing_model' => 'cpa', 'price' => 3], [['US'], null, null, '25.00']],
    'no word of a daily budget' => [['max_daily' => null], [['US', 'CA'], 'cpm', '1.250000', null]],
    'a country it can’t read, and no daily budget' => [['countries' => ['US', 7], 'max_daily' => 0], [null, 'cpm', '1.250000', '0.00']],
]);

it('puts sites and spots on the campaign’s blacklist and takes them off, each by its ID, sending none that is no number', function (TrafficBlockLevel $level, string $list, string $path) {
    $campaigns = [555 => [$list => [7, 8]]];
    starsNetwork($campaigns);

    $result = $this->connector->applyBlockDelta($this->session, '555', $level, ['8', '12', '13', 'cats.example.com'], ['7', '99']);

    // 8 is on it already and 99 isn't: neither is sent.
    expect($result)->applied->toBeFalse()->httpStatus->toBe(200)->listed->toBe(['8', '12', '13'])
        ->and(starsChanges())->toBe([['include/'.$path, [7]], ['exclude/'.$path, [12, 13]]])
        ->and($this->connector->applyBlockDelta($this->session, '555', $level, ['12'], ['7']))->applied->toBeTrue()->httpStatus->toBeNull();
})->with([
    'sites' => [TrafficBlockLevel::Site, 'disabled_applications', 'sites'],
    'ad spots' => [TrafficBlockLevel::Zone, 'exclude_spots', 'spots'],
]);

it('sends sites refused together one by one, so that one the network no longer has costs the others nothing', function () {
    $campaigns = [555 => []];
    starsNetwork($campaigns, gone: [13]);

    expect($this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['12', '13', '14'], []))->applied->toBeFalse()->listed->toBe(['12', '14'])
        ->and(starsChanges())->toBe([['exclude/sites', [12, 13, 14]], ['exclude/sites', [12]], ['exclude/sites', [13]], ['exclude/sites', [14]]]);
});

it('leaves alone a campaign with no blacklist to change, and one it can’t read', function (array $campaign, TrafficBlockLevel $level, TrafficConnectorFailure $failure) {
    $campaigns = [555 => $campaign, 556 => []];
    starsNetwork($campaigns);

    expect(fn () => $this->connector->applyBlockDelta($this->session, '555', $level, ['12'], []))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure))
        ->and(starsChanges())->toBe([]);

    // The others' lists are read all the same: one of someone else's (403) and one it doesn't have (404) are left out.
    $read = $this->connector->blockLists($this->session, ['555', '403', '404', '556'], $level);

    expect($read->lists)->toBe([556 => []])
        ->and($read->failure?->campaignId)->toBe($failure === TrafficConnectorFailure::Unsupported ? null : '555');
})->with([
    'sites to allow' => [['enabled_applications' => [7]], TrafficBlockLevel::Site, TrafficConnectorFailure::Unsupported],
    'spots to allow, asked for a site' => [['spots' => [7]], TrafficBlockLevel::Site, TrafficConnectorFailure::Unsupported],
    'spots to allow' => [['spots' => [7]], TrafficBlockLevel::Zone, TrafficConnectorFailure::Unsupported],
    'Prime traffic' => [['traffic_type' => 'prime'], TrafficBlockLevel::Site, TrafficConnectorFailure::Unsupported],
    'no list of sites' => [['disabled_applications' => 'unsaid'], TrafficBlockLevel::Site, TrafficConnectorFailure::UnexpectedResponse],
    'no list of spots' => [['exclude_spots' => 'unsaid'], TrafficBlockLevel::Zone, TrafficConnectorFailure::UnexpectedResponse],
]);

/** The session TrafficStars gives for a key. */
function starsLogin(): mixed
{
    return Http::response(['access_token' => 's1', 'expires_in' => 36000, 'token_type' => 'Bearer', 'id_token' => 'i1']);
}

/** A row of `POST /v2/campaigns/statistics`, whatever it is grouped by. */
function starsRow(int $id, float $costs, int $clicks, int $impressions): array
{
    return ['id' => $id, 'name' => 'Named', 'impressions' => $impressions, 'clicks' => $clicks, 'leads' => 0, 'costs' => $costs, 'earnings' => 0.0, 'ctr' => 0.8, 'ecpc' => 0.006, 'ecpa' => 0.1, 'ecpm' => 0.05, 'roi' => 0.0];
}

/** @return list<array{0: string, 1: list<int>}> the changes of what campaigns target, in their order: what was done, and the IDs sent */
function starsChanges(): array
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'PATCH')
        ->map(fn (array $pair): array => [explode('/targeting/', $pair[0]->url())[1], $pair[0]->data()['ids']])->values()->all();
}

/**
 * TrafficStars as its documentation describes it: the campaigns given, by
 * ID, each with the fields a test names over the documentation's — 'unsaid'
 * leaving one out — changed as the calls change them. Campaign 403 is
 * someone else's.
 *
 * @param  array<int, array<string, mixed>>  $campaigns
 * @param  (Closure(array<string, mixed>): list<array<string, mixed>>)|null  $statistics  the rows for a request
 * @param  list<int>  $gone  sites and spots it no longer has
 */
function starsNetwork(array &$campaigns, ?Closure $statistics = null, array $gone = []): void
{
    $details = function (int $id) use (&$campaigns): array {
        return array_filter([
            'id' => $id, 'name' => 'Tier 1 popunder', 'format_id' => 18, 'countries' => ['US'], 'geo_targets' => ['CA.4332'], 'devices' => [1],
            'pricing_model' => 'cpm', 'price' => 1.25, 'price_rtb' => 0.5, 'max_daily' => 25, 'traffic_type' => 'ron',
            'enabled_applications' => null, 'disabled_applications' => null, 'spots' => null, 'exclude_spots' => null,
            ...$campaigns[$id],
        ], fn (mixed $value): bool => $value !== 'unsaid');
    };

    Http::fake(['api.trafficstars.com/*' => function (Request $request) use (&$campaigns, $details, $statistics, $gone) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        if ($path === '/v1/auth/token') {
            return starsLogin();
        }

        if (! $request->hasHeader('Authorization', 'Bearer s1')) {
            return Http::response(['error' => 'Unauthorized'], 401);
        }

        if ($path === '/v2/userinfo/balance') {
            return Http::response(['user_id' => 1, 'balance' => 2733.05584, 'balance_credit' => 0.0, 'balance_timestamp' => '2026-11-17T00:00:00']);
        }

        if ($path === '/v2/campaigns/statistics') {
            return Http::response(['data' => $statistics === null ? [] : $statistics($request->data())]);
        }

        if ($path === '/v1.1/ad_formats') {
            return Http::response([['id' => 1, 'name' => '300x250', 'type_id' => 1, 'type' => 'banner'], ['id' => 18, 'name' => 'Popunder', 'type_id' => 4, 'type' => 'popunder']]);
        }

        if ($path === '/v1.1/campaigns') {
            preg_match_all('/(?<=id=)\d+/', $request->url(), $ids);

            return Http::response(['response' => array_map($details, array_values(array_intersect(array_map('intval', $ids[0]), array_keys($campaigns))))]);
        }

        if (preg_match('#^/v1\.1/campaigns/(\d+)(?:/targeting/(include|exclude)/(sites|spots))?$#', $path, $match) !== 1 || ! isset($campaigns[(int) $match[1]])) {
            return Http::response(['error' => 'No'], ($match[1] ?? '') === '403' ? 403 : 404);
        }

        $id = (int) $match[1];

        if (! isset($match[2])) {
            return Http::response($details($id));
        }

        $ids = $request->data()['ids'];

        if (array_filter($ids, 'is_int') !== $ids || array_intersect($ids, $gone) !== []) {
            return Http::response(['error' => 'Bad request'], 400);
        }

        $list = $match[3] === 'sites' ? 'disabled_applications' : 'exclude_spots';
        $were = $campaigns[$id][$list] ?? [];
        $campaigns[$id][$list] = array_values($match[2] === 'exclude' ? array_unique([...$were, ...$ids]) : array_diff($were, $ids));

        return Http::response('OK');
    }]);
}
