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
use App\Services\Traffic\Connectors\YoutargetConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * Youtarget. The network answers here as its API file describes it
 * (advert-cabinet.youtarget.com/api/v2/docs.json, read 25 December 2026): a
 * report under `items` with its `summary`, every other list under `items`,
 * black lists of zones kept apart and linked to campaigns, a change answered
 * with nothing.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->admin = User::factory()->admin()->create();
    $this->session = new ConnectorSession(['api_token' => 't']);
    $this->network = new YoutargetConnector;
});

afterEach(function () {
    // Never a bid, a budget, a campaign changed, started or stopped, nor money: all that is written is a list of blocked zones, and which campaign it is linked to.
    Http::assertNotSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'token t') === false || ($request->method() !== 'GET' && match (true) {
        preg_match('#/api/v2/(stat/report|geos)$#', $request->url()) === 1 => false,
        preg_match('#/api/v2/filters(/\d+)?$#', $request->url()) === 1 => ! in_array($request->method(), ['POST', 'PUT'], true) || $request['condition'] !== 'deny' || $request['target_type'] !== 'zone_id' || $request['items'] === [],
        preg_match('#/api/v2/filters/add_remove/\d+(\?obj_id=\d+)?$#', $request->url()) === 1 => false,
        str_ends_with($request->url(), '/api/v2/selective_coeffs/filter') => $request['enabled'] !== true,
        default => true,
    }));
});

it('reads a day’s spend by campaign and zone in one call, in dollars and days of UTC, held to the report’s total', function () {
    [$source, $connection] = youtargetSource();
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => 'a click made up']);
    // Another campaign of the account, sent elsewhere, and a zone the network couldn't tell.
    youtargetNetwork([555 => []], spent: fn (string $day): array => $day !== '2026-11-16' ? [] : [[555, '1201:a7f3c9', 1.25, 40, 2500], [555, null, 0.5, 3, 900], [999, '1201:a7f3c9', 4, 1, 100]]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 12:15:00')
        ->and(TrafficSpendDay::query()->orderByDesc('zone_ref')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->network_day, $fact->campaign_id, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            ['2026-11-16', $campaign->id, '', '1201:a7f3c9', '1.25000000', 40, 2500],
            ['2026-11-16', $campaign->id, '', '', '0.50000000', 3, 900],
        ]);
    // Unasked, the report counts roubles and days of UTC+3.
    expect(Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/stat/report'))->map(fn (array $pair): array => $pair[0]->data())->values()->all())->toBe(array_map(fn (string $day): array => [
        'date_from' => $day, 'date_to' => $day, 'timezone' => 0, 'currency_num' => 840, 'timestep' => 'day', 'group_by' => ['datetime', 'campaign_id', 'zone'], 'metrics' => ['advspent', 'clicks', 'imps'],
    ], ['2026-11-17', '2026-11-16']));
});

it('says a day isn’t whole while its rows cost less than its total, and a day with none is', function () {
    Http::fakeSequence('*/stat/report')
        ->push(['items' => [youtargetRow('2026-11-16', 555, '1201:a7f3c9', 1.25, 40, 2500)], 'summary' => ['advspent' => 1.75]])
        ->push(['items' => [], 'summary' => ['advspent' => null]]);

    expect($this->network->spendForDay($this->session, '2026-11-16', ['555']))->complete->toBeFalse()->rows->toHaveCount(1)
        ->and($this->network->spendForDay($this->session, '2026-11-16', ['555']))->complete->toBeTrue()->rows->toBe([]);
});

it('refuses a report of another shape, never taking it for a day with no spend', function (Closure $spoil) {
    Http::fake(['*/stat/report' => Http::response($spoil(['items' => [youtargetRow('2026-11-16', 555, '1201:a7f3c9', 1.25, 40, 2500)], 'summary' => ['advspent' => 1.25]]))]);

    expect(fn () => $this->network->spendForDay($this->session, '2026-11-16', ['555']))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
})->with([
    'nothing' => [fn (array $report): array => []],
    'no summary' => [fn (array $report): array => ['items' => []]],
    'no total' => [fn (array $report): array => [...$report, 'summary' => []]],
    'another day' => [fn (array $report): array => [...$report, 'items' => [[...$report['items'][0], 'datetime' => '2026-11-15T00:00:00']]]],
    ...collect(['datetime', 'campaign_id', 'zone', 'advspent', 'clicks', 'imps'])->mapWithKeys(fn (string $field): array => ['no '.$field => [fn (array $report): array => [...$report, 'items' => [array_diff_key($report['items'][0], [$field => true])]]]])->all(),
]);

