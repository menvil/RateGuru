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
use App\Services\Traffic\Connectors\AdsCompassConnector;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorSession;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * AdsCompass answers here as its API file does ("ADMY API v3"): what is asked
 * for under `data`, a list with its pages beside it, a report with its total.
 * How it refuses isn't in the file: the statuses here are the usual ones.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['api_key' => 'k']);
    $this->connector = new AdsCompassConnector;
});

afterEach(function () {
    // Never a bid, a budget, a campaign started or stopped, nor money: what is written is lists of sources, and which of them a campaign has.
    Http::assertNotSent(fn (Request $request): bool => match (true) {
        in_array($request->method(), ['GET', 'POST'], true) => false,
        preg_match('#/api/v4/api/campaigns/\d+\?#', $request->url()) === 1 => $request->method() !== 'PUT' || array_diff(array_keys($request->data()), ['optlist_source_id_type', 'optlist_source_id', 'smart_opt_list_source_id']) !== [],
        default => preg_match('#/api/v4/api/(opt-lists/\d+|smart-opt-lists/(\d+/items)?)\?#', $request->url()) !== 1,
    });
});

it('reads a turn: a day by campaign and then by source, what the campaigns say of themselves and whom they block', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::AdsCompass, 'preset_key' => 'adscompass', 'link_params' => config('traffic_presets.presets.adscompass.link_params')]);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::AdsCompass, 'credentials' => ['api_key' => 'k'], 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null]);

    foreach (['404', 'made-up', '99999999999'] as $unknown) {
        TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => $unknown, 'name' => null]);
    }

    $campaigns = [555 => ['optlist_source_id_type' => 2, 'optlist_source_id' => [1, 2], 'smart_opt_list_source_id' => [7]]];
    $plain = [1 => ['Bad for everyone', "a1b2\nc3d4\n"], 2 => ['Switched off', 'e5f6', false]];
    $smart = [7 => ['By a rule', ['c3d4', '77']]];
    adsCompassNetwork($campaigns, $plain, $smart, ['2026-11-16' => [
        // Of the same account, sent elsewhere.
        556 => [adsCompassRow('a1b2', 4, 1, 1)],
        555 => [adsCompassRow('a1b2', 1.25, 40, 2500), adsCompassRow('77', 0.5, 10, 900), adsCompassRow('only-asked', 0, 0, 0)],
    ]]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->block_lists_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 12:15:00')
        ->and(TrafficSpendDay::query()->orderBy('site_ref')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '2026-11-16', '77', '', '0.50000000', 10, 900],
            [$campaign->id, '2026-11-16', 'a1b2', '', '1.25000000', 40, 2500],
        ])
        ->and($campaign->fresh())->name->toBe('API Campaign')->format->toBe('Popunder')->countries->toBe(['DE', 'US'])->devices->toBe(['mobile'])
        ->bid_model->toBe('click')->bid_mobile->toBe('0.000650')->daily_budget->toBe('10.00')
        ->and(TrafficBlock::query()->orderBy('ref')->get()->map(fn (TrafficBlock $block): array => [$block->level, $block->ref, $block->method])->all())->toBe([
            [TrafficBlockLevel::Site, '77', TrafficBlockMethod::Panel],
            [TrafficBlockLevel::Site, 'a1b2', TrafficBlockMethod::Panel],
            [TrafficBlockLevel::Site, 'c3d4', TrafficBlockMethod::Panel],
        ]);
    // Only the campaign that cost something is asked for by source.
    expect(Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/bysources?'))->map(fn (array $pair): string => (string) parse_url($pair[0]->url(), PHP_URL_QUERY))->values()->all())
        ->toBe(['token=k&from=2026-11-16&to=2026-11-16&campaign_id=555&sort.field=source_id&pagination.page=1&pagination.perpage=5000']);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/campaigns/?token=k') && $request->method() === 'POST' && collect($request->data()['id'])->sort()->values()->all() === [404, 555]);
    // A body with nothing in it is an object all the same.
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/opt-lists/1?') && $request->body() === '{}');
});

