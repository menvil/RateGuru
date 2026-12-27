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
use App\Services\Traffic\Connectors\AdexiumConnector;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorSession;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * Adexium answers here as its API file does
 * (https://api.adexium.io/api/doc.json, 1.0.0): statistics as a bare list of
 * rows, a campaign at the top of its answer, a list of sources with what it
 * is for and a row's own number beside each code — and refuses a call that
 * names one source it doesn't know, as its documentation says it does.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['api_key' => 'k']);
    $this->connector = new AdexiumConnector;
});

afterEach(function () {
    // Never a bid, a budget, a campaign started or paused, nor a list turned into one to allow: what is written is the sources a campaign blocks.
    Http::assertNotSent(fn (Request $request): bool => match ($request->method()) {
        'GET' => false,
        'POST' => preg_match('#/campaigns/\d+/sources$#', $request->url()) !== 1 || array_diff_key($request->data(), ['mode' => 1, 'sources' => 1]) !== [] || $request->data()['mode'] !== 'block',
        'DELETE' => preg_match('#/campaigns/\d+/sources/\d+$#', $request->url()) !== 1,
        default => true,
    });
});

it('reads a turn: each campaign’s day by source, what it says of itself and whom it blocks', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::Adexium, 'preset_key' => 'adexium', 'link_params' => config('traffic_presets.presets.adexium.link_params')]);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::Adexium, 'credentials' => ['api_key' => 'k'], 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null]);

    // None of the account's: deleted there, another account's, made up in a click.
    foreach (['404', '403', 'made-up'] as $unknown) {
        TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => $unknown, 'name' => null]);
    }

    $campaigns = [555 => ['sources' => [501 => 'EQ345X']]];
    adexiumNetwork($campaigns, fn (string $day): array => $day !== '2026-11-16' ? [] : [
        adexiumRow('EQL839159017', 1.25, 2500),
        // What a whole source cost, and one Adexium couldn't tell, name no click's source: the campaign's.
        adexiumRow('EQL739', 0.5, 900),
        adexiumRow('N/A', 0.25, 100),
    ]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->block_lists_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 12:15:00')
        ->and(TrafficSpendDay::query()->orderBy('site_ref')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '2026-11-16', '', '', '0.75000000', 1000],
            [$campaign->id, '2026-11-16', 'EQL839159017', '', '1.25000000', 2500],
        ])
        ->and($campaign->fresh())->name->toBe('US popunder')->format->toBe('Popunder')->countries->toBe(['US', 'CA'])
        ->bid_model->toBe('cpm')->bid_mobile->toBe('0.500000')->bid_desktop->toBe('0.500000')->daily_budget->toBe('50.00')
        ->and(TrafficBlock::query()->sole())->level->toBe(TrafficBlockLevel::Site)->ref->toBe('EQ345X')->method->toBe(TrafficBlockMethod::Panel);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer k') && str_ends_with($request->url(), '/api/v1/campaigns/stats/555?startDate=2026-11-16&endDate=2026-11-16&splitBy=source'));
});

it('takes a day with nothing in it for one without spend, and an answer of another shape for no report', function (mixed $answer, bool $read) {
    Http::fake(['*/campaigns/stats/555*' => Http::response($answer)]);
    $day = fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['555']);

    $read
        ? expect($day())->complete->toBeTrue()->rows->toBe([])
        : expect($day)->toThrow(adexiumFailure(TrafficConnectorFailure::UnexpectedResponse));
})->with([
    'nothing spent' => [[], true],
    'words' => [['message' => 'Come back later'], false],
    'a source by its name' => [[adexiumRow('cats.example.com', 1, 1), adexiumRow('Cats and dogs', 1, 1)], false],
    'a source by a number of its own' => [[adexiumRow('159017', 1, 1)], false],
    'no source' => [[array_diff_key(adexiumRow('EQL839159017', 1, 1), ['id' => 1])], false],
    'no spend' => [[array_diff_key(adexiumRow('EQL839159017', 1, 1), ['spend' => 1])], false],
]);

