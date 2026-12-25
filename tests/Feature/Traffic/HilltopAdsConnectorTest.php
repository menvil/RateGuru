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
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorSession;
use App\Services\Traffic\Connectors\HilltopAdsConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * HilltopAds. Its help centre describes the calls and not the answers. The
 * network answers here as it does without a key — a status, the errors, a
 * result — and, for the statistics and the balance, as clients of its API
 * read them on real accounts: each group's rows by what it is grouped by. The
 * black list, a list of IDs, is a guess.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->admin = User::factory()->admin()->create();
    $this->session = new ConnectorSession(['api_key' => 'k']);
    $this->network = new HilltopAdsConnector;
});

afterEach(function () {
    // Never a bid, a budget, a campaign changed, started or stopped, nor money: all that is written is a zone put on a black list or taken off it.
    Http::assertNotSent(fn (Request $request): bool => preg_match(match ($request->method()) {
        'GET' => '#^https://api\.hilltopads\.com/advertiser/(balance|listStats|campaignBlackList)\?key=k#',
        'POST' => '#^https://api\.hilltopads\.com/advertiser/addToBlackList\?key=k&#',
        'DELETE' => '#^https://api\.hilltopads\.com/advertiser/removeFromBlackList\?key=k&#',
        default => '#\A\z#',
    }, $request->url()) !== 1 || $request->body() !== '');
});

it('reads a day’s spend by date, by campaign and then by zone, each held to the one before', function () {
    [$source, $connection] = hilltopSource();
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null]);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => 'a click made up', 'name' => null]);
    // Another campaign of the account, sent elsewhere.
    hilltopNetwork(['2026-11-16' => ['555' => ['4OACSGAI8' => ['1.25', 2500, 0], '789123' => ['0.50', 900, 3]], '999' => ['4OACSGAI8' => ['4', 100, 1]]]]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 12:30:00')
        ->and($campaign->fresh()->name)->toBe('Popunder_API')
        ->and(TrafficSpendDay::query()->orderBy('zone_ref')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->network_day, $fact->campaign_id, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            ['2026-11-16', $campaign->id, '', '4OACSGAI8', '1.25000000', 0, 2500],
            ['2026-11-16', $campaign->id, '', '789123', '0.50000000', 3, 900],
        ]);
    // The help spells each parameter two ways: both are sent.
    Http::assertSent(fn (Request $request): bool => hilltopAsked($request) === ['key' => 'k', 'Date' => '2026-11-16', 'date' => '2026-11-16', 'Date2' => '2026-11-16', 'date2' => '2026-11-16', 'group' => 'zoneId', 'campaignID' => '555', 'campaignId' => '555']);
});

it('says a day isn’t whole while its zones or its campaigns cost less than it did, and a day with nothing in it is', function (array $days, array $said, bool $complete, int $rows) {
    hilltopNetwork($days, $said);

    expect($this->network->spendForDay($this->session, '2026-11-16', ['555']))->complete->toBe($complete)->rows->toHaveCount($rows);
})->with([
    'whole' => [['2026-11-16' => ['555' => ['Z1' => ['1.25', 2500, 0]]]], [], true, 1],
    'a zone short' => [['2026-11-16' => ['555' => ['Z1' => ['1.25', 2500, 0]]]], ['date' => '1.75', '555' => '1.75'], false, 2],
    'a campaign short' => [['2026-11-16' => ['555' => ['Z1' => ['1.25', 2500, 0]]]], ['date' => '1.75'], false, 1],
    'nothing' => [[], [], true, 0],
]);

it('refuses a report of another shape or of another day, never taking it for a day with no spend', function (array $byDate, array $byCampaign = [], array $byZone = []) {
    Http::fake(['*/listStats*' => fn (Request $request) => Http::response(match (hilltopAsked($request)['group']) {
        'date' => $byDate,
        'campaignId' => $byCampaign,
        'zoneId' => $byZone,
    })]);

    expect(fn () => $this->network->spendForDay($this->session, '2026-11-16', ['555']))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
})->with(function () {
    $row = ['revenue' => '1.25', 'impressions' => 2500, 'clicks' => 0];
    $of = fn (string $group, array $rows): array => ['status' => 'success', 'result' => [$group => $rows]];
    $day = $of('2026-11-16', [$row]);
    $campaign = $of('555', [$row]);

    return [
        'nothing' => [[]],
        'no status' => [['result' => []]],
        'no result' => [['status' => 'success']],
        // What the API answers when it ignores the day asked for.
        'yesterday’s' => [$of('2026-11-15', [$row])],
        'rows that say no day' => [['status' => 'success', 'result' => [$row]]],
        'a row outside a list' => [['status' => 'success', 'result' => ['2026-11-16' => $row]]],
        'no spend' => [$of('2026-11-16', [array_diff_key($row, ['revenue' => true])])],
        'spend in words' => [$of('2026-11-16', [[...$row, 'revenue' => '$1.25']])],
        'days in place of campaigns' => [$day, $day],
        'days in place of zones' => [$day, $campaign, $day],
        'a zone without its impressions' => [$day, $campaign, $of('Z1', [array_diff_key($row, ['impressions' => true])])],
        'a zone without its clicks' => [$day, $campaign, $of('Z1', [array_diff_key($row, ['clicks' => true])])],
    ];
});