it('reads every page of a day, and closes it once its sources add up to the campaign, and the campaigns to the account', function (float $cost, float $total, bool $complete, array $sources) {
    Http::fake([
        '*/bydatecampaigns?*' => adsCompassAnswer([['campaign_id' => 555, 'date' => '2026-11-16', 'balance' => $cost, 'clicks' => 5, 'imps' => 50]], ['total' => ['balance' => $total]]),
        '*/bysources?*' => function (Request $request) {
            preg_match('/pagination\.page=(\d+)/', $request->url(), $page);

            return adsCompassAnswer(array_slice(array_map(fn (int $n): array => adsCompassRow('s'.$n, 0.1, 1, 10), range(1, 5)), 2 * ((int) $page[1] - 1), 2), ['pagination' => ['current_page' => (int) $page[1], 'last_page' => 3, 'total' => 5]]);
        },
    ]);

    $report = $this->connector->spendForDay($this->session, '2026-11-16', ['555']);

    expect(array_column($report->rows, 'site'))->toBe($sources)->and($report->complete)->toBe($complete);
})->with([
    'whole' => [0.5, 0.5, true, ['s1', 's2', 's3', 's4', 's5']],
    'a source short' => [0.6, 0.6, false, ['s1', 's2', 's3', 's4', 's5', '']],
    'a campaign short' => [0.5, 0.9, false, ['s1', 's2', 's3', 's4', 's5']],
]);

it('takes a day nothing was spent for one, and an answer of another shape for no report', function (array $day, array $sources, bool $read) {
    Http::fake(['*/bydatecampaigns?*' => Http::response($day), '*/bysources?*' => Http::response($sources)]);
    $spend = fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['555']);

    $read
        ? expect($spend())->complete->toBeTrue()->rows->toBe([])
        : expect($spend)->toThrow(adsCompassFailure(TrafficConnectorFailure::UnexpectedResponse));
})->with(function () {
    $row = ['campaign_id' => 555, 'date' => '2026-11-16', 'balance' => 1, 'price' => 0, 'clicks' => 1, 'imps' => 1];
    $spent = ['data' => [$row], 'total' => ['balance' => 1]];
    $source = adsCompassRow('a1b2', 1, 1, 1);

    return [
        'nothing spent' => [['data' => [], 'total' => ['balance' => 0]], [], true],
        'nothing spent, and nothing for it' => [['data' => null, 'total' => ['balance' => 0]], [], true],
        'no rows' => [['total' => ['balance' => 0]], [], false],
        'rows missing' => [['data' => null, 'total' => ['balance' => 3]], [], false],
        'no total' => [['data' => [$row]], [], false],
        'another day' => [['data' => [[...$row, 'date' => '2026-11-15']], 'total' => ['balance' => 1]], [], false],
        'no cost, only what the conversions brought' => [['data' => [array_diff_key([...$row, 'price' => 1], ['balance' => 0])], 'total' => ['balance' => 1]], [], false],
        'no pages' => [$spent, ['data' => [$source]], false],
        'fewer sources than there are' => [$spent, ['data' => [], 'pagination' => ['total' => 2]], false],
        'no source' => [$spent, ['data' => [array_diff_key($source, ['source_id' => 0])], 'pagination' => ['total' => 1]], false],
    ];
});

it('names the account a key opens', function (array $answer, ?string $label) {
    Http::fake(['*/profile/?token=k' => Http::response($answer)]);

    $label === null
        ? expect(fn () => $this->connector->verify($this->session))->toThrow(adsCompassFailure(TrafficConnectorFailure::UnexpectedResponse))
        : expect($this->connector->verify($this->session))->label->toBe($label)->currency->toBe('USD');
})->with([
    'by its name' => [['data' => ['id' => 123, 'name' => 'Buyer', 'balance' => 10.5, 'campaigns_balance' => 1]], 'Buyer'],
    'without one' => [['data' => ['id' => 123, 'name' => '']], 'AdsCompass account 123'],
    'not said' => [['data' => null], null],
]);

it('takes a refusal of the report for one of the key, and beside it for one of what was asked', function (int $status, TrafficConnectorFailure $report, TrafficConnectorFailure $beside) {
    Http::fake(['*' => Http::response([['type' => 'validation.error', 'path' => []]], $status)]);

    expect(fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['555']))->toThrow(adsCompassFailure($report))
        ->and(fn () => $this->connector->campaigns($this->session, ['555']))->toThrow(adsCompassFailure($beside));
})->with([
    'the key' => [401, TrafficConnectorFailure::Auth, TrafficConnectorFailure::Auth],
    'no right to it' => [403, TrafficConnectorFailure::Auth, TrafficConnectorFailure::Rejected],
    'too many calls' => [429, TrafficConnectorFailure::RateLimited, TrafficConnectorFailure::RateLimited],
    'a wrong field' => [422, TrafficConnectorFailure::Rejected, TrafficConnectorFailure::Rejected],
]);

