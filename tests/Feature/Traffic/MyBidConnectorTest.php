<?php

use App\Actions\Traffic\ConnectTrafficApiAction;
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
use App\Models\User;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorSession;
use App\Services\Traffic\Connectors\MyBidConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * MyBid answers here as its documentation shows it
 * (https://api.mybid.io/gateway/api-doc): everything in `{code, message,
 * data}`, a campaign it doesn't have as code 204, and a change of several
 * campaigns as a sentence.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['api_key' => 'k']);
    $this->connector = new MyBidConnector;
});

afterEach(function () {
    // Nothing is written there but a campaign's black list, and with it nothing else of the campaign.
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET' && match (true) {
        str_ends_with($request->url(), '/statistic') => $request->method() !== 'POST',
        str_ends_with($request->url(), '/campaigns/multiupdate') => $request->method() !== 'PUT' || array_keys($request->data()['attributes']) !== ['black_list', 'list_update_mode'],
        default => true,
    });
});

it('reads a turn: a day by campaign and source in one report, what the campaigns are and whom they block', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::MyBid, 'preset_key' => 'mybid', 'link_params' => config('traffic_presets.presets.mybid.link_params')]);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::MyBid, 'credentials' => ['api_key' => 'k'], 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '480', 'name' => null]);
    // Made up in a click: the account has none.
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '404']);
    $campaigns = [480 => ['black_list' => ['11', '543-123']]];
    myBid($campaigns, ['2026-11-16' => [myBidRow('US', '839', 45.5, 12000, 1000000), myBidRow('DE', '839', 0.25, 10, 900), myBidRow('US', '7', 1, 5, 60)]]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->block_lists_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->and(TrafficSpendDay::query()->orderByDesc('site_ref')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            // Its two countries added up.
            [$campaign->id, '2026-11-16', '839', '', '45.75000000', 12010, 1000900],
            [$campaign->id, '2026-11-16', '7', '', '1.00000000', 5, 60],
        ])
        ->and($campaign->fresh())->name->toBe('Tier 1 popunder')->format->toBe('Popunder')->countries->toBe(['US', 'DE'])->bid_model->toBe('click')->bid_mobile->toBe('0.001500')->daily_budget->toBe('95.07')
        // A spot of a source is no source.
        ->and(TrafficBlock::query()->sole())->ref->toBe('11')->method->toBe(TrafficBlockMethod::Panel);
    // The list of campaigns once, a call for each day, one for the campaign the account has, and one for the black list of each.
    Http::assertSentCount(1 + 2 + 1 + 2);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/statistic') && $request->hasHeader('X-Auth-Token', 'k')
        && $request->data() === ['campaigns' => [480], 'date_from' => '2026-11-16', 'date_to' => '2026-11-16', 'group_by' => 'country_source_campaign']);
});

it('counts a key’s last day from six months, the longest one can live', function () {
    Http::fake(['*/current-balance' => Http::response(['code' => 200, 'message' => '', 'data' => ['current_balance' => 6849.65]])]);

    $connection = app(ConnectTrafficApiAction::class)->connect(User::factory()->admin()->create(), TrafficSource::factory()->create(['connector' => TrafficConnector::MyBid]), ['api_key' => 'k']);

    expect($connection->account_label)->toBe('MyBid account')
        ->and($connection->keyEndsOn()?->toDateString())->toBe('2027-05-16');
});

it('takes a day without rows for one without spend, one its rows don’t add up to for not whole, and another shape for no report', function (array $answer, ?bool $complete) {
    $campaigns = [480 => []];
    Http::fake(['*/statistic' => Http::response($answer)]);
    myBid($campaigns);
    $day = fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['480']);

    $complete === null
        ? expect($day)->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse))
        : expect($day()->complete)->toBe($complete);
})->with([
    'no rows' => [['code' => 200, 'message' => 'ok', 'data' => ['stats' => [], 'summary' => ['spent' => 0]]], true],
    'nothing found' => [['code' => 204, 'message' => 'content not found', 'data' => null], true],
    'cut short' => [['code' => 200, 'message' => 'ok', 'data' => ['stats' => [myBidRow('US', '839', 45.5, 1, 1)], 'summary' => ['spent' => 60]]], false],
    'no list of rows' => [['code' => 200, 'message' => 'ok', 'data' => ['stats' => null, 'summary' => ['spent' => 0]]], null],
    'no summary' => [['code' => 200, 'message' => 'ok', 'data' => ['stats' => []]], null],
    'a row without its source' => [['code' => 200, 'message' => 'ok', 'data' => ['stats' => [array_diff_key(myBidRow('US', '839', 1, 1, 1), ['source_id' => true])], 'summary' => ['spent' => 1]]], null],
    'a row without its cost' => [['code' => 200, 'message' => 'ok', 'data' => ['stats' => [array_diff_key(myBidRow('US', '839', 1, 1, 1), ['spent' => true])], 'summary' => ['spent' => 1]]], null],
    'no code' => [['stats' => [], 'summary' => ['spent' => 0]], null],
]);

it('reads why it was refused from the code in the answer', function (int $code, TrafficConnectorFailure $failure) {
    Http::fake(['*' => Http::response(['code' => $code, 'message' => 'api key is not valid', 'data' => null])]);

    expect(fn () => $this->connector->verify($this->session))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
})->with([
    'a wrong or ended key' => [401, TrafficConnectorFailure::Auth],
    'its own trouble' => [500, TrafficConnectorFailure::Unavailable],
    'anything else' => [400, TrafficConnectorFailure::Rejected],
]);

it('shows a bid and countries only where the campaign says them', function (array $says, ?string $bid, ?array $countries) {
    $campaigns = [480 => $says];
    myBid($campaigns);

    expect($this->connector->campaigns($this->session, ['480', '404'])[0])->bidMobile->toBe($bid)->countries->toBe($countries);
})->with([
    'everywhere' => [['countries' => []], '0.001500', []],
    'everywhere but in some' => [['countries' => [], 'countries_black' => ['RU']], '0.001500', null],
    'a format that may be sold by the thousand' => [['adtype' => 'banner'], null, ['US', 'DE']],
]);

it('puts sources on a campaign’s black list and takes them off it, sending only what changes', function () {
    $campaigns = [480 => ['black_list' => ['11', '12', '543-123']]];
    myBid($campaigns);

    $result = $this->connector->applyBlockDelta($this->session, '480', TrafficBlockLevel::Site, ['12', '13', 'cats.example.com'], ['11', '99']);

    // 12 is on it already, 99 isn't, and a name is no source: none of them is sent.
    expect($result)->applied->toBeFalse()->httpStatus->toBe(200)->listed->toBe(['12', '13'])
        ->and($campaigns[480]['black_list'])->toBe(['12', '543-123', '13'])
        ->and(Http::recorded(fn (Request $request): bool => $request->method() === 'PUT')->map(fn (array $pair): array => $pair[0]->data())->values()->all())->toBe([
            ['campaigns_ids' => [480], 'attributes' => ['black_list' => ['11'], 'list_update_mode' => 'remove']],
            ['campaigns_ids' => [480], 'attributes' => ['black_list' => ['13'], 'list_update_mode' => 'append']],
        ])
        ->and($this->connector->applyBlockDelta($this->session, '480', TrafficBlockLevel::Site, ['13'], ['11']))->applied->toBeTrue()->httpStatus->toBeNull();
});

it('leaves alone a campaign with a white list, which a black list would clear, and one whose lists it can’t read', function (array $says, TrafficConnectorFailure $failure) {
    $campaigns = [480 => $says, 481 => []];
    myBid($campaigns);
    $read = $this->connector->blockLists($this->session, ['480', '404', 'made-up', '481'], TrafficBlockLevel::Site);

    expect($read->lists)->toBe([481 => []])
        ->and($read->failure?->campaignId)->toBe($failure === TrafficConnectorFailure::Unsupported ? null : '480')
        ->and(fn () => $this->connector->applyBlockDelta($this->session, '480', TrafficBlockLevel::Site, ['13'], []))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
})->with([
    'a white list' => [['white_list' => ['1', '2']], TrafficConnectorFailure::Unsupported],
    'no word of a white list' => [['white_list' => null], TrafficConnectorFailure::UnexpectedResponse],
    'no black list' => [['black_list' => null], TrafficConnectorFailure::UnexpectedResponse],
    'a list of names' => [['black_list' => ['Good Site']], TrafficConnectorFailure::UnexpectedResponse],
]);

/** A row of `POST /statistic` by country, source and campaign, of campaign 480. */
function myBidRow(string $country, string $source, float|int $spent, int $clicks, int $impressions): array
{
    return ['country' => $country, 'source_id' => $source, 'campaign_id' => 480, 'clicks' => $clicks, 'conversions' => 0, 'cr' => 0.25, 'ctr' => 1.2, 'impressions' => $impressions, 'revenue' => 0, 'spent' => $spent];
}

/**
 * MyBid for the key "k": its campaigns, each with the fields a test names
 * over the documentation's, their black lists changed as the calls change
 * them, and each day's rows.
 *
 * @param  array<int, array<string, mixed>>  $campaigns
 * @param  array<string, list<array<string, mixed>>>  $days
 */
function myBid(array &$campaigns, array $days = []): void
{
    Http::fake(['api.mybid.io/gateway/v1/api/*' => function (Request $request) use (&$campaigns, $days) {
        $path = str_replace('https://api.mybid.io/gateway/v1/api', '', $request->url());
        $answer = fn (mixed $data): mixed => Http::response(['code' => $data === null ? 204 : 200, 'message' => $data === null ? 'content not found' : '', 'data' => $data]);
        $whole = fn (int $id): array => [
            'id' => $id, 'name' => 'Tier 1 popunder', 'adtype' => 'popunder', 'budget' => 0, 'status' => 'active', 'tracking_url' => 'https://rateguru.test/', 'daily_budget' => 95.07, 'bid' => 0.0015,
            'bid_by_source' => ['123' => 0.1], 'black_list' => [], 'white_list' => [], 'smart_purchase' => true, 'countries' => ['US', 'DE'], 'countries_black' => [], ...$campaigns[$id],
        ];

        if (! $request->hasHeader('X-Auth-Token', 'k')) {
            return Http::response(['code' => 401, 'message' => 'api key is not valid', 'data' => null], 401);
        }

        if ($path === '/campaigns') {
            return $answer(array_map(fn (int $id): array => array_intersect_key($whole($id), ['id' => true, 'name' => true, 'adtype' => true, 'budget' => true, 'status' => true, 'daily_budget' => true, 'bid' => true]), array_keys($campaigns)));
        }

        if ($path === '/statistic') {
            $rows = $days[$request->data()['date_from']] ?? [];

            return $answer(['stats' => $rows, 'summary' => ['spent' => array_sum(array_column($rows, 'spent'))]]);
        }

        if ($path === '/campaigns/multiupdate') {
            ['campaigns_ids' => $ids, 'attributes' => $change] = $request->data();

            foreach ($ids as $id) {
                $list = $whole($id)['black_list'];
                $campaigns[$id]['black_list'] = array_values($change['list_update_mode'] === 'append' ? array_unique([...$list, ...$change['black_list']]) : array_diff($list, $change['black_list']));
            }

            return Http::response(['messages' => count($ids).' campaigns have been updated.']);
        }

        $id = (int) basename($path);

        return $answer(isset($campaigns[$id]) ? $whole($id) : null);
    }]);
}
