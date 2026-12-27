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
use App\Models\TrafficBlockListing;
use App\Models\TrafficCampaign;
use App\Models\TrafficSource;
use App\Models\TrafficSpendDay;
use App\Models\User;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorSession;
use App\Services\Traffic\Connectors\PushHouseConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * Push.House. The network answers here as its API file describes it
 * (api.push.house/openapi.json, read 25 December 2026): everything under
 * `data`, statistics by one grouping, a campaign with the audience it points
 * to, an audience with its sites and their colour. The file shows a row by
 * date alone: how one by site names the site is a guess.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->admin = User::factory()->admin()->create();
    $this->session = new ConnectorSession(['api_token' => 't']);
    $this->network = new PushHouseConnector;
});

afterEach(function () {
    // Never a bid, a budget, a campaign changed, started or stopped, nor money: all that is written is an audience.
    Http::assertNotSent(fn (Request $request): bool => $request->hasHeader('Authorization', 't') === false
        || ($request->method() !== 'GET' && ($request->method() !== 'PATCH' || preg_match('#^https://api\.push\.house/v2/audience/\d+$#', $request->url()) !== 1)));
});

it('reads a day’s spend campaign by campaign and by site, whole once the sites add up to the day', function () {
    [$source, $connection] = pushHouseSource();
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => 'a click made up']);
    pushHouseNetwork(spent: fn (string $day): array => $day !== '2026-11-16' ? [] : [555 => [7 => [1.25, 40, 2500], 8 => [0.5, 3, 900]], 999 => [7 => [4, 1, 100]]]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 12:30:00')
        ->and(TrafficSpendDay::query()->orderBy('site_ref')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->network_day, $fact->campaign_id, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            ['2026-11-16', $campaign->id, '7', '', '1.25000000', 40, 2500],
            ['2026-11-16', $campaign->id, '8', '', '0.50000000', 3, 900],
        ]);
    // Days of UTC, every format and source, and only the campaigns RateGuru saw clicks of; no site is asked for of a day that cost nothing.
    expect(Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/statistics'))->map(fn (array $pair): array => array_diff_key($pair[0]->data(), ['limit' => 0, 'offset' => 0, 'sort' => 0]))->all())->toBe([
        ['startDate' => '2026-11-17', 'endDate' => '2026-11-17', 'timeZone' => 'Etc/GMT', 'format' => 'All', 'source' => 'All', 'groupBy' => 'date', 'campaigns' => ['555']],
        ['startDate' => '2026-11-16', 'endDate' => '2026-11-16', 'timeZone' => 'Etc/GMT', 'format' => 'All', 'source' => 'All', 'groupBy' => 'date', 'campaigns' => ['555']],
        ['startDate' => '2026-11-16', 'endDate' => '2026-11-16', 'timeZone' => 'Etc/GMT', 'format' => 'All', 'source' => 'All', 'groupBy' => 'subacc', 'campaigns' => ['555']],
    ]);
});

it('reads a campaign’s sites page by page', function () {
    pushHouseNetwork(spent: fn (): array => [555 => array_combine(range(1, 501), array_fill(0, 501, [0.1, 1, 100]))]);

    expect($this->network->spendForDay($this->session, '2026-11-16', ['555']))->complete->toBeTrue()->rows->toHaveCount(501);
});

it('says a day isn’t whole while its sites cost less than it did', function () {
    pushHouseNetwork(spent: fn (): array => [555 => [7 => [1.25, 40, 2500]]], cost: 1.75);

    expect($this->network->spendForDay($this->session, '2026-11-16', ['555']))->complete->toBeFalse()->rows->toHaveCount(1);
});

it('refuses a report of another shape, never taking it for a day with no spend', function (mixed $byDate, mixed $bySite = null) {
    Http::fake(['*/statistics*' => fn (Request $request) => Http::response($request['groupBy'] === 'date' ? $byDate : $bySite)]);

    expect(fn () => $this->network->spendForDay($this->session, '2026-11-16', ['555']))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
})->with(function () {
    $day = ['data' => [['date' => '2026-11-16', 'clicksUniq' => 40, 'shows' => 2500, 'spend' => 1.25]]];
    $site = ['subacc' => 7, 'clicksUniq' => 40, 'shows' => 2500, 'spend' => 1.25];
    $without = fn (string $field): array => ['data' => [array_diff_key($site, [$field => true])]];

    return [
        'nothing' => [[]],
        'rows at the top' => [[['date' => '2026-11-16', 'spend' => 1.25]]],
        'another day' => [['data' => [['date' => '2026-11-15', 'spend' => 1.25]]]],
        'no spend' => [['data' => [['date' => '2026-11-16']]]],
        'a site by another name' => [$day, ['data' => [['date' => 7, 'clicksUniq' => 40, 'shows' => 2500, 'spend' => 1.25]]]],
        'a site without its spend' => [$day, $without('spend')],
        'a site without its clicks' => [$day, $without('clicksUniq')],
        'a site without its impressions' => [$day, $without('shows')],
    ];
});