it('reads a campaign for what it says of itself', function (array $says, array $expected) {
    $campaigns = [555 => $says, 556 => []];
    $plain = $smart = [];
    adsCompassNetwork($campaigns, $plain, $smart);

    $read = $this->connector->campaigns($this->session, ['555', '404']);

    expect(array_map(fn ($campaign): array => [$campaign->id, $campaign->format, $campaign->countries, $campaign->devices, $campaign->bidModel, $campaign->bidMobile, $campaign->dailyBudget], $read))->toBe([['555', ...$expected]])
        ->and($this->connector->campaigns($this->session, ['made-up']))->toBe([]);
})->with([
    'by the thousand, everywhere, without a limit' => [['traffic_type' => 4, 'payment_type' => 0, 'price' => 0.5, 'geo_filter_map_type' => 0, 'geo_filter_map' => [], 'filter_platforms' => 0, 'daily_budget' => 0], ['Banner', [], [], 'cpm', '0.500000', '0.00']],
    'in a region of a country, on phones and computers' => [['traffic_type' => 8, 'geo_filter_map' => ['US' => ['California' => []]], 'filter_platforms' => 4], ['In-page push', ['US'], [], 'click', '0.000650', '10.00']],
    'everywhere but in some countries, on TVs' => [['geo_filter_map_type' => 2, 'filter_platforms' => 3], ['Popunder', null, null, 'click', '0.000650', '10.00']],
    'of a kind its file doesn’t number' => [['traffic_type' => 99, 'payment_type' => 7], [null, ['DE', 'US'], ['mobile'], null, null, '10.00']],
]);

it('puts what it blocks on a list of the campaign’s own, never on one it shares, and takes a source off whichever holds it', function () {
    $campaigns = [555 => ['optlist_source_id_type' => 2, 'optlist_source_id' => [1], 'smart_opt_list_source_id' => [7]]];
    $plain = [1 => ['Bad for everyone', "s1\ns2"]];
    $smart = [7 => ['By a rule', ['s3']]];
    adsCompassNetwork($campaigns, $plain, $smart);
    $own = site_name().': blocked in campaign 555';
    $block = fn (array $add, array $remove = []) => $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, $add, $remove);

    expect($block(['s2', 's4', 'made up']))->applied->toBeFalse()->listed->toBe(['s1', 's2', 's3', 's4'])
        ->and($plain[1][1])->toBe("s1\ns2")
        ->and($smart)->toBe([7 => ['By a rule', ['s3']], 8 => [$own, ['s4']]])
        ->and($campaigns[555])->toBe(['optlist_source_id_type' => 2, 'optlist_source_id' => [1], 'smart_opt_list_source_id' => [7, 8]])
        // The next ones go to the same.
        ->and($block(['s5'], ['s1', 's3', 's4']))->applied->toBeTrue()
        ->and($plain[1][1])->toBe('s2')
        ->and($smart)->toBe([7 => ['By a rule', []], 8 => [$own, ['s5']]])
        // A plain list can't be left without a source: this one keeps its last, while the rest of the change goes.
        ->and($block(['s6'], ['s2', 's5']))->applied->toBeFalse()->listed->toBe(['s2', 's6'])
        // The campaign itself is changed once, in what differs alone: a change of it may send its creatives back to moderation.
        ->and(adsCompassEdits())->toBe([['smart_opt_list_source_id' => [7, 8]]]);

    // Taken from the campaign in the panel, it would bring back what was let go there.
    $campaigns[555]['smart_opt_list_source_id'] = [];

    expect($block(['s7']))->applied->toBeTrue()->listed->toBe(['s2', 's7'])
        ->and($campaigns[555]['smart_opt_list_source_id'])->toBe([9]);
    // Never cleared by itself.
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && $request->data() === ['type' => 1, 'name' => $own, 'period_clean' => 0]);
});

it('blocks on a campaign that blocked nothing, and switches on no list it had', function (?array $had, array $edit) {
    $campaigns = [555 => ['optlist_source_id_type' => 0, 'optlist_source_id' => $had, 'smart_opt_list_source_id' => null]];
    $plain = [4 => ['Kept for later', 's9']];
    $smart = [];
    adsCompassNetwork($campaigns, $plain, $smart);

    expect($this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['s1'], ['s2']))->applied->toBeTrue()->listed->toBe(['s1'])
        ->and(adsCompassEdits())->toBe([$edit]);
})->with([
    'without a list' => [null, ['optlist_source_id_type' => 2, 'smart_opt_list_source_id' => [1]]],
    'with one switched off' => [[4], ['optlist_source_id_type' => 2, 'optlist_source_id' => [], 'smart_opt_list_source_id' => [1]]],
]);

