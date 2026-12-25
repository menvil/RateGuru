<?php

use App\Actions\Traffic\BlockTrafficRefsAction;
use App\Actions\Traffic\ConnectTrafficApiAction;
use App\Actions\Traffic\SyncTrafficNetworkAction;
use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficBlockMethod;
use App\Enums\TrafficBlockNetworkState;
use App\Enums\TrafficConnectionStatus;
use App\Enums\TrafficConnector;
use App\Enums\TrafficConnectorFailure;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Models\TrafficApiConnection;
use App\Models\TrafficBlock;
use App\Models\TrafficCampaign;
use App\Models\TrafficSource;
use App\Models\TrafficSpendDay;
use App\Models\User;
use App\Services\Traffic\Connectors\ClickaduConnector;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorSession;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * Clickadu. The network answers here as the API page of its panel describes
 * it (swagger-v2.json and swagger.json at adv.clickadu.com/api/swagger/clickadu/,
 * read 25 December 2026): statistics under `result.items` with how many
 * pages there are, campaigns under `result`, a targeting as a list and
 * whether it is excluded.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->admin = User::factory()->admin()->create();
    $this->session = new ConnectorSession(['api_key' => 'k']);
    $this->network = new ClickaduConnector;
});

afterEach(function () {
    // Never a bid, a budget, a campaign started or stopped, nor money: all that is written is a campaign's list of blocked zones.
    Http::assertNotSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'k') === false
        || ($request->method() !== 'GET' && ($request->method() !== 'PUT' || preg_match('#^https://ssp\.clickadu\.com/v1\.0/api/client/campaigns/\d+/blocked/zone/$#', $request->url()) !== 1)));
});

it('reads a day’s spend by campaign, then each that cost something by zone, whole once the zones add up to it', function () {
    [$source, $connection] = clickaduSource();
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => 'a click made up']);
    // A campaign that cost nothing, and another of the account's, sent elsewhere.
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '556']);
    clickaduNetwork(spent: fn (string $day): array => $day !== '2026-11-16' ? [] : [555 => [2084229 => [1.25, 2500], 2084230 => [0.5, 900, 3]], 999 => [2084229 => [4, 100]]]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 13:00:00')
        ->and(TrafficSpendDay::query()->orderBy('zone_ref')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->network_day, $fact->campaign_id, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            ['2026-11-16', $campaign->id, '', '2084229', '1.25000000', null, 2500],
            ['2026-11-16', $campaign->id, '', '2084230', '0.50000000', 3, 900],
        ]);
    // Days of UTC, whatever the panel shows by itself, and nothing asked of a campaign the day cost nothing.
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/statistics/') && ($request->data()['timezone'] ?? null) !== 'UTC');
    expect(Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/statistics/'))->map(fn (array $pair): array => [$pair[0]['dateFrom'], $pair[0]['dateTill'], $pair[0]['groupBy'][0], $pair[0]->data()['campaignId'][0] ?? null])->values()->all())->toBe([
        ['2026-11-17', '2026-11-17', 'campaign_id', null],
        ['2026-11-16', '2026-11-16', 'campaign_id', null],
        ['2026-11-16', '2026-11-16', 'zone', '555'],
    ]);
});

it('reads every page there is, and asks again while the statistics are rebuilt', function () {
    $zones = array_combine(range(1, 25), array_fill(0, 25, [0.1, 100]));
    // An account allowed fewer rows a page than asked for is answered with ten.
    clickaduNetwork(spent: fn (): array => [555 => $zones], rows: 10, rebuilding: 2);

    expect($this->network->spendForDay($this->session, '2026-11-16', ['555']))->complete->toBeTrue()
        ->rows->toHaveCount(25);
    Sleep::assertSlept(fn (CarbonInterval $slept): bool => (int) $slept->totalSeconds === 5, 2);
});

it('leaves statistics still being rebuilt for later, and a day with no spend as one', function () {
    clickaduNetwork(rebuilding: 3);

    expect(fn () => $this->network->spendForDay($this->session, '2026-11-16', ['555']))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::Unavailable))
        ->and($this->network->spendForDay($this->session, '2026-11-16', ['555']))->complete->toBeTrue()->rows->toBe([]);
});