it('connects an account in dollars, and refuses another currency, one not said, and a wrong key told with HTTP 200', function (array $answer, ?TrafficConnectorFailure $failure) {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::HilltopAds]);
    Http::fake(['*/advertiser/balance?*' => Http::response($answer)]);
    $connect = fn () => app(ConnectTrafficApiAction::class)->connect($this->admin, $source, ['api_key' => 'k']);

    $failure === null
        ? expect($this->network->verify($this->session))->currency->toBe('USD')
        : expect($connect)->toThrow(CannotManageTrafficException::class, $failure->message());
})->with([
    'dollars' => [['status' => 'success', 'result' => ['balance' => '579.64', 'currency' => 'USD']], null],
    'euros' => [['status' => 'success', 'result' => ['balance' => '579.64', 'currency' => 'EUR']], TrafficConnectorFailure::Currency],
    'no currency' => [['status' => 'success', 'result' => ['balance' => '579.64']], TrafficConnectorFailure::UnexpectedResponse],
    'a wrong key' => [['status' => 'error', 'errors' => ['Wrong API key'], 'result' => []], TrafficConnectorFailure::Auth],
    'no key it knows' => [['status' => 'error', 'errors' => ['Unauthorized API request.'], 'result' => []], TrafficConnectorFailure::Auth],
    'anything else' => [['status' => 'error', 'errors' => ['Try again'], 'result' => []], TrafficConnectorFailure::Rejected],
]);

it('blocks zones in one call, each alone once the network refuses them together, and lets them go again', function () {
    [$source] = hilltopSource();
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    $listed = ['555' => ['Z0']];
    hilltopNetwork(listed: $listed, unknown: ['Z9']);
    $act = app(BlockTrafficRefsAction::class);
    $sent = fn (): array => Http::recorded(fn (Request $request): bool => $request->method() !== 'GET')->map(fn (array $pair): string => $pair[0]->method().' '.hilltopAsked($pair[0])['sourceID'])->values()->all();

    $act->block($this->admin, $source, TrafficBlockLevel::Zone, ['Z1', 'Z2', 'a click made up'], null, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect($sent())->toBe(['POST Z1,Z2'])
        ->and($listed['555'])->toBe(['Z0', 'Z1', 'Z2']);

    $act->block($this->admin, $source, TrafficBlockLevel::Zone, ['Z3', 'Z9'], null, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect($sent())->toBe(['POST Z1,Z2', 'POST Z3,Z9', 'POST Z3', 'POST Z9'])
        ->and(TrafficBlock::query()->orderBy('id')->pluck('network_state', 'ref')->all())->toBe([
            'Z1' => TrafficBlockNetworkState::Applied, 'Z2' => TrafficBlockNetworkState::Applied, 'a click made up' => TrafficBlockNetworkState::Failed, 'Z3' => TrafficBlockNetworkState::Applied, 'Z9' => TrafficBlockNetworkState::Failed,
        ]);

    TrafficBlock::query()->get()->each(fn (TrafficBlock $block) => $act->unblock($this->admin, $block));
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect($listed['555'])->toBe(['Z0'])
        ->and(TrafficBlock::query()->count())->toBe(0);
});

it('takes a change for made by the network’s word, as its list may take an hour to show it', function () {
    Http::fake(['*' => fn (Request $request) => Http::response(['status' => 'success', 'result' => $request->method() === 'GET' ? ['Z0'] : []])]);

    expect($this->network->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['Z1'], ['Z0']))->applied->toBeTrue()->listed->toBe(['Z1']);
});

it('takes a zone off again though the list doesn’t show it yet, and never takes it for let back in meanwhile', function () {
    [$source, $connection] = hilltopSource();
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    // The list as it was before any call, however late it is asked for.
    Http::fake(['api.hilltopads.com/advertiser/*' => Http::response(['status' => 'success', 'result' => []])]);
    $act = app(BlockTrafficRefsAction::class);

    $act->block($this->admin, $source, TrafficBlockLevel::Zone, ['Z1'], null, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();
    app(SyncTrafficNetworkAction::class)->handle($connection->fresh(), CarbonImmutable::now());

    expect(TrafficBlock::query()->sole()->network_state)->toBe(TrafficBlockNetworkState::Applied);

    $act->unblock($this->admin, TrafficBlock::query()->sole());
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect(TrafficBlock::query()->count())->toBe(0);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && hilltopAsked($request)['sourceID'] === 'Z1');
});

it('reads the zones blocked in the network’s own panel, and passes over a campaign the network doesn’t know', function () {
    [$source, $connection] = hilltopSource();
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '777']);
    $listed = ['555' => ['Z0', 789123]];
    hilltopNetwork(listed: $listed);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh()->block_lists_error)->toBeNull()
        ->and(TrafficBlock::query()->orderByDesc('ref')->get()->map(fn (TrafficBlock $block): array => [$block->ref, $block->method])->all())->toBe([['Z0', TrafficBlockMethod::Panel], ['789123', TrafficBlockMethod::Panel]]);
});

