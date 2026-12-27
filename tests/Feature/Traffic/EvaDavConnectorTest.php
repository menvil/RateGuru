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
use App\Services\Traffic\Connectors\EvaDavConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * EvaDav answers here as its API file does
 * (https://evadavapi.com/api/annotation/v2.2): what is asked for under
 * `data`, in pages with their `total`; the sources a campaign blocks in
 * audiences it names; and refuses as it does without a key.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['api_key' => 'k']);
    $this->connector = new EvaDavConnector;
});

afterEach(function () {
    // Never a bid, a budget, a campaign started or stopped, nor money: what is written is audiences, and which of them a campaign blocks by.
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET' && preg_match('#/api/v2\.2/advertiser/(stats/(campaign|source)|campaigns/(list|update-audiences)|sources/(add|delete)|audiences/create)(\?|$)#', $request->url()) !== 1);
});

it('reads a turn: a day by campaign and then by source, what the campaigns say of themselves and whom they block', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::EvaDav, 'preset_key' => 'evadav', 'link_params' => config('traffic_presets.presets.evadav.link_params')]);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::EvaDav, 'credentials' => ['api_key' => 'k'], 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null]);

    foreach (['404', 'made-up'] as $unknown) {
        TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => $unknown, 'name' => null]);
    }

    $campaigns = [555 => ['black' => [1, 2]]];
    $audiences = [1 => ['Bad for everyone', ['s552_1', 's712']], 2 => ['More of them', ['s552_1']]];
    evadavNetwork($campaigns, $audiences, ['16.11.2026' => [
        // Of the same account, sent elsewhere.
        556 => [evadavRow('s552_245836', 4, 1, 1)],
        555 => [evadavRow('s755_248926-246349', 1.25, 40, 2500), evadavRow('s552', 0.5, 10, 900)],
    ]]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->block_lists_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 12:15:00')
        ->and(TrafficSpendDay::query()->orderBy('site_ref')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '2026-11-16', 's552', 's552', '0.50000000', 10, 900],
            [$campaign->id, '2026-11-16', 's755', 's755_248926-246349', '1.25000000', 40, 2500],
        ])
        ->and($campaign->fresh())->name->toBe('API Campaign')->format->toBe('Popunder')->countries->toBe(['ES', 'US'])->daily_budget->toBe('10.00')
        ->and(TrafficBlock::query()->orderBy('ref')->get()->map(fn (TrafficBlock $block): array => [$block->level, $block->ref, $block->method])->all())->toBe([
            [TrafficBlockLevel::Zone, 's552_1', TrafficBlockMethod::Panel],
            [TrafficBlockLevel::Zone, 's712', TrafficBlockMethod::Panel],
        ]);
    // Only the campaign that cost something is asked for by source.
    expect(Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/stats/source'))->map(fn (array $pair): array => $pair[0]->data())->values()->all())->toBe([['day' => '16.11.2026', 'campaignId' => 555]]);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('X-Api-Key', 'k') && str_contains($request->url(), '/campaigns/list?extended=1') && collect($request->data()['CampaignsFilter']['campaignIds'])->sort()->values()->all() === [404, 555]);
});

it('reads every page of a day, by the size the network gives a page, and closes it once its sources add up to the campaign', function (float $cost, bool $complete) {
    $asked = [];
    Http::fake([
        '*/stats/campaign?*' => evadavAnswer(['stat' => [['campaign' => 'API Campaign', 'campaignId' => 555, 'cost' => $cost]], 'total' => 1]),
        '*/stats/source?*' => function (Request $request) use (&$asked) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $asked[] = [$query['limit'], $query['offset']];

            return evadavAnswer(['stat' => array_slice(array_map(fn (int $n): array => evadavRow('s'.$n.'_a', 0.1, 1, 10), range(1, 5)), (int) $query['offset'], 2), 'total' => 5]);
        },
    ]);

    $report = $this->connector->spendForDay($this->session, '2026-11-16', ['555']);

    expect($asked)->toBe([['1000', '0'], ['1000', '2'], ['1000', '4']])
        ->and(array_column($report->rows, 'zone'))->toBe([...['s1_a', 's2_a', 's3_a', 's4_a', 's5_a'], ...($complete ? [] : [''])])
        ->and($report->complete)->toBe($complete);
})->with(['whole' => [0.5, true], 'a source short' => [0.6, false]]);