it('says a day isn’t whole while its zones cost less than the campaign did', function () {
    clickaduNetwork(spent: fn (): array => [555 => [2084229 => [1.25, 2500]]], costs: [555 => 1.75]);

    expect($this->network->spendForDay($this->session, '2026-11-16', ['555']))->complete->toBeFalse()->rows->toHaveCount(2);
});

it('refuses a report of another shape, never taking it for a day with no spend', function (mixed $byCampaign, mixed $byZone = null) {
    Http::fake(['*/statistics/*' => fn (Request $request) => Http::response($request['groupBy'][0] === 'zone' ? $byZone : $byCampaign)]);

    expect(fn () => $this->network->spendForDay($this->session, '2026-11-16', ['555']))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
})->with(function () {
    $page = fn (array $row): array => ['result' => ['page' => 1, 'items' => [$row], 'perPage' => 1000, 'totalPages' => 1]];
    $cost = $page(['campaignId' => 555, 'impressions' => 2500, 'conversions' => 0, 'spent' => 1.25, 'cpm' => 0.5]);

    return [
        'nothing' => [[]],
        'rows at the top' => [[['campaignId' => 555, 'spent' => 1.25]]],
        'no word of the pages' => [['result' => ['page' => 1, 'items' => []]]],
        'no campaign' => [$page(['impressions' => 2500, 'spent' => 1.25])],
        'no spend' => [$page(['campaignId' => 555, 'impressions' => 2500])],
        'no zone' => [$cost, $page(['impressions' => 2500, 'spent' => 1.25])],
        'spend in words' => [$cost, $page(['zone' => 7, 'impressions' => 2500, 'spent' => '$1.25'])],
        'no impressions' => [$cost, $page(['zone' => 7, 'spent' => 1.25])],
    ];
});

it('reads what a campaign says of itself, leaving out one that isn’t the account’s', function () {
    [$source, $connection] = clickaduSource();
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null, 'devices' => ['mobile']]);
    $other = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '777', 'name' => null]);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '99999999999999999999', 'name' => null]);
    $campaigns = [555 => []];
    clickaduNetwork($campaigns);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh()->last_error)->toBeNull()
        ->and($campaign->fresh())->name->toBe('Tier 1 popunder')->format->toBe('Onclick')->countries->toBe(['US'])->devices->toBe(['mobile'])
        ->bid_model->toBe('cpm')->bid_mobile->toBe('1.500000')->bid_desktop->toBe('1.500000')->daily_budget->toBe('10.00')
        ->and($other->fresh()->name)->toBeNull();
    // An ID the network can't have would have the call refused for them all.
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/api/v2/campaigns/') && $request['campaignId'] === ['555', '777']);
});

it('says of a bid, a budget and countries only what one figure or list can', function (array $said, array $known) {
    $campaigns = [555 => $said];
    clickaduNetwork($campaigns);

    expect($this->network->campaigns($this->session, ['555'])[0])->toMatchObject($known);
})->with([
    'bids apart by country' => [['rates' => [['amount' => 1, 'countries' => ['us']], ['amount' => 0.5, 'countries' => ['in']]]], ['bidModel' => null, 'bidMobile' => null]],
    'a bid from the next hour on' => [['rates' => [['amount' => 1, 'countries' => ['us']], ['amount' => 2, 'countries' => ['us'], 'isFutureRate' => true]]], ['bidModel' => 'cpm', 'bidMobile' => '1.000000']],
    'a price a click' => [['rateModel' => 'scpc'], ['bidModel' => 'click', 'bidMobile' => '1.500000']],
    'a price a conversion' => [['rateModel' => 'scpa'], ['bidModel' => null, 'bidMobile' => null]],
    'no budget' => [['dailyAmount' => null], ['dailyBudget' => '0.00']],
    'no targeting by country, which is every one' => [['targeting' => []], ['countries' => []]],
    'countries it isn’t for' => [['targeting' => ['country' => ['list' => ['us'], 'isExcluded' => true]]], ['countries' => null]],
]);