it('reads what a campaign says of itself, leaving out one that isn’t the account’s', function () {
    [$source, $connection] = youtargetSource();
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null, 'devices' => ['mobile']]);
    $other = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '777', 'name' => null]);
    youtargetNetwork([555 => []]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh()->last_error)->toBeNull()
        ->and($campaign->fresh())->name->toBe('Tier 1 popunder')->format->toBe('Pop')->countries->toBe(['US', 'GB'])->devices->toBe(['mobile'])
        ->bid_model->toBe('cpm')->bid_mobile->toBe('1.500000')->bid_desktop->toBe('1.500000')->daily_budget->toBe('20.00')
        ->and($other->fresh()->name)->toBeNull();
});

it('says of a price and countries only what they are', function (array $said, array $known) {
    youtargetNetwork([555 => $said]);

    expect($this->network->campaigns($this->session, ['555'])[0])->toMatchObject($known);
})->with([
    'a price a click' => [['payment_model' => 'cpc'], ['bidModel' => 'click', 'bidMobile' => '1.500000']],
    'a price a conversion' => [['payment_model' => 'cpa'], ['bidModel' => null, 'bidMobile' => null]],
    'no daily limit' => [['limit_money_day' => null], ['dailyBudget' => '0.00']],
    // California's code is Canada's.
    'a region' => [['geos' => [['geoname_id' => 6252001, 'code' => 'US'], ['geoname_id' => 5332921, 'code' => 'CA']]], ['countries' => null]],
    'countries it isn’t for' => [['geo_exclude' => true], ['countries' => null]],
]);

it('refuses an account in another currency, on connecting and whenever a campaign says one', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::Youtarget]);
    youtargetNetwork([555 => ['currency_id' => 1]]);

    expect(fn () => app(ConnectTrafficApiAction::class)->connect($this->admin, $source, ['api_token' => 't']))->toThrow(CannotManageTrafficException::class, TrafficConnectorFailure::Currency->message())
        ->and(fn () => $this->network->campaigns($this->session, ['555']))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::Currency));
});

it('knows the account by its name, and a wrong token for one', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::Youtarget]);
    Http::fakeSequence('*')
        ->push(['name' => 'The owner', 'email' => 'owner@site.example'])
        ->push(['items' => [], 'page_info' => ['has_next' => false]])
        ->push(['message' => 'Authorization required'], 401);

    expect($this->network->verify($this->session))->label->toBe('The owner')->currency->toBe('USD')
        ->and(fn () => app(ConnectTrafficApiAction::class)->connect($this->admin, $source, ['api_token' => 't']))->toThrow(CannotManageTrafficException::class, TrafficConnectorFailure::Auth->message());
});

it('blocks zones on a list of the campaign’s own, unlinks it when the last one goes, and takes it up again', function () {
    [$source] = youtargetSource();
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    // One the administrator shares with other campaigns, and one of zones to allow.
    $lists = $theirs = [
        3 => ['name' => 'Losing zones', 'condition' => 'deny', 'items' => ['1201:old'], 'on' => [555, 999]],
        4 => ['name' => 'Best zones', 'condition' => 'allow', 'items' => ['1201:best'], 'on' => [555]],
    ];
    youtargetNetwork([555 => []], $lists);
    $act = app(BlockTrafficRefsAction::class);
    $sync = fn () => $this->artisan('traffic:sync-networks')->assertSuccessful();
    $own = 'Campaign 555: blocked by '.site_name();

    $act->block($this->admin, $source, TrafficBlockLevel::Zone, ['1201:a7f3c9', '1415:', 'a click made up'], null, true);
    $sync();

    expect($lists)->toBe($theirs + [5 => ['name' => $own, 'condition' => 'deny', 'items' => ['1201:a7f3c9', '1415:'], 'on' => [555]]])
        ->and(TrafficBlock::query()->orderBy('id')->pluck('network_state')->all())->toBe([TrafficBlockNetworkState::Applied, TrafficBlockNetworkState::Applied, TrafficBlockNetworkState::Failed]);

    $act->block($this->admin, $source, TrafficBlockLevel::Zone, ['1415:9f00ab'], null, true);
    $sync();

    expect($lists[5]['items'])->toBe(['1201:a7f3c9', '1415:', '1415:9f00ab']);

    TrafficBlock::query()->get()->each(fn (TrafficBlock $block) => $act->unblock($this->admin, $block));
    $sync();

    // No list may be empty: the last zones stay on one no campaign has.
    expect($lists[5]['on'])->toBe([])->and(TrafficBlock::query()->count())->toBe(0);

    $act->block($this->admin, $source, TrafficBlockLevel::Zone, ['1415:9f00ab'], null, true);
    $sync();

    expect($lists)->toBe($theirs + [5 => ['name' => $own, 'condition' => 'deny', 'items' => ['1415:9f00ab'], 'on' => [555]]]);
});