it('finds the campaigns in the account’s own list, page by page, leaving out one that isn’t there', function () {
    [$source, $connection] = pushHouseSource();
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null, 'bid_mobile' => '0.500000']);
    $other = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '777', 'name' => null]);
    $campaigns = array_fill_keys([555, ...range(1000, 1119)], []);
    pushHouseNetwork($campaigns);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh()->last_error)->toBeNull()
        ->and($campaign->fresh())->name->toBe('Adult push US')->format->toBe('Push')->countries->toBe(['US'])->bid_mobile->toBe('0.500000')
        ->and($other->fresh()->name)->toBeNull();
});

it('blocks sites on the audience the campaign points to, everything else on it as it was, and lets them go again', function () {
    [$source] = pushHouseSource();
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    // Another campaign shares the audience, and is told of it with the first.
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '556']);
    $campaigns = [555 => ['audienceId' => 9], 556 => ['audienceId' => 9]];
    $audiences = [9 => $was = ['id' => 9, 'name' => 'Losing sites', 'subaccs' => ['color' => 'black', 'values' => [6]], 'ips' => ['color' => 'black', 'values' => ['192.168.0.0 – 192.168.255.255']], 'retargeting' => null]];
    pushHouseNetwork($campaigns, $audiences);
    $act = app(BlockTrafficRefsAction::class);

    $act->block($this->admin, $source, TrafficBlockLevel::Site, ['7', '8', 'a click made up'], null, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect($audiences[9])->toBe([...$was, 'subaccs' => ['color' => 'black', 'values' => [6, 7, 8]]])
        ->and(pushHouseChanges())->toBe([['name' => 'Losing sites', 'ips' => $was['ips'], 'subaccs' => ['color' => 'black', 'values' => [6, 7, 8]]]])
        ->and(TrafficBlock::query()->orderBy('id')->pluck('network_state')->all())->toBe([TrafficBlockNetworkState::Applied, TrafficBlockNetworkState::Applied, TrafficBlockNetworkState::Failed]);

    TrafficBlock::query()->get()->each(fn (TrafficBlock $block) => $act->unblock($this->admin, $block));
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect($audiences[9])->toBe($was)
        ->and(TrafficBlock::query()->count())->toBe(0);
});

it('blocks nothing on a campaign without an audience, and says to make one', function () {
    [$source, $connection] = pushHouseSource();
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    $campaigns = [555 => ['audienceId' => null]];
    pushHouseNetwork($campaigns);

    app(BlockTrafficRefsAction::class)->block($this->admin, $source, TrafficBlockLevel::Site, ['7'], null, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect(TrafficBlockListing::query()->sole())->listed->toBeFalse()->error->toBe('no_list')
        ->and(TrafficBlock::query()->sole()->network_state)->toBe(TrafficBlockNetworkState::Failed);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh()->block_lists_error)->toBeNull();
});

it('reads the sites blocked in the network’s own panel, writing nothing', function () {
    [$source, $connection] = pushHouseSource();
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    $campaigns = [555 => ['audienceId' => 9]];
    $audiences = [9 => ['id' => 9, 'name' => 'Losing sites', 'subaccs' => ['color' => 'black', 'values' => [6]]]];
    pushHouseNetwork($campaigns, $audiences);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect(TrafficBlock::query()->sole())->ref->toBe('6')->method->toBe(TrafficBlockMethod::Panel)
        ->and(pushHouseChanges())->toBe([]);
});

it('writes nothing to a list of sites to allow, to a campaign that isn’t the account’s, or to a list it doesn’t understand', function (array $campaigns, array $audiences, TrafficConnectorFailure $failure) {
    pushHouseNetwork($campaigns, $audiences);

    expect(fn () => $this->network->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['7'], []))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure))
        ->and(pushHouseChanges())->toBe([]);
})->with([
    'sites to allow' => [[555 => ['audienceId' => 9]], [9 => ['subaccs' => ['color' => 'white', 'values' => [6]]]], TrafficConnectorFailure::Unsupported],
    'somebody else’s campaign' => [[], [], TrafficConnectorFailure::Rejected],
    'no word of an audience' => [[555 => []], [], TrafficConnectorFailure::UnexpectedResponse],
    'no sites' => [[555 => ['audienceId' => 9]], [9 => ['name' => 'Losing sites']], TrafficConnectorFailure::UnexpectedResponse],
    'no colour' => [[555 => ['audienceId' => 9]], [9 => ['subaccs' => ['values' => [6]]]], TrafficConnectorFailure::UnexpectedResponse],
    'a site that is no number' => [[555 => ['audienceId' => 9]], [9 => ['subaccs' => ['color' => 'black', 'values' => ['cats']]]], TrafficConnectorFailure::UnexpectedResponse],
]);

