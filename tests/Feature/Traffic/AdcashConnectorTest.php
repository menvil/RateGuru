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
use App\Services\Traffic\Connectors\AdcashConnector;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorSession;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * Adcash answers here as its help shows it (support.adcash.com, "Advertiser
 * Reporting API v.2" and the pages of "Client API", read 25 December 2026):
 * everything under `data`, a report with what it was asked for, its currency
 * and its time zone under `meta`.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['reporting_token' => 'reporting', 'client_token' => 'client']);
    $this->connector = new AdcashConnector;
});

afterEach(function () {
    // Never a bid, a budget, a campaign started or paused, nor money: beside the sign-ins, what is written is the zones a campaign excludes. Each API is called in its own session.
    Http::assertNotSent(function (Request $request): bool {
        $signsIn = str_ends_with($request->url(), '/auth/token');
        $api = str_contains($request->url(), '/client-api/') ? 'client' : 'reporting';

        return $signsIn
            ? $request->data() !== ['api_token' => $api]
            : ! str_starts_with($request->header('Authorization')[0] ?? '', "Bearer {$api} session") || ($request->method() !== 'GET'
                && (preg_match('#/client-api/v1/campaigns/\d+/targetings$#', $request->url()) !== 1 || [$request->data()['type_id'], $request->data()['action']] !== [41, 'EXCLUDE']));
    });
});

it('reads a turn: a day by campaign and zone in one report, what the campaigns say of themselves and what they exclude', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::Adcash, 'reporting_timezone' => 'Europe/Paris']);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::Adcash, 'credentials' => $this->session->credentials(), 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null]);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => 'a click made up']);
    $excluded = ['9155590'];
    adcashNetwork($excluded, rows: ['2026-11-16' => [
        // Of the same account, sent elsewhere.
        adcashRow(999, 68294, 4, 1, 1),
        adcashRow(555, 68294, 1.25, 40, 2500),
        adcashRow(555, 68295, 0.5, 0, 900),
    ]]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->block_lists_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 12:15:00')
        // Kept for the calls of the next minutes, each beside its own token.
        ->credentials->toMatchArray(['reporting_token' => 'reporting', 'reporting_session_token' => 'reporting session 1', 'client_token' => 'client', 'client_session_token' => 'client session 1'])
        ->and(TrafficSpendDay::query()->orderByDesc('amount')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '2026-11-16', '', '68294', '1.25000000', 40, 2500],
            [$campaign->id, '2026-11-16', '', '68295', '0.50000000', 0, 900],
        ])
        ->and($campaign->fresh())->name->toBe('Tier 1 pops')->format->toBe('Popunder, Interstitial')->countries->toBe(['US', 'DE'])->bid_mobile->toBeNull()->daily_budget->toBeNull()
        ->and(TrafficBlock::query()->sole())->level->toBe(TrafficBlockLevel::Zone)->ref->toBe('9155590')->method->toBe(TrafficBlockMethod::Panel);
});

it('signs in again for a session the network ended before its time, and stops at a token it refuses', function () {
    $excluded = [];
    $ended = ['reporting session 1'];
    adcashNetwork($excluded, ended: $ended);

    expect($this->connector->spendForDay($this->session, '2026-11-16', ['555']))->complete->toBeTrue()
        ->and($this->session->get('reporting_session_token'))->toBe('reporting session 2');

    $ended = ['reporting session 2', 'reporting session 3'];
    expect(fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['555']))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::Auth));
});

it('reads every page of a day, and says when a row came twice for another', function (bool $twice) {
    $asked = [];
    // 100 rows a page: the last one of the first page is on the second again.
    $all = array_map(fn (int $zone): array => adcashRow(555, $zone, 0.01, 0, 1), range(1, 102));
    adcashAnswers(function (Request $request) use (&$asked, $all, $twice) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $asked[] = [$query['offset'], $query['limit'], $query['sort_by']];
        $from = (int) $query['offset'];

        return Http::response(adcashReport(array_slice($all, $twice && $from > 0 ? $from - 1 : $from, $from > 0 ? 2 : 100), total: 102));
    });

    expect($this->connector->spendForDay($this->session, '2026-11-16', ['555']))->complete->toBe(! $twice)->rows->toHaveCount($twice ? 101 : 102)
        ->and($asked)->toBe([['0', '100', '-spending'], ['100', '100', '-spending']]);
})->with(['each once' => false, 'one twice' => true]);