it('reads the zones blocked in the network’s own panel, on a list or among the coefficients, and unblocks them there', function () {
    [$source, $connection] = youtargetSource();
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    $lists = [
        3 => ['name' => 'Losing zones', 'condition' => 'deny', 'items' => ['1201:a', '1201:b'], 'on' => [555]],
        4 => ['name' => 'Losing sites', 'target_type' => 'domain', 'condition' => 'deny', 'items' => ['site.example'], 'on' => [555]],
        6 => ['name' => 'Selective coeffs of campaign Tier 1 popunder', 'status' => 'selective_coeffs', 'condition' => 'deny', 'items' => ['1201:off'], 'on' => [555]],
    ];
    youtargetNetwork([555 => []], $lists);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect(TrafficBlock::query()->orderBy('ref')->get()->map(fn (TrafficBlock $block): array => [$block->ref, $block->method])->all())->toBe([['1201:a', TrafficBlockMethod::Panel], ['1201:b', TrafficBlockMethod::Panel], ['1201:off', TrafficBlockMethod::Panel]])
        ->and($this->network->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, [], ['1201:a', '1201:off']))->applied->toBeTrue()->listed->toBe(['1201:b'])
        ->and($lists[3]['items'])->toBe(['1201:b'])
        ->and($lists[6]['items'])->toBe([]);
});

it('writes nothing for a campaign that isn’t the account’s, or from lists it doesn’t understand', function (array $campaigns, ?array $answer, TrafficConnectorFailure $failure) {
    if ($answer !== null) {
        Http::fake(['*/filters?*' => Http::response($answer)]);
    }

    youtargetNetwork($campaigns);

    expect(fn () => $this->network->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['1201:a'], []))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
})->with([
    'somebody else’s' => [[], null, TrafficConnectorFailure::Rejected],
    'no lists' => [[555 => []], ['page_info' => ['has_next' => false]], TrafficConnectorFailure::UnexpectedResponse],
    'no word of another page' => [[555 => []], ['items' => []], TrafficConnectorFailure::UnexpectedResponse],
    'a list without its zones' => [[555 => []], ['items' => [['id' => 3, 'name' => 'Losing zones', 'target_type' => 'zone_id', 'condition' => 'deny']], 'page_info' => ['has_next' => false]], TrafficConnectorFailure::UnexpectedResponse],
    'a list that doesn’t say if it blocks' => [[555 => []], ['items' => [['id' => 3, 'name' => 'Losing zones', 'target_type' => 'zone_id', 'items' => ['1201:a']]], 'page_info' => ['has_next' => false]], TrafficConnectorFailure::UnexpectedResponse],
]);

/**
 * A connected source of Youtarget.
 *
 * @return array{0: TrafficSource, 1: TrafficApiConnection}
 */
function youtargetSource(): array
{
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::Youtarget, 'block_level' => TrafficBlockLevel::Zone]);

    return [$source, TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::Youtarget, 'credentials' => ['api_token' => 't'], 'next_sync_at' => now()->addHour(), 'backfill_cursor' => null])];
}

/** A row of `POST /stat/report` by day, campaign and zone (YoutargetStatReportItem). */
function youtargetRow(string $day, int $campaign, ?string $zone, float|int $spent, int $clicks, int $impressions): array
{
    return ['datetime' => $day.'T00:00:00', 'campaign_id' => $campaign, 'zone' => $zone, 'advspent' => $spent, 'clicks' => $clicks, 'imps' => $impressions];
}

/**
 * Youtarget: the campaigns given, by ID, the lists and what they are linked
 * to, which change as the calls change them, and a day's report.
 *
 * @param  array<int, array<string, mixed>>  $campaigns
 * @param  array<int, array<string, mixed>>  $lists  by ID, `on` being the campaigns each is linked to
 * @param  (Closure(string): list<array{0: int, 1: string|null, 2: float|int, 3: int, 4: int}>)|null  $spent  a day's campaigns and zones: what each cost, its clicks and impressions
 */