it('takes a day nothing was spent for one, and an answer of another shape for no report', function (array $day, array $sources, bool $read) {
    Http::fake(['*/stats/campaign?*' => evadavAnswer($day), '*/stats/source?*' => evadavAnswer($sources)]);
    $spend = fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['555']);

    $read
        ? expect($spend())->complete->toBeTrue()->rows->toBe([])
        : expect($spend)->toThrow(evadavFailure(TrafficConnectorFailure::UnexpectedResponse));
})->with(function () {
    $spent = ['stat' => [['campaignId' => 555, 'cost' => 1]], 'total' => 1];

    return [
        'nothing spent' => [['stat' => [], 'total' => 0], [], true],
        'no rows' => [['total' => 0], [], false],
        'no count of them' => [['stat' => []], [], false],
        'rows missing' => [['stat' => [], 'total' => 3], [], false],
        'a campaign by its name' => [['stat' => [['campaign' => 'API Campaign', 'cost' => 1]], 'total' => 1], [], false],
        'no cost' => [['stat' => [['campaignId' => 555]], 'total' => 1], [], false],
        'a source by its name' => [$spent, ['stat' => [evadavRow('cats.example.com', 1, 1, 1)], 'total' => 1], false],
        'no source' => [$spent, ['stat' => [['cost' => 1, 'clicks' => 1, 'impressions' => 1]], 'total' => 1], false],
    ];
});

it('names the account a key opens, and takes a guest for a key refused', function (array $account, string|TrafficConnectorFailure $expected) {
    Http::fake(['*/account/me' => evadavAnswer($account)]);

    is_string($expected)
        ? expect($this->connector->verify($this->session))->label->toBe($expected)->currency->toBe('USD')
        : expect(fn () => $this->connector->verify($this->session))->toThrow(evadavFailure($expected));
})->with([
    'the account' => [['authorized' => true, 'login' => 'buyer'], 'EvaDav account buyer'],
    'a guest' => [['authorized' => false, 'login' => 'guest'], TrafficConnectorFailure::Auth],
    'not said' => [['login' => 'buyer'], TrafficConnectorFailure::UnexpectedResponse],
]);

it('reads why it was refused from the answer, whatever it is sent with', function (array $error, int $status, TrafficConnectorFailure $failure) {
    Http::fake(['*' => Http::response(['success' => false, 'error' => $error], $status)]);

    expect(fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['555']))->toThrow(evadavFailure($failure));
})->with([
    'a wrong key, as it answers' => [['status' => 'error', 'message' => 'Your request was made with invalid credentials.'], 200, TrafficConnectorFailure::Auth],
    'a wrong key, as its file says' => [['name' => 'Unauthorized', 'message' => 'Go away', 'code' => 0, 'status' => 401], 200, TrafficConnectorFailure::Auth],
    'too many calls' => [['name' => 'Too Many Requests', 'message' => 'Rate limit exceeded.', 'code' => 0, 'status' => 429], 429, TrafficConnectorFailure::RateLimited],
    'down' => [['name' => 'Exception', 'message' => 'Oops', 'code' => 0, 'status' => 500], 200, TrafficConnectorFailure::Unavailable],
    'a day it won’t take' => [['name' => 'Bad Request', 'message' => 'Wrong day', 'code' => 0, 'status' => 400], 400, TrafficConnectorFailure::Rejected],
]);