it('takes no rows for a day with no spend, and refuses a report of another shape, day, time zone or currency', function (Closure $spoil, ?TrafficConnectorFailure $failure = TrafficConnectorFailure::UnexpectedResponse) {
    adcashAnswers(fn () => Http::response($spoil(adcashReport([adcashRow(555, 68294, 1.25, 40, 2500)]))));
    $day = fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['555']);

    $failure !== null
        ? expect($day)->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure))
        : expect($day())->complete->toBeTrue()->rows->toBe([]);
})->with([
    'nothing spent' => [fn (array $report): array => adcashReport([]), null],
    'no rows' => [fn (array $report): array => ['data' => []] + $report],
    'no count of them' => [fn (array $report): array => array_replace_recursive($report, ['meta' => ['pagination' => null]])],
    'a page missing' => [fn (array $report): array => adcashReport([], total: 5)],
    'another day' => [fn (array $report): array => array_replace_recursive($report, ['meta' => ['query' => ['start_date' => '2026-11-15']]])],
    'days of another zone' => [fn (array $report): array => array_replace_recursive($report, ['meta' => ['timezone' => 'UTC']])],
    'euros' => [fn (array $report): array => array_replace_recursive($report, ['meta' => ['currency' => 'EUR']]), TrafficConnectorFailure::Currency],
    'no campaign' => [fn (array $report): array => array_replace_recursive($report, ['data' => ['rows' => [['campaign' => null]]]])],
    'no zone' => [fn (array $report): array => array_replace_recursive($report, ['data' => ['rows' => [['zone' => null]]]])],
    'no cost' => [fn (array $report): array => array_replace_recursive($report, ['data' => ['rows' => [['spending' => null]]]])],
]);

it('opens a dollar account with both tokens, and says which is wrong with another', function (string $currency, array $refused, ?TrafficConnectorFailure $failure) {
    adcashAnswers(fn (Request $request) => Http::response(str_ends_with($request->url(), '/client-api/v1/advertisers/balance') ? ['data' => ['balance' => 3000.75, 'currency' => $currency]] : adcashReport([], day: '2026-11-17')), $refused);

    $failure === null
        ? expect($this->connector->verify($this->session))->currency->toBe('USD')
        : expect(fn () => $this->connector->verify($this->session))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
})->with([
    'in dollars' => ['USD', [], null],
    'in euros' => ['EUR', [], TrafficConnectorFailure::Currency],
    'a Client API token refused' => ['USD', ['client' => 401], TrafficConnectorFailure::Auth],
    'a Reporting API token of the wrong form' => ['USD', ['reporting' => 400], TrafficConnectorFailure::Auth],
]);

it('reads of a campaign what it says of itself, leaving out one the account doesn’t have', function (array $says, array $targetings, array $expected) {
    $excluded = [];
    adcashNetwork($excluded, campaign: $says, targetings: $targetings);

    expect(array_map(fn ($campaign): array => [$campaign->id, $campaign->format, $campaign->countries], $this->connector->campaigns($this->session, ['404', 'a click made up', '555'])))->toBe([['555', ...$expected]]);
})->with([
    'every country' => [[], [['type_id' => 18, 'action' => 'INCLUDE', 'rules' => ['Desktop'], 'country_code' => 'US']], ['Popunder, Interstitial', []]],
    'everywhere but one' => [['creative_type_ids' => [38]], [['type_id' => 99, 'action' => 'EXCLUDE', 'rules' => ['FR']]], ['In-page push', null]],
    'a format its help doesn’t name' => [['creative_type_ids' => [33, 41]], [['type_id' => 99, 'action' => 'INCLUDE', 'rules' => ['EE', 'BG']]], [null, ['EE', 'BG']]],
]);

it('excludes zones and lets them back in, each in a call', function () {
    $excluded = ['7393002', '78392942'];
    adcashNetwork($excluded);

    $result = $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['78392942', '1234567', '1234567-10115687-0', 'cats.example.com'], ['7393002', '11111']);

    // 78392942 is on it already and 11111 isn't; what is neither a zone nor a source isn't sent.
    expect($result)->httpStatus->toBe(200)->listed->toBe(['78392942', '1234567', '1234567-10115687-0'])
        ->and(Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/campaigns/555/targetings') && $request->method() !== 'GET')->map(fn (array $pair): array => [$pair[0]->method(), $pair[0]->data()])->values()->all())->toBe([
            ['DELETE', ['type_id' => 41, 'action' => 'EXCLUDE', 'rules' => ['7393002']]],
            ['POST', ['type_id' => 41, 'action' => 'EXCLUDE', 'rules' => ['1234567', '1234567-10115687-0']]],
        ])
        ->and($this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['1234567'], ['7393002']))->applied->toBeTrue()->httpStatus->toBeNull();
});

it('leaves alone a campaign that targets zones, counts none excluded in one country alone, and says whose list it can’t read', function (mixed $targeting, ?TrafficConnectorFailure $failure) {
    $excluded = [];
    adcashNetwork($excluded, targetings: [$targeting]);
    $read = $this->connector->blockLists($this->session, ['404', 'a click made up', '555'], TrafficBlockLevel::Zone);

    expect($read->lists)->toBe($failure === null ? [555 => []] : [])
        ->and($read->failure?->campaignId)->toBe($failure === TrafficConnectorFailure::UnexpectedResponse ? '555' : null);

    if ($failure !== null) {
        expect(fn () => $this->connector->applyBlockDelta($this->session, '555', TrafficBlockLevel::Zone, ['1234567'], []))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/targetings') && $request->method() !== 'GET');
    }
})->with([
    'in one country' => [['type_id' => 41, 'action' => 'EXCLUDE', 'rules' => ['1234567'], 'country_code' => 'DE'], null],
    'zones to target' => [['type_id' => 41, 'action' => 'INCLUDE', 'rules' => ['1234567']], TrafficConnectorFailure::Unsupported],
    'no rules' => [['type_id' => 41, 'action' => 'EXCLUDE'], TrafficConnectorFailure::UnexpectedResponse],
    'a rule that says nothing' => [['type_id' => 41, 'action' => 'EXCLUDE', 'rules' => [null]], TrafficConnectorFailure::UnexpectedResponse],
    'another shape' => ['1234567', TrafficConnectorFailure::UnexpectedResponse],
]);