function youtargetNetwork(array $campaigns = [], array &$lists = [], ?Closure $spent = null): void
{
    $page = fn (array $items): array => ['page_info' => ['num_pages' => 1, 'has_next' => false, 'has_previous' => false, 'total_count' => count($items)], 'items' => $items];

    Http::fake(['advert-cabinet.youtarget.com/api/v2/*' => function (Request $request) use ($campaigns, &$lists, $spent, $page) {
        $path = substr((string) parse_url($request->url(), PHP_URL_PATH), strlen('/api/v2'));
        $query = (string) parse_url($request->url(), PHP_URL_QUERY);
        parse_str($query, $asked);
        // An ID is repeated without brackets, which PHP reads the last of.
        preg_match_all('/(?:^|&)id=(\d+)/', $query, $ids);
        $found = $ids[1] === [] ? $campaigns : array_intersect_key($campaigns, array_flip($ids[1]));
        $said = fn (int $id): array => [
            'id' => $id, 'name' => 'Tier 1 popunder', 'status' => 'start', 'ad_format' => 'pop', 'payment_model' => 'smart_cpm', 'cost' => 1.5, 'currency_id' => 3, 'limit_money_day' => 20.0,
            'geos' => [['geoname_id' => 6252001, 'code' => 'US'], ['geoname_id' => 2635167, 'code' => 'GB']], 'geo_exclude' => false, ...$campaigns[$id],
        ];

        if ($path === '/stat/report') {
            $rows = array_map(fn (array $of): array => youtargetRow($request['date_from'], ...$of), $spent === null ? [] : $spent($request['date_from']));

            return Http::response(['items' => $rows, 'summary' => ['advspent' => array_sum(array_column($rows, 'advspent')), 'clicks' => 0, 'imps' => 0]]);
        }

        if ($path === '/geos') {
            return Http::response($page(array_values(array_filter([['geoname_id' => 6252001, 'country_en' => 'United States'], ['geoname_id' => 2635167, 'country_en' => 'United Kingdom']], fn (array $country): bool => in_array($country['geoname_id'], $request['geoname_ids'], true)))));
        }

        if ($path === '/filters' && $request->method() === 'GET') {
            return Http::response($page(array_values(array_map(
                fn (int $id, array $list): array => ['id' => $id, 'target_type' => 'zone_id', 'is_autocreated' => false, ...array_diff_key($list, ['on' => 0, 'status' => 0])],
                array_keys($those = array_filter($lists, fn (array $list): bool => $list['condition'] === $asked['condition'] && ($list['status'] ?? 'user') === $asked['status']
                    && (! isset($asked['object_id']) || in_array((int) $asked['object_id'], $list['on'], true)) && str_contains($list['name'], $asked['search_term'] ?? ''))),
                $those,
            ))));
        }

        if ($path === '/filters') {
            $lists[max(0, ...array_keys($lists)) + 1] = ['name' => $request['name'], 'condition' => $request['condition'], 'items' => $request['items'], 'on' => []];

            return Http::response(['id' => max(array_keys($lists))], 201);
        }

        if ($path === '/selective_coeffs/filter') {
            foreach ($lists as &$list) {
                $list['items'] = ($list['status'] ?? '') === 'selective_coeffs' ? array_values(array_diff($list['items'], [$request['zone_id']])) : $list['items'];
            }

            return Http::response('', 204);
        }

        if (preg_match('#^/filters/(add_remove/)?(\d+)$#', $path, $match) === 1) {
            $list = &$lists[(int) $match[2]];
            match (true) {
                $match[1] === '' => $list['items'] = $request['items'],
                $request->method() === 'POST' => $list['on'][] = $request['obj_id'],
                default => $list['on'] = array_values(array_diff($list['on'], [(int) $asked['obj_id']])),
            };

            return Http::response('', 204);
        }

        return match (true) {
            $path === '/user/detail' => Http::response(['name' => 'The owner', 'email' => 'owner@site.example']),
            $path === '/campaigns', $path === '/campaigns/targeting_list' => Http::response($page(array_map($said, array_keys($found)))),
            preg_match('#^/campaigns/(\d+)/limits$#', $path, $match) === 1 => Http::response($said((int) $match[1])),
        };
    }]);
}