it('reads a campaign for what it says of itself, and leaves the bid to be typed in', function (array $says, array $expected) {
    $campaigns = [555 => $says, 556 => []];
    $audiences = [];
    evadavNetwork($campaigns, $audiences);

    $read = $this->connector->campaigns($this->session, ['555', '404']);

    expect(array_map(fn ($campaign): array => [$campaign->id, $campaign->format, $campaign->countries, $campaign->bidMobile, $campaign->dailyBudget], $read))->toBe([['555', $expected[0], $expected[1], null, $expected[2]]])
        ->and($this->connector->campaigns($this->session, ['made-up']))->toBe([]);
})->with([
    'in-page push without a limit' => [['format' => 'push', 'settings' => ['pushTypes' => ['in_page'], 'country' => ['us' => 0.01], 'budgetLimitDaily' => 0]], ['In-page push', ['US'], '0.00']],
    'both kinds of push, no country named' => [['format' => 'push', 'settings' => ['pushTypes' => ['classic', 'in_page'], 'country' => []]], ['Push', null, null]],
    'its settings not given' => [['settings' => null], ['Popunder', null, null]],
]);

it('puts what it blocks in an audience of the campaign’s own, never in one it shares, and takes a source off whichever holds it', function () {
    $campaigns = [555 => ['black' => [1]]];
    $audiences = [1 => ['Bad for everyone', ['s1_a', 's2_a']]];
    evadavNetwork($campaigns, $audiences);
    $own = site_name().': blocked in campaign 555';

    expect($this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['s2_a', 's3_a', 'cats.example.com'], []))->applied->toBeFalse()->listed->toBe(['s1_a', 's2_a', 's3_a'])
        ->and($audiences)->toBe([1 => ['Bad for everyone', ['s1_a', 's2_a']], 2 => [$own, ['s3_a']]])
        ->and($campaigns[555]['black'])->toBe(['1', '2'])
        // The next ones go to the same.
        ->and($this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['s4_a'], ['s1_a', 's3_a']))->applied->toBeTrue()
        ->and($audiences)->toBe([1 => ['Bad for everyone', ['s2_a']], 2 => [$own, ['s4_a']]])
        ->and($campaigns[555]['black'])->toBe(['1', '2']);

    // Taken from the campaign in the panel, it would bring back what was let go there.
    $campaigns[555]['black'] = [];

    expect($this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['s5_a'], []))->applied->toBeTrue()->listed->toBe(['s5_a'])
        ->and($campaigns[555]['black'])->toBe(['3']);
});

it('leaves alone a campaign that names an audience to allow, and one it can’t read', function (array $named, TrafficConnectorFailure $failure) {
    $campaigns = [556 => []];
    $audiences = [];
    Http::fake(['*/campaigns/get-audiences?id=555' => evadavAnswer($named)]);
    evadavNetwork($campaigns, $audiences);

    expect(fn () => $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['s1_a'], []))->toThrow(evadavFailure($failure));
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');

    $read = $this->connector->blockLists($this->session, ['555', '404', 'made-up', '556'], TrafficBlockLevel::Zone);

    expect($read->lists)->toBe([556 => []])
        ->and($read->failure?->campaignId)->toBe($failure === TrafficConnectorFailure::Unsupported ? null : '555');
})->with([
    'an audience to allow' => [['audiencesBL' => [], 'audiencesWL' => ['3']], TrafficConnectorFailure::Unsupported],
    'nothing of the ones to allow' => [['audiencesBL' => []], TrafficConnectorFailure::UnexpectedResponse],
    'an audience there is none of' => [['audiencesBL' => ['9'], 'audiencesWL' => []], TrafficConnectorFailure::UnexpectedResponse],
]);

/** Holds a connector's failure to the reason expected. */
function evadavFailure(TrafficConnectorFailure $failure): Closure
{
    return fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure);
}

/** An answer of EvaDav's, what it holds under `data`. */
function evadavAnswer(array $data): mixed
{
    return Http::response(['success' => true, 'data' => $data]);
}

/** A row of the statistics by source (AdvertiserStatisticsBySourceResponse). */
function evadavRow(string $source, float $cost, int $clicks, int $impressions): array
{
    return ['source' => $source, 'impressions' => $impressions, 'clicks' => $clicks, 'ctr' => 0.1, 'cpc' => 0.001, 'cost' => $cost, 'leads' => 0, 'cpl' => 0, 'payout' => 0, 'profit' => -$cost, 'roi' => -100, 'winRate' => ''];
}