it('knows the account by its name, and a wrong token for one', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::PushHouse]);
    Http::fakeSequence('*')
        ->push(['data' => ['id' => 1, 'email' => 'owner@site.example', 'name' => 'The owner', 'balance' => 100, 'telegram' => '', 'skype' => '']])
        ->push(['status' => 401, 'type' => 'Error', 'message' => 'Invalid token'], 401);

    expect($this->network->verify($this->session))->label->toBe('The owner')->currency->toBe('USD')
        ->and(fn () => app(ConnectTrafficApiAction::class)->connect($this->admin, $source, ['api_token' => 't']))->toThrow(CannotManageTrafficException::class, TrafficConnectorFailure::Auth->message());
});

it('never takes a campaign of someone else’s for a token refused, asked to block on it', function () {
    Http::fake(['*' => Http::response(['error' => 'Forbidden'], 403)]);

    expect(fn () => $this->network->applyBlockDelta($this->session, '999', TrafficBlockLevel::Site, ['7'], []))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::Rejected));
});

/**
 * A connected source of Push.House.
 *
 * @return array{0: TrafficSource, 1: TrafficApiConnection}
 */
function pushHouseSource(): array
{
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::PushHouse, 'block_level' => TrafficBlockLevel::Site]);

    return [$source, TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::PushHouse, 'credentials' => ['api_token' => 't'], 'next_sync_at' => now()->addHour(), 'backfill_cursor' => null])];
}

/**
 * Push.House: the campaigns given, by ID, the audiences they point to, which
 * change as the calls change them, and a day's statistics.
 *
 * @param  array<int, array<string, mixed>>  $campaigns
 * @param  array<int, array<string, mixed>>  $audiences
 * @param  (Closure(string): array<int, array<int, array{0: float|int, 1: int, 2: int}>>)|null  $spent  a day's sites by campaign: what each cost, its clicks and impressions
 * @param  float|null  $cost  what the day says it cost, where it isn't what its sites did
 */
function pushHouseNetwork(array &$campaigns = [], array &$audiences = [], ?Closure $spent = null, ?float $cost = null): void
{
    Http::fake(['api.push.house/v2/*' => function (Request $request) use (&$campaigns, &$audiences, $spent, $cost) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $campaign = fn (int $id): array => ['id' => $id, 'name' => 'Adult push US', 'trafficType' => 'Push', 'country' => 'US', 'price' => 0.004, 'limitMoneyDaily' => 20, ...$campaigns[$id]];

        if ($path === '/v2/statistics') {
            $day = array_intersect_key($spent === null ? [] : $spent($request['startDate']), array_flip($request['campaigns']));

            if ($request['groupBy'] === 'date') {
                $total = $cost ?? array_sum(array_map(fn (array $sites): float => array_sum(array_column($sites, 0)), $day));

                return Http::response(['data' => $day === [] ? [] : [['date' => $request['startDate'], 'clicksUniq' => 1, 'shows' => 1, 'spend' => $total]]]);
            }

            $rows = collect($day)->flatMap(fn (array $sites): array => array_map(fn (int $site, array $of): array => ['subacc' => $site, 'clicksUniq' => $of[1], 'shows' => $of[2], 'spend' => $of[0], 'cpc' => 0.01, 'winRate' => 0.3], array_keys($sites), $sites))->all();

            return Http::response(['data' => array_slice($rows, (int) $request['offset'], (int) $request['limit'])]);
        }

        if ($path === '/v2/campaigns') {
            $ids = array_keys($campaigns);
            rsort($ids);

            return Http::response(['data' => array_map($campaign, array_slice($ids, (int) $request['offset'], (int) $request['limit'])), 'meta' => []]);
        }

        preg_match('#^/v2/(campaign|audience)/(\d+)$#', $path, $match);
        [, $what, $id] = $match;

        if (! isset(($what === 'campaign' ? $campaigns : $audiences)[(int) $id])) {
            return Http::response(['status' => 404, 'type' => 'Error', 'message' => 'Not found'], 404);
        }

        if ($request->method() === 'PATCH') {
            $audiences[(int) $id] = [...$audiences[(int) $id], ...$request->data()];

            return Http::response('');
        }

        return Http::response(['data' => $what === 'campaign' ? $campaign((int) $id) : $audiences[(int) $id]]);
    }]);
}

/** @return list<array<string, mixed>> the changes sent, in their order */
function pushHouseChanges(): array
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'PATCH')->map(fn (array $pair): array => $pair[0]->data())->values()->all();
}