it('connects a dollar account with a key that opens its campaigns too', function (array $balance, mixed $campaigns, ?TrafficConnectorFailure $failure) {
    Http::fake(['*/account/balance' => Http::response($balance), '*/campaigns?perPage=1' => $campaigns]);

    $failure === null
        ? expect($this->connector->verify($this->session))->label->toBe('Adexium account')->currency->toBe('USD')
        : expect(fn () => $this->connector->verify($this->session))->toThrow(adexiumFailure($failure));
})->with([
    'dollars' => [['balance' => 1250.75, 'currency' => 'USD'], fn () => Http::response(['data' => [], 'page' => 1, 'perPage' => 1, 'total' => 0]), null],
    'euros' => [['balance' => 1250.75, 'currency' => 'EUR'], fn () => Http::response(['data' => [], 'page' => 1, 'perPage' => 1, 'total' => 0]), TrafficConnectorFailure::Currency],
    'no currency' => [['balance' => 1250.75], fn () => Http::response(['data' => [], 'page' => 1, 'perPage' => 1, 'total' => 0]), TrafficConnectorFailure::UnexpectedResponse],
    'a key for the balance alone' => [['balance' => 1250.75, 'currency' => 'USD'], fn () => Http::response(['message' => 'This API key does not have the campaigns:read scope'], 403), TrafficConnectorFailure::Auth],
]);

it('tells a refused key from a campaign that isn’t the account’s', function (int $status, string $said, ?TrafficConnectorFailure $failure) {
    Http::fake(['*' => Http::response(['code' => $status, 'message' => $said], $status)]);
    $day = fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['555']);

    $failure === null
        ? expect($day())->rows->toBe([])
        : expect($day)->toThrow(adexiumFailure($failure));
})->with([
    'revoked, expired, or the API switched off' => [400, 'Unable to authorize', TrafficConnectorFailure::Auth],
    'without the right' => [403, 'This API key does not have the campaigns:read scope', TrafficConnectorFailure::Auth],
    'another account’s campaign' => [403, 'Forbidden', null],
    'a day it won’t take' => [400, 'Validation failed', TrafficConnectorFailure::Rejected],
]);

it('reads a campaign for what it says of itself', function (array $says, array $expected) {
    $campaigns = [555 => $says];
    adexiumNetwork($campaigns);

    $read = $this->connector->campaigns($this->session, ['404', '403', 'made-up', '555']);

    expect(array_map(fn ($campaign): array => [$campaign->id, $campaign->format, $campaign->countries, $campaign->bidModel, $campaign->bidMobile, $campaign->dailyBudget], $read))->toBe([['555', ...$expected]]);
})->with([
    'every country, by the click, no limit' => [['channel' => 'web_inpage', 'price' => 0.005, 'countries' => [], 'countryIncluded' => false, 'budgetLimit' => null], ['In-page push', [], 'click', '0.005000', '0.00']],
    'everywhere but there' => [['countryIncluded' => false], ['Popunder', null, 'cpm', '0.500000', '50.00']],
    'a bid the network chooses' => [['targetCpa' => 4], ['Popunder', ['US', 'CA'], null, null, '50.00']],
    'a channel whose bid isn’t documented' => [['channel' => 'direct_click'], [null, ['US', 'CA'], null, null, '50.00']],
]);

it('blocks sources and takes them off by their rows, the ones it doesn’t know costing the others nothing', function () {
    $campaigns = [555 => ['sources' => [501 => 'EQ345X', 502 => 'EQ345X6234663']]];
    adexiumNetwork($campaigns);

    $result = $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['EQ345X6234663', 'EQL839159017', 'ZZZZZZ1', 'EQ3V3X563829', 'made up'], ['EQ345X', 'EQ2L39665109']);

    expect($result)->applied->toBeFalse()->listed->toBe(['EQ345X6234663', 'EQL839159017', 'EQ3V3X563829'])
        ->and(adexiumChanges())->toBe([
            ['DELETE', '501', []],
            ['POST', 'sources', ['EQL839159017', 'ZZZZZZ1', 'EQ3V3X563829']],
            ['POST', 'sources', ['EQL839159017', 'ZZZZZZ1']],
            ['POST', 'sources', ['EQL839159017']],
            ['POST', 'sources', ['ZZZZZZ1']],
            ['POST', 'sources', ['EQ3V3X563829']],
        ])
        ->and($this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['EQL839159017'], ['EQ345X']))->applied->toBeTrue()->httpStatus->toBeNull();
});