it('changes no campaign that has a list of that name already', function () {
    $campaigns = [555 => ['optlist_source_id_type' => 2, 'optlist_source_id' => [], 'smart_opt_list_source_id' => [7]]];
    $plain = [];
    $smart = [7 => [site_name().': blocked in campaign 555', []]];
    adsCompassNetwork($campaigns, $plain, $smart);

    expect($this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['s1'], []))->applied->toBeTrue()->listed->toBe(['s1'])
        ->and(adsCompassEdits())->toBe([]);
});

it('leaves alone a campaign whose lists are to allow, and one it can’t read', function (array $says, TrafficConnectorFailure $failure) {
    $campaigns = [555 => $says, 556 => ['optlist_source_id_type' => 0]];
    $plain = [1 => ['Two on a line', 's1 s2'], 2 => ['Not said', null]];
    $smart = [];
    adsCompassNetwork($campaigns, $plain, $smart);

    expect(fn () => $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['s3'], []))->toThrow(adsCompassFailure($failure));
    Http::assertNotSent(fn (Request $request): bool => in_array($request->method(), ['PUT', 'DELETE'], true));

    $read = $this->connector->blockLists($this->session, ['555', '404', 'made-up', '556'], TrafficBlockLevel::Site);

    expect($read->lists)->toBe([556 => []])
        ->and($read->failure?->campaignId)->toBe($failure === TrafficConnectorFailure::Unsupported ? null : '555');
})->with([
    'lists to allow' => [['optlist_source_id_type' => 1, 'optlist_source_id' => [1], 'smart_opt_list_source_id' => []], TrafficConnectorFailure::Unsupported],
    'nothing said of what they do' => [['optlist_source_id' => [], 'smart_opt_list_source_id' => []], TrafficConnectorFailure::UnexpectedResponse],
    'nothing said of the smart ones' => [['optlist_source_id_type' => 2, 'optlist_source_id' => []], TrafficConnectorFailure::UnexpectedResponse],
    'a list there is none of' => [['optlist_source_id_type' => 2, 'optlist_source_id' => [], 'smart_opt_list_source_id' => [9]], TrafficConnectorFailure::UnexpectedResponse],
    'a list written otherwise than a source a line' => [['optlist_source_id_type' => 2, 'optlist_source_id' => [1], 'smart_opt_list_source_id' => []], TrafficConnectorFailure::UnexpectedResponse],
    'a list without its sources' => [['optlist_source_id_type' => 2, 'optlist_source_id' => [2], 'smart_opt_list_source_id' => []], TrafficConnectorFailure::UnexpectedResponse],
]);

/**
 * What was sent to change a campaign itself, in the order it went.
 *
 * @return list<array<string, mixed>>
 */
function adsCompassEdits(): array
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'PUT' && str_contains($request->url(), '/campaigns/'))->map(fn (array $pair): array => $pair[0]->data())->values()->all();
}

/** Holds a connector's failure to the reason expected. */
function adsCompassFailure(TrafficConnectorFailure $failure): Closure
{
    return fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure);
}

/** An answer of AdsCompass', what it holds under `data`, with what is beside it. */
function adsCompassAnswer(?array $data, array $beside = []): mixed
{
    return Http::response(['data' => $data, ...$beside]);
}

/** A row of the report by source; its conversions brought more than it cost. */
function adsCompassRow(string $source, float $cost, int $clicks, int $impressions): array
{
    return ['source_id' => $source, 'requests' => 5000, 'responses' => 3000, 'imps' => $impressions, 'clicks' => $clicks, 'cpc' => 0.001, 'balance' => $cost, 'price' => $cost + 3, 'conversions' => 1];
}

/**
 * AdsCompass as its API file describes it: the campaigns given, by ID, each
 * with the fields a test names over the file's; and its lists, plain — a name,
 * the sources a line each, and whether it is switched on — and smart — a name
 * and the sources — changed as the calls change them.
 *
 * @param  array<int, array<string, mixed>>  $campaigns
 * @param  array<int, array{0: string, 1: string|null, 2?: bool}>  $plain
 * @param  array<int, array{0: string, 1: list<string>}>  $smart
 * @param  array<string, array<int, list<array<string, mixed>>>>  $days  a day by source, by the day and the campaign
 */