it('blocks zones by rewriting the campaign’s list and lets them go again, to an empty one', function () {
    [$source] = clickaduSource();
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    $campaigns = [555 => []];
    clickaduNetwork($campaigns);
    $act = app(BlockTrafficRefsAction::class);

    $act->block($this->admin, $source, TrafficBlockLevel::Zone, ['2084229', '2084230', 'a click made up'], null, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect($campaigns[555]['targeting']['zone'])->toBe(['list' => ['2084229', '2084230'], 'isExcluded' => true])
        ->and(TrafficBlock::query()->orderBy('id')->pluck('network_state')->all())->toBe([TrafficBlockNetworkState::Applied, TrafficBlockNetworkState::Applied, TrafficBlockNetworkState::Failed]);

    TrafficBlock::query()->get()->each(fn (TrafficBlock $block) => $act->unblock($this->admin, $block));
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect($campaigns[555]['targeting']['zone']['list'])->toBe([])
        ->and(TrafficBlock::query()->count())->toBe(0);
});

it('keeps the zones already blocked, and takes the ones blocked in the panel for that', function () {
    [$source, $connection] = clickaduSource();
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    $campaigns = [555 => ['targeting' => ['zone' => ['list' => ['10'], 'isExcluded' => true]]]];
    clickaduNetwork($campaigns);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect(TrafficBlock::query()->sole())->ref->toBe('10')->method->toBe(TrafficBlockMethod::Panel)
        ->and($this->network->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['11'], []))->applied->toBeTrue()->listed->toBe(['10', '11']);
});

it('judges a change by the list read back, one answered with 304 — nothing changed — too', function () {
    $lists = [['10'], ['10', '12']];
    Http::fake(function (Request $request) use (&$lists) {
        return $request->method() === 'PUT'
            ? Http::response('', 304)
            : Http::response(['result' => [clickaduCampaign(555, ['targeting' => ['zone' => ['list' => array_shift($lists), 'isExcluded' => true]]])]]);
    });

    // Blocked in the panel between the read and the write.
    expect($this->network->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['12'], []))->applied->toBeTrue()->httpStatus->toBe(304)->listed->toBe(['10', '12']);
});

it('writes nothing to a campaign that lists the zones to allow, that the account hasn’t, or whose zones it doesn’t understand', function (array $campaigns, TrafficConnectorFailure $failure) {
    clickaduNetwork($campaigns);

    expect(fn () => $this->network->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['7'], []))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
})->with([
    'zones to allow' => [[555 => ['targeting' => ['zone' => ['list' => ['10'], 'isExcluded' => false]]]], TrafficConnectorFailure::Unsupported],
    'another advertiser’s' => [[], TrafficConnectorFailure::Rejected],
    'no targeting' => [[555 => ['targeting' => null]], TrafficConnectorFailure::UnexpectedResponse],
    'zones without a list' => [[555 => ['targeting' => ['zone' => ['10']]]], TrafficConnectorFailure::UnexpectedResponse],
    'zones without which list' => [[555 => ['targeting' => ['zone' => ['list' => ['10']]]]], TrafficConnectorFailure::UnexpectedResponse],
    'a zone that is none' => [[555 => ['targeting' => ['zone' => ['list' => [['id' => 10]], 'isExcluded' => true]]]], TrafficConnectorFailure::UnexpectedResponse],
]);

it('knows the account by its balance, in dollars', function () {
    clickaduNetwork();

    expect($this->network->verify($this->session))->currency->toBe('USD');
});

it('says a wrong key is one', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::Clickadu]);
    Http::fake(['*' => Http::response(['error' => ['message' => 'Authentication failed', 'code' => 1]], 401)]);

    expect(fn () => app(ConnectTrafficApiAction::class)->connect($this->admin, $source, ['api_key' => 'k']))->toThrow(CannotManageTrafficException::class, TrafficConnectorFailure::Auth->message());
});

/**
 * A connected source of Clickadu.
 *
 * @return array{0: TrafficSource, 1: TrafficApiConnection}
 */