it('writes nothing from a black list it doesn’t understand', function (mixed $result) {
    Http::fake(['*' => Http::response(['status' => 'success', 'result' => $result])]);

    expect(fn () => $this->network->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['Z1'], []))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
})->with([
    'none' => [null],
    'by campaign' => [['555' => ['Z0']]],
    'of rows' => [[['sourceId' => 'Z0']]],
]);

/**
 * A connected source of HilltopAds.
 *
 * @return array{0: TrafficSource, 1: TrafficApiConnection}
 */
function hilltopSource(): array
{
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::HilltopAds, 'block_level' => TrafficBlockLevel::Zone]);

    return [$source, TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::HilltopAds, 'credentials' => ['api_key' => 'k'], 'next_sync_at' => now()->addHour(), 'backfill_cursor' => null])];
}

/**
 * HilltopAds: its statistics of the days given, and the black lists, which
 * change as the calls change them. A call naming a zone it doesn't know is
 * refused whole, as is one about a campaign without a list here.
 *
 * @param  array<string, array<array-key, array<array-key, array{0: string, 1: int, 2: int}>>>  $days  by day, each campaign's zones: what each cost, its impressions and clicks
 * @param  array<array-key, string>  $said  what a day (`date`) or a campaign, by its ID, is said to have cost, where it isn't what its zones did
 * @param  array<array-key, list<string|int>>  $listed  the zones each campaign blocks
 * @param  list<string>  $unknown
 */
function hilltopNetwork(array $days = [], array $said = [], array &$listed = [], array $unknown = []): void
{
    Http::fake(['api.hilltopads.com/advertiser/*' => function (Request $request) use ($days, $said, &$listed, $unknown) {
        $asked = hilltopAsked($request);
        $row = fn (string $cost, int $impressions, int $clicks): array => ['revenue' => $cost, 'impressions' => $impressions, 'clicks' => $clicks];
        $sum = fn (array $zones): string => (string) array_sum(array_column($zones, 0));

        if (str_contains($request->url(), '/listStats')) {
            $campaigns = array_replace([], ...array_values(array_filter($days, fn (string $day): bool => $day >= $asked['Date'] && $day <= $asked['Date2'], ARRAY_FILTER_USE_KEY)));

            return Http::response(['status' => 'success', 'result' => match (true) {
                $campaigns === [] => [],
                $asked['group'] === 'date' => [$asked['Date'] => [$row($said['date'] ?? $sum(array_merge(...array_map('array_values', $campaigns))), 1, 0)]],
                $asked['group'] === 'campaignId' => collect($campaigns)->map(fn (array $zones, int|string $id): array => [['campaignId' => (string) $id, 'campaignTitle' => 'Popunder_API', ...$row($said[$id] ?? $sum($zones), 1, 0)]])->all(),
                default => array_map(fn (array $of): array => [$row(...$of)], $campaigns[$asked['campaignID']]),
            }]);
        }

        $campaign = $asked['campaignID'];

        if (! isset($listed[$campaign])) {
            return Http::response(['status' => 'error', 'errors' => ['Campaign not found'], 'result' => []]);
        }

        if ($request->method() === 'GET') {
            return Http::response(['status' => 'success', 'result' => $listed[$campaign]]);
        }

        $zones = explode(',', $asked['sourceID']);

        if (array_intersect($zones, $unknown) !== []) {
            return Http::response(['status' => 'error', 'errors' => ['Zone not found'], 'result' => []]);
        }

        $others = array_values(array_diff($listed[$campaign], $zones));
        $listed[$campaign] = $request->method() === 'POST' ? [...$others, ...$zones] : $others;

        return Http::response(['status' => 'success', 'result' => []]);
    }]);
}

/** @return array<string, string> what a call asks for in its address */
function hilltopAsked(Request $request): array
{
    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $asked);

    return $asked;
}