function adsCompassNetwork(array &$campaigns, array &$plain, array &$smart, array $days = []): void
{
    $made = 0;
    Http::fake(['backapi.space/api/v4/api/*' => function (Request $request) use (&$campaigns, &$plain, &$smart, &$made, $days) {
        $path = str_replace('/api/v4/api', '', (string) parse_url($request->url(), PHP_URL_PATH));
        // As it is written: PHP would read the dots in its names as underscores.
        parse_str(str_replace('.', '-', (string) parse_url($request->url(), PHP_URL_QUERY)), $query);
        $sent = $request->method() === 'GET' ? [] : $request->data();
        $refused = fn (int $status = 404) => Http::response([['type' => 'validation.not_found', 'path' => ['id']]], $status);
        $page = fn (array $all) => adsCompassAnswer($all, ['pagination' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 5000, 'from' => 1, 'to' => count($all), 'total' => count($all)]]);
        preg_match('#^(/[a-z-]+/)(\d+)?(/items)?$#', $path, $named);
        $id = (int) ($named[2] ?? 0);

        switch ($request->method().' '.($named === [] ? $path : $named[1].($id === 0 ? '' : '#').($named[3] ?? ''))) {
            case 'GET /campaigns/report/bydatecampaigns':
                $rows = array_map(fn (int $id, array $rows): array => ['campaign_id' => $id, 'date' => $query['from'], 'balance' => array_sum(array_column($rows, 'balance')), 'price' => 12.5, 'clicks' => 1, 'imps' => 1], array_keys($days[$query['from']] ?? []), $days[$query['from']] ?? []);

                return adsCompassAnswer($rows, ['total' => ['balance' => array_sum(array_column($rows, 'balance')), 'price' => 25]]);
            case 'GET /campaigns/report/bysources':
                return $page($days[$query['from']][(int) $query['campaign_id']]);
            case 'POST /campaigns/':
                // Every campaign, though some were asked for: another's is never taken for one of them.
                return $page(array_map(fn (int $id): array => [
                    'id' => $id, 'name' => 'API Campaign', 'traffic_type' => 0, 'geo_filter_map_type' => 1, 'geo_filter_map' => ['DE' => [], 'US' => []], 'filter_platforms' => 2, 'payment_type' => 1, 'price' => 0.00065, 'daily_budget' => 10,
                    ...$campaigns[$id],
                ], array_keys($campaigns)));
            case 'POST /campaigns/#':
                return isset($campaigns[$id]) ? adsCompassAnswer(['id' => $id, ...$campaigns[$id]]) : $refused();
            case 'PUT /campaigns/#':
                $campaigns[$id] = [...$campaigns[$id], ...$sent];

                return adsCompassAnswer(['id' => $id, ...$campaigns[$id]]);
            case 'POST /opt-lists/#':
                return isset($plain[$id]) ? adsCompassAnswer(['id' => $id, 'name' => $plain[$id][0], 'type' => 1, 'active' => $plain[$id][2] ?? true, 'value' => $plain[$id][1]]) : $refused();
            case 'PUT /opt-lists/#':
                if (($sent['value'] ?? '') === '' || $sent['name'] !== $plain[$id][0]) {
                    return $refused(422);
                }

                $plain[$id][1] = $sent['value'];

                return adsCompassAnswer(['id' => $id, 'name' => $sent['name'], 'type' => 1, 'value' => $sent['value']]);
            case 'POST /smart-opt-lists/':
                return $page(array_map(fn (int $id): array => ['id' => $id, 'name' => $smart[$id][0]], $sent['id']));
            case 'PUT /smart-opt-lists/':
                // A number is never given twice, whatever was deleted since.
                $id = $made = max([$made, ...array_keys($smart)]) + 1;
                $smart[$id] = [$sent['name'], []];

                return adsCompassAnswer(['id' => $id, 'name' => $sent['name'], 'type' => 1, 'period_clean' => 0]);
            case 'POST /smart-opt-lists/#/items':
                return isset($smart[$id]) ? $page(array_map(fn (string $source): array => ['value' => $source, 'updated_at' => '2026-11-16T00:00:00Z'], $smart[$id][1])) : $refused();
            case 'PUT /smart-opt-lists/#/items':
                $smart[$id][1] = [...$smart[$id][1], ...$sent['value']];

                return adsCompassAnswer([]);
            case 'DELETE /smart-opt-lists/#/items':
                $smart[$id][1] = array_values(array_diff($smart[$id][1], $sent['value']));

                return adsCompassAnswer([]);
        }

        return $refused();
    }]);
}