function clickaduSource(): array
{
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::Clickadu, 'block_level' => TrafficBlockLevel::Zone]);

    return [$source, TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::Clickadu, 'credentials' => ['api_key' => 'k'], 'next_sync_at' => now()->addHour(), 'backfill_cursor' => null])];
}

/** A campaign of `GET /v2/campaigns/` with `full=true`, the fields a test names over the file's. */
function clickaduCampaign(int $id, array $said): array
{
    return [
        'id' => $id, 'name' => 'Tier 1 popunder', 'direction' => 'onclick', 'directionDisplayName' => 'onclick', 'feed' => 'adult', 'status' => 6,
        'rateModel' => 'scpm', 'rates' => [['amount' => 1.5, 'countries' => ['us']]], 'zoneRates' => [], 'dailyAmount' => 10, 'totalAmount' => 100, 'isArchived' => false,
        'targeting' => ['country' => ['list' => ['us'], 'isExcluded' => false], 'osType' => ['list' => ['mobile'], 'isExcluded' => false]],
        'targetUrl' => 'https://site.example/',
        ...$said,
    ];
}

/**
 * Clickadu: the campaigns given, by ID, their blocked zones changed as the
 * calls change them, and a day's statistics.
 *
 * @param  array<int, array<string, mixed>>  $campaigns
 * @param  (Closure(string): array<int, array<int, array{0: float|int, 1: int, 2?: int}>>)|null  $spent  a day's zones by campaign: what each cost, its impressions and, where said, clicks
 * @param  array<int, float>  $costs  what the day says a campaign cost, where it isn't what its zones did
 * @param  int  $rows  the most rows a page holds
 * @param  int  $rebuilding  how many answers say the statistics are being rebuilt first
 */
function clickaduNetwork(array &$campaigns = [], ?Closure $spent = null, array $costs = [], int $rows = 1000, int $rebuilding = 0): void
{
    Http::fake(['ssp.clickadu.com/*' => function (Request $request) use (&$campaigns, $spent, $costs, $rows, &$rebuilding) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        if ($path === '/api/v2/client/balance/') {
            return Http::response(['result' => ['advertiser' => ['balance' => 123.45]]]);
        }

        if ($path === '/api/v2/campaigns/') {
            $found = array_intersect_key($campaigns, array_flip($request['campaignId']));

            return Http::response(['result' => array_map(clickaduCampaign(...), array_keys($found), $found)]);
        }

        if ($path === '/v1.0/api/client/statistics/') {
            if ($rebuilding-- > 0) {
                return Http::response(['result' => 'UpdatingState']);
            }

            $day = $spent === null ? [] : $spent($request['dateFrom']);
            $items = $request['groupBy'] === ['zone']
                ? collect($day[(int) $request['campaignId'][0]] ?? [])->map(fn (array $of, int $zone): array => ['zone' => $zone, 'impressions' => $of[1], 'conversions' => 0, 'spent' => $of[0], 'cpm' => 1, ...(isset($of[2]) ? ['clicks' => $of[2]] : [])])->values()->all()
                : collect($day)->map(fn (array $zones, int $campaign): array => ['campaignId' => $campaign, 'impressions' => 1, 'conversions' => 0, 'spent' => $costs[$campaign] ?? array_sum(array_column($zones, 0)), 'cpm' => 1])->values()->all();
            $taken = min($rows, (int) $request['limit']);

            return Http::response(['result' => ['page' => (int) $request['page'], 'items' => array_slice($items, ((int) $request['page'] - 1) * $taken, $taken), 'perPage' => $taken, 'totalPages' => (int) ceil(count($items) / $taken)]]);
        }

        preg_match('#^/v1\.0/api/client/campaigns/(\d+)/blocked/zone/$#', $path, $match);
        $id = (int) $match[1];
        $zones = json_decode($request->body(), true);
        $campaigns[$id]['targeting'] = [...clickaduCampaign($id, $campaigns[$id])['targeting'], 'zone' => ['list' => $zones, 'isExcluded' => true]];

        return Http::response(['id' => $id, 'name' => 'Tier 1 popunder', 'status' => 'working', 'targeting' => []]);
    }]);
}