/**
 * EvaDav as its API file describes it: the campaigns given, by ID, each with
 * the fields a test names over the file's and the audiences it blocks by
 * under `black`; and the audiences, their name and their sources, changed as
 * the calls change them.
 *
 * @param  array<int, array<string, mixed>>  $campaigns
 * @param  array<int, array{0: string, 1: list<string>}>  $audiences
 * @param  array<string, array<int, list<array<string, mixed>>>>  $days  a day's statistics by source, by the day as it is asked for and the campaign
 */
function evadavNetwork(array &$campaigns, array &$audiences, array $days = []): void
{
    Http::fake(['evadavapi.com/api/v2.2/advertiser/*' => function (Request $request) use (&$campaigns, &$audiences, $days) {
        $path = str_replace('/api/v2.2/advertiser', '', (string) parse_url($request->url(), PHP_URL_PATH));
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $refused = fn () => Http::response(['success' => false, 'error' => ['name' => 'Not Found', 'message' => 'Not found', 'code' => 0, 'status' => 404]], 404);
        $sent = $request->method() === 'POST' ? $request->data() : [];
        $page = fn (string $what, array $all) => evadavAnswer([$what => $all, 'total' => count($all), 'limit' => 1000, 'offset' => 0]);

        if (str_starts_with($path, '/campaigns/') && $path !== '/campaigns/list' && ! isset($campaigns[(int) $query['id']])) {
            return $refused();
        }

        $audience = (int) ($sent['audience'] ?? $query['id'] ?? 0);

        if (str_starts_with($path, '/sources/') && ! isset($audiences[$audience])) {
            return $refused();
        }

        switch ($path) {
            case '/stats/campaign':
                return $page('stat', array_map(fn (int $id, array $rows): array => ['campaign' => 'API Campaign', 'campaignId' => $id, 'cost' => array_sum(array_column($rows, 'cost'))], array_keys($days[$sent['day']] ?? []), $days[$sent['day']] ?? []));
            case '/stats/source':
                return $page('stat', $days[$sent['day']][$sent['campaignId']]);
            case '/campaigns/list':
                return $page('campaigns', array_map(fn (int $id): array => [
                    'id' => $id, 'hash' => 'sada674xnx3g2938t2', 'name' => 'API Campaign', 'format' => 'popunder', 'status' => 'active',
                    'settings' => ['cost' => 0.01, 'country' => ['ES' => 0.025, 'US' => 0.01], 'device' => [1, 2], 'budgetLimitDaily' => 10],
                    ...array_diff_key($campaigns[$id], ['black' => true]),
                ], array_keys($campaigns)));
            case '/campaigns/update-audiences':
                $campaigns[(int) $query['id']]['black'] = $sent['audiencesBL'];
                // no break
            case '/campaigns/get-audiences':
                return evadavAnswer(['audiencesBL' => array_map(strval(...), $campaigns[(int) $query['id']]['black'] ?? []), 'audiencesWL' => []]);
            case '/audiences/create':
                $audiences[count($audiences) + 1] = [$sent['name'], []];

                return evadavAnswer(['message' => 'Created', 'id' => count($audiences)]);
            case '/audiences/get':
                return evadavAnswer(['id' => $audience, 'name' => $audiences[$audience][0], 'type' => 'targeting']);
            case '/sources/list':
                return $page('sources', $audiences[$audience][1]);
            case '/sources/add':
                $audiences[$audience][1] = [...$audiences[$audience][1], ...$sent['sources']];

                return evadavAnswer(['message' => 'Added']);
            case '/sources/delete':
                $audiences[$audience][1] = array_values(array_diff($audiences[$audience][1], $sent['sources']));

                return evadavAnswer(['message' => 'Deleted']);
        }

        return $refused();
    }]);
}