/** A row of `GET /advertisers/reports` by campaign and zone. */
function adcashRow(int $campaign, int $zone, float $spent, int $clicks, int $impressions): array
{
    return ['zone' => $zone, 'revenue' => 0, 'clicks' => $clicks, 'campaign' => $campaign, 'spending' => $spent, 'conversions' => 0, 'impressions' => $impressions];
}

/** @param  list<array<string, mixed>>  $rows */
function adcashReport(array $rows, ?int $total = null, string $day = '2026-11-16'): array
{
    return ['data' => ['rows' => $rows], 'meta' => [
        'query' => ['start_date' => $day, 'end_date' => $day, 'group_by' => ['campaign', 'zone'], 'filters' => [], 'sort_by' => ['dimension' => 'spending', 'direction' => 'DESC']],
        'currency' => 'USD', 'timezone' => 'Europe/Paris', 'pagination' => ['limit' => 100, 'offset' => 0, 'total' => $total ?? count($rows)],
    ]];
}

/**
 * Both APIs, which open a session for their own token, named after it and
 * counted, and answer the rest as told.
 *
 * @param  callable(Request): mixed  $answer
 * @param  array<string, int>  $refused  the status a token is refused with
 */
function adcashAnswers(callable $answer, array $refused = []): void
{
    $opened = [];

    Http::fake(['adcash.myadcash.com/*' => function (Request $request) use ($answer, $refused, &$opened) {
        if (! str_ends_with($request->url(), '/auth/token')) {
            return $answer($request);
        }

        $api = str_contains($request->url(), '/client-api/v1/') ? 'client' : 'reporting';
        $opened[$api] = ($opened[$api] ?? 0) + 1;

        return isset($refused[$api])
            ? Http::response(['error' => ['message' => 'Invalid token', 'code' => 5]], $refused[$api])
            : Http::response(['data' => ['access_token' => "{$api} session {$opened[$api]}", 'token_type' => 'Bearer', 'issued_at' => '2026-11-17T12:00:00Z', 'expires_in' => 900]]);
    }]);
}

/**
 * Adcash with one campaign, 555, in what it says of itself, and the zones it
 * excludes, changed as the calls change them.
 *
 * @param  list<string>  $excluded
 * @param  array<string, list<array<string, mixed>>>  $rows  a day's report
 * @param  array<string, mixed>  $campaign  what it says over the help's own example
 * @param  list<mixed>  $targetings  what it is targeted by beside them
 * @param  list<string>  $ended  sessions the network takes no more
 */
function adcashNetwork(array &$excluded, array $rows = [], array $campaign = [], array $targetings = [['type_id' => 99, 'action' => 'INCLUDE', 'rules' => ['US', 'DE']]], array &$ended = []): void
{
    adcashAnswers(function (Request $request) use (&$excluded, $rows, $campaign, $targetings, &$ended) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        if (in_array(substr($request->header('Authorization')[0], strlen('Bearer ')), $ended, true)) {
            return Http::response(['name' => 'Unauthorized', 'message' => 'The access token is invalid', 'code' => 5, 'status' => 401], 401);
        }

        if ($path === '/api/v2/advertisers/reports') {
            return $query['group_by'] === 'campaign,zone' && $query['start_date'] === $query['end_date']
                ? Http::response(adcashReport($rows[$query['start_date']] ?? [], day: $query['start_date']))
                : Http::response(['error' => ['message' => 'Validation', 'code' => 9]], 400);
        }

        if ($request->method() !== 'GET') {
            $excluded = array_values($request->method() === 'POST' ? [...$excluded, ...$request->data()['rules']] : array_diff($excluded, $request->data()['rules']));

            return Http::response(['data' => []]);
        }

        return match ($path) {
            '/client-api/v1/campaigns/555' => Http::response(['data' => ['id' => 555, 'name' => 'Tier 1 pops', 'status' => 'RUNNING', 'is_valid' => true, 'payout_type_id' => 1, 'creative_type_ids' => [40, 41], 'created_at' => '2026-11-01T07:04:08Z', 'updated_at' => '2026-11-01T07:04:08Z', ...$campaign]]),
            '/client-api/v1/campaigns/555/targetings' => Http::response(['data' => [...$targetings, ...($excluded === [] ? [] : [['type_id' => 41, 'action' => 'EXCLUDE', 'rules' => $excluded]])]]),
            default => Http::response(['error' => ['message' => 'Result is not found.', 'code' => 11]], 404),
        };
    });
}