it('leaves alone a campaign that lists the sources to allow, one with no list, and one it can’t read', function (mixed $list, int $status, TrafficConnectorFailure $failure) {
    Http::fake(['*/campaigns/555/sources' => Http::response($list, $status), '*/campaigns/556/sources' => Http::response(['campaignId' => 556, 'mode' => 'allow', 'sources' => []])]);

    expect(fn () => $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['EQL839159017'], []))->toThrow(adexiumFailure($failure))
        ->and(adexiumChanges())->toBe([]);

    $read = $this->connector->blockLists($this->session, ['555', 'made-up', '556'], TrafficBlockLevel::Site);

    expect($read->lists)->toBe([556 => []])
        ->and($read->failure?->campaignId)->toBe($failure === TrafficConnectorFailure::Unsupported ? null : '555');
})->with([
    'sources to allow' => [['mode' => 'allow', 'sources' => [['id' => 501, 'source' => 'EQ345X']]], 200, TrafficConnectorFailure::Unsupported],
    'a Telegram bot’s' => [['error' => 'exception.campaign.source_list_not_supported', 'message' => 'exception.campaign.source_list_not_supported', 'context' => null], 400, TrafficConnectorFailure::Unsupported],
    'neither said' => [['sources' => [['id' => 501, 'source' => 'EQ345X']]], 200, TrafficConnectorFailure::UnexpectedResponse],
    'no sources' => [['mode' => 'block'], 200, TrafficConnectorFailure::UnexpectedResponse],
    'codes alone' => [['mode' => 'block', 'sources' => ['EQ345X']], 200, TrafficConnectorFailure::UnexpectedResponse],
]);

/** Holds a connector's failure to the reason expected. */
function adexiumFailure(TrafficConnectorFailure $failure): Closure
{
    return fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure);
}

/** A row of the statistics by source (DeveloperApiCampaignStatsItem). */
function adexiumRow(string $source, float $spend, int $impressions): array
{
    return ['id' => $source, 'value' => $source, 'clicks' => 0, 'spend' => $spend, 'revenue' => null, 'impressions' => $impressions, 'conversionLevel1' => 0, 'cpm' => 0.5, 'campaignId' => null, 'campaignName' => null];
}

/** @return list<array{0: string, 1: string, 2: list<string>}> the changes of block lists sent, in their order: how, the row or the list, and the sources */
function adexiumChanges(): array
{
    return Http::recorded(fn (Request $request): bool => $request->method() !== 'GET')
        ->map(fn (array $pair): array => [$pair[0]->method(), basename($pair[0]->url()), $pair[0]->data()['sources'] ?? []])->values()->all();
}

/**
 * Adexium as its API file describes it: the campaigns given, by ID, each with
 * the fields a test names over the file's and the sources it blocks by their
 * rows, changed as the calls change them. ZZZZZZ is a site it doesn't know,
 * and 403 another account's campaign.
 *
 * @param  array<int, array<string, mixed>>  $campaigns
 * @param  (Closure(string): list<array<string, mixed>>)|null  $rows  a day's statistics by source
 */
function adexiumNetwork(array &$campaigns, ?Closure $rows = null): void
{
    Http::fake(['api.adexium.io/api/v1/campaigns/*' => function (Request $request) use (&$campaigns, $rows) {
        preg_match('#/campaigns/(stats/)?(\d+)(/sources)?(?:/(\d+))?(?:\?(.*))?$#', $request->url(), $match);
        $id = (int) ($match[2] ?? 0);

        if (! isset($campaigns[$id])) {
            return Http::response(['code' => $id === 403 ? 403 : 404, 'message' => $id === 403 ? 'Forbidden' : 'Not found'], $id === 403 ? 403 : 404);
        }

        if ($match[1] !== '') {
            parse_str($match[5], $query);

            return Http::response($rows === null ? [] : $rows($query['startDate']));
        }

        $sources = $campaigns[$id]['sources'] ?? [];

        if (($match[3] ?? '') === '') {
            return Http::response(['id' => $id, 'channel' => 'web_pops', 'name' => 'US popunder', 'status' => 'ACTIVE', 'price' => 0.5, 'targetCpa' => null, 'budgetLimit' => 50, 'totalBudget' => 900, 'countries' => ['US', 'CA'], 'countryIncluded' => true, ...array_diff_key($campaigns[$id], ['sources' => true])]);
        }

        if ($request->method() === 'DELETE') {
            unset($sources[(int) $match[4]]);
        }

        if ($request->method() === 'POST') {
            $unknown = array_values(array_filter($request->data()['sources'], fn (string $source): bool => str_starts_with($source, 'ZZZZZZ')));

            if ($unknown !== []) {
                return Http::response(['error' => 'exception.campaign.source_unknown', 'message' => 'exception.campaign.source_unknown', 'context' => ['sources' => $unknown]], 400);
            }

            foreach (array_diff($request->data()['sources'], $sources) as $source) {
                $sources[max([500, ...array_keys($sources)]) + 1] = $source;
            }
        }

        $campaigns[$id]['sources'] = $sources;

        return Http::response(['campaignId' => $id, 'mode' => 'block', 'sources' => array_map(fn (int $row, string $source): array => ['id' => $row, 'source' => $source], array_keys($sources), $sources)]);
    }]);
}
