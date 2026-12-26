<?php

use App\Actions\Traffic\ConnectTrafficApiAction;
use App\Actions\Traffic\SyncTrafficNetworkAction;
use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficBlockMethod;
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
use App\Services\Traffic\Connectors\TrafficHuntConnector;
use App\Support\Traffic\Capture\ClickParameters;
use App\Support\Traffic\Links\TrackingLinkBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * TrafficHunt answers here as its API files say it does
 * (https://adv.traffichunt.com/apiv3/v3/swagger-ui.html, saved 26 December
 * 2026), and a report as the panel's own script asks for it and reads it: the
 * advertiser's spend under `revenue`, what publishers are given under `cost`.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['login' => 'john_doe', 'password' => null, 'password_md5' => md5('hunt-pass')]);
    $this->connector = new TrafficHuntConnector;
});

afterEach(function () {
    // Never a campaign saved, started, stopped or priced, nor the account's own pages: what is written is what a campaign excludes. And never the password.
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->body(), 'hunt-pass') || ! match ($request->method()) {
        'GET' => preg_match('#/v3/campaign/\d+(/exclude)?$#', $request->url()) === 1,
        'POST' => preg_match('#/v3/(auth/stat/login|report/stats|campaign/exclude/\d+/adspaces)$#', $request->url()) === 1,
        'DELETE' => preg_match('#/v3/campaign/\d+/exclude/\d+/remove$#', $request->url()) === 1,
        default => false,
    });
});

it('names the campaign in its link with the token TrafficHunt’s site documents, one left unfilled counting as none, and tells it of conversions over https', function () {
    $preset = config('traffic_presets.presets.traffichunt');
    $link = TrackingLinkBuilder::forNetwork('https://rateguru.test/play/a-game', 'hunt', $preset['link_params']);
    $campaign = function (string $value) use ($link, $preset): ?string {
        parse_str((string) parse_url(str_replace('[camp_id]', $value, $link), PHP_URL_QUERY), $query);

        return ClickParameters::parse($query, $preset['link_params'])->campaign;
    };

    expect($link)->toContain('&campaign=[camp_id]&')
        ->and($campaign('9936'))->toBe('9936')
        ->and($campaign('[camp_id]'))->toBeNull()
        ->and($preset['postback']['url_template'])->toStartWith('https://ads.traffichunt.com/');
});

it('reads a turn: a day by campaign and ad space, what the campaigns say of themselves and whom they exclude', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::TrafficHunt, 'preset_key' => 'traffichunt', 'reporting_timezone' => 'UTC', 'link_params' => config('traffic_presets.presets.traffichunt.link_params')]);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::TrafficHunt, 'credentials' => $this->session->credentials(), 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '9936', 'name' => null]);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => 'a click made up']);
    $campaigns = [9936 => ['excluded' => [70]]];
    huntNetwork($campaigns, fn (array $asked): array => $asked['startDate'] === '2026-11-16' ? huntReport([
        huntRow(9936, 8252, 1.25, 40, 2500),
        // One ad space, sold through two feeds.
        huntRow(9936, 8361, 0.5, 10, 900, ['feedLinkId' => 31, 'feedLink' => 'Feed']),
        huntRow(9936, 8361, 0.25, 5, 100, ['feedLinkId' => 32, 'feedLink' => 'Other feed']),
        // Of a feed that doesn't say where: the campaign's own.
        huntRow(9936, null, 0.1, 1, 10, ['feedLinkId' => 31, 'feedLink' => 'Feed']),
        huntRow(777, 8252, 4, 1, 1),
    ]) : huntReport([]));

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->block_lists_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 12:15:00')
        ->and(TrafficSpendDay::query()->where('network_day', '2026-11-16')->orderBy('site_ref')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '', '', '0.10000000', 1, 10],
            [$campaign->id, '8252', '', '1.25000000', 40, 2500],
            [$campaign->id, '8361', '', '0.75000000', 15, 1000],
        ])
        ->and($campaign->fresh())->name->toBe('Main US Campaign')->format->toBe('Popunder')->countries->toBe(['US', 'CA'])
        ->bid_model->toBe('cpm')->bid_mobile->toBe('0.250000')->bid_desktop->toBe('0.250000')->daily_budget->toBe('100.00')
        ->and(TrafficBlock::query()->get()->map(fn (TrafficBlock $block): array => [$block->level, $block->ref, $block->method])->all())->toBe([[TrafficBlockLevel::Site, '70', TrafficBlockMethod::Panel]]);

    // One sign-in, a report a day, the campaign once for both its details and its blacklist.
    expect(huntCalls())->toBe(['POST auth/stat/login', 'POST report/stats', 'POST report/stats', 'GET campaign/9936', 'GET campaign/9936/exclude']);
    Http::assertSent(fn (Request $request): bool => $request->body() === '{"dataBy":["CAMPAIGN_ID","CAMPAIGN","ADSPACE"],"statistics":["REVENUE","IMPRESSIONS","CLICKS"],"calculations":[],"filters":{},"startDate":"2026-11-16","endDate":"2026-11-16"}');
});

it('takes a day nothing was spent for one, and an answer of another shape for no report', function (array $report, ?bool $complete, TrafficConnectorFailure $failure = TrafficConnectorFailure::UnexpectedResponse) {
    $campaigns = [];
    huntNetwork($campaigns, fn (): array => $report);
    $day = fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['9936']);

    $complete === null
        ? expect($day)->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure))
        : expect($day())->complete->toBe($complete);
})->with([
    'nothing spent' => [fn (): array => huntReport([]), true],
    'a row short' => [fn (): array => [...huntReport([huntRow(9936, 8252, 1, 1, 1)]), 'totals' => ['revenue' => 3.5]], false],
    'no rows' => [['totals' => ['revenue' => 0.0]], null],
    'no totals' => [fn (): array => array_diff_key(huntReport([huntRow(9936, 8252, 1, 1, 1)]), ['totals' => 0]), null],
    'neither rows nor totals' => [['reports' => [], 'totals' => null], null],
    'what the publisher got, and not what was paid' => [fn (): array => huntReport([array_diff_key(huntRow(9936, 8252, 1, 1, 1), ['revenue' => 0])]), null],
    'a price with a comma' => [fn (): array => huntReport([['revenue' => '1,5'] + huntRow(9936, 8252, 1, 1, 1)]), null],
    'no campaign' => [fn (): array => huntReport([array_diff_key(huntRow(9936, 8252, 1, 1, 1), ['campCode' => 0])]), null],
    'no ad space, nor the feed it came by' => [fn (): array => huntReport([array_diff_key(huntRow(9936, 8252, 1, 1, 1), ['aid' => 0])]), null],
    'a refusal sent as an answer' => [['logref' => 'error', 'message' => 'Something else'], null],
    'a report held back' => [fn (): array => [...huntReport([]), 'onHold' => true], null, TrafficConnectorFailure::Unavailable],
]);

it('signs in with the MD5 of the password, and keeps nothing else of it', function () {
    $campaigns = [];
    huntNetwork($campaigns, fn (): array => huntReport([]));
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::TrafficHunt, 'preset_key' => 'traffichunt']);

    $connection = app(ConnectTrafficApiAction::class)->connect(User::factory()->admin()->create(), $source, ['login' => 'john_doe', 'password' => 'hunt-pass']);

    expect($connection)->status->toBe(TrafficConnectionStatus::Connected)->account_label->toBe('TrafficHunt account')
        ->and($connection->fresh()->credentials)->toBe(['login' => 'john_doe', 'password' => null, 'password_md5' => md5('hunt-pass'), 'session_token' => 's1', 'session_expires_at' => now()->addSeconds(1800 - 60)->toIso8601String()])
        ->and(huntCalls())->toBe(['POST auth/stat/login', 'POST report/stats']);
    Http::assertSent(fn (Request $request): bool => $request->data() === ['login' => 'john_doe', 'password' => md5('hunt-pass'), 'role' => 'ADVERTISER']);
});

it('takes a refused sign-in for a refused key, and an account not in dollars for one', function (mixed $answer, TrafficConnectorFailure $failure) {
    Http::fake(['*/auth/stat/login' => $answer]);
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::TrafficHunt, 'preset_key' => 'traffichunt']);

    expect(fn () => app(ConnectTrafficApiAction::class)->connect(User::factory()->admin()->create(), $source, ['login' => 'john_doe', 'password' => 'hunt-pass']))
        ->toThrow(CannotManageTrafficException::class, $failure->message())
        ->and(TrafficApiConnection::query()->count())->toBe(0);
})->with([
    'a wrong password, or an address it wasn’t told of' => [fn () => Http::response(['errors' => [['message' => 'Incorrect john_doe '.md5('hunt-pass')]]], 422), TrafficConnectorFailure::Auth],
    'in euros' => [fn () => huntLogin(['currency' => 'EUR']), TrafficConnectorFailure::Currency],
    'no session' => [fn () => huntLogin(['token' => null]), TrafficConnectorFailure::UnexpectedResponse],
]);

it('signs in again once its session has ended, and says nothing of either', function () {
    $campaigns = [9936 => []];
    huntNetwork($campaigns);
    $this->session->put('session_token', 'hunt-s0');
    $this->session->put('session_expires_at', now()->addMinutes(5)->toIso8601String());

    expect($this->connector->campaigns($this->session, ['9936']))->toHaveCount(1)
        ->and(huntCalls())->toBe(['GET campaign/9936', 'POST auth/stat/login', 'GET campaign/9936'])
        ->and($this->session->get('session_token'))->toBe('s1');

    // The password was changed there since: the MD5 kept is no good, nor is what the network says of it repeated.
    $this->session->put('session_token', 'hunt-s0');
    $this->session->put('password_md5', md5('another'));

    expect(fn () => (new TrafficHuntConnector)->campaigns($this->session, ['9936']))->toThrow(function (ConnectorException $exception) {
        expect($exception->failure)->toBe(TrafficConnectorFailure::Auth)
            ->and((string) $exception)->not->toContain(md5('another'))->not->toContain('john_doe')->not->toContain('hunt-s0')
            ->and($exception->getPrevious())->toBeNull();
    });
});

it('reads a campaign for what it says of itself', function (array $says, array $expected) {
    $campaigns = [9936 => $says];
    huntNetwork($campaigns);

    // One deleted there, one of another account's, and two that are no number of the network's.
    $read = $this->connector->campaigns($this->session, ['404', '422', '9936', 'made-up', '99999999999']);

    expect($read)->toHaveCount(1)
        ->and([$read[0]->countries, $read[0]->format, $read[0]->bidModel, $read[0]->bidMobile, $read[0]->dailyBudget])->toBe($expected)
        ->and(huntCalls())->toBe(['POST auth/stat/login', 'GET campaign/404', 'GET campaign/422', 'GET campaign/9936']);
})->with([
    'every country, by the click, no limit a day' => [['countries' => [], 'paytype' => 2, 'dailyBudget' => 0.0, 'adFormat' => 'IN_PAGE_NATIVE'], [[], 'In-page native', 'click', '0.250000', '0.00']],
    'everywhere but in two countries' => [['isCountriesInclude' => false], [null, 'Popunder', 'cpm', '0.250000', '100.00']],
    'a bid for each ad space' => [['orderType' => 'PerSite'], [['US', 'CA'], 'Popunder', null, null, '100.00']],
    'a floor for an exchange' => [['integrationType' => 'OPEN_RTB', 'adFormat' => 'SOMETHING_NEW'], [['US', 'CA'], null, null, null, '100.00']],
]);

it('puts ad spaces on the campaign’s blacklist and takes them off, each by its ID, sending none that can’t be one', function () {
    $campaigns = [9936 => ['excluded' => [7, 8]]];
    huntNetwork($campaigns, gone: [13]);

    $result = $this->connector->applyBlockDelta($this->session, '9936', TrafficBlockLevel::Site, ['8', '12', '13', '14', 'cats.example.com', '99999999999'], ['7', '99']);

    // 8 is on it already and 99 isn't: neither is sent. 13, which the network no longer has, costs the others nothing.
    expect($result)->applied->toBeFalse()->httpStatus->toBe(200)->listed->toBe(['8', '12', '14'])
        ->and(huntChanges())->toBe([['DELETE campaign/9936/exclude/7/remove', []], ['POST campaign/exclude/9936/adspaces', [12, 13, 14]], ['POST campaign/exclude/9936/adspaces', [12, 13]], ['POST campaign/exclude/9936/adspaces', [12]], ['POST campaign/exclude/9936/adspaces', [13]], ['POST campaign/exclude/9936/adspaces', [14]]])
        ->and($this->connector->applyBlockDelta($this->session, '9936', TrafficBlockLevel::Site, ['12'], ['7']))->applied->toBeTrue()->httpStatus->toBeNull();
});

it('neither blocks nor lets go on a campaign that buys the ad spaces it lists, or one it can’t read', function (array $campaign, TrafficConnectorFailure $failure) {
    $campaigns = [9936 => ['excluded' => [7], ...$campaign], 9937 => []];
    huntNetwork($campaigns);

    foreach ([[['12'], []], [[], ['7']]] as [$add, $remove]) {
        expect(fn () => $this->connector->applyBlockDelta($this->session, '9936', TrafficBlockLevel::Site, $add, $remove))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
    }

    // The others' lists are read all the same; one deleted there and one of another account's are left out.
    $read = $this->connector->blockLists($this->session, ['9936', '404', '422', 'made-up', '9937'], TrafficBlockLevel::Site);

    expect(huntChanges())->toBe([])
        ->and($read->lists)->toBe([9937 => []])
        ->and($read->failure?->campaignId)->toBe($failure === TrafficConnectorFailure::Unsupported ? null : '9936');
})->with([
    'Target Zones' => [['orderType' => 'PerSite'], TrafficConnectorFailure::Unsupported],
    'no word of what it buys' => [['orderType' => null], TrafficConnectorFailure::UnexpectedResponse],
    'another campaign' => [['campCode' => 1], TrafficConnectorFailure::UnexpectedResponse],
    'a blacklist of something else' => [['excluded' => 'unsaid'], TrafficConnectorFailure::UnexpectedResponse],
]);

/** What a sign-in is answered with, as the documentation shows it. */
function huntLogin(array $says = []): mixed
{
    return Http::response(['id' => 10234, 'role' => 'ADVERTISER', 'token' => 's1', 'currency' => 'USD', 'clientCode' => 45821, 'clientType' => 'ADN', 'companyName' => 'Abc Corp', ...$says]);
}

/** @param  list<array<string, mixed>>  $rows */
function huntReport(array $rows): array
{
    return ['onHold' => false, 'reports' => $rows, 'totals' => ['revenue' => array_sum(array_map(fn (array $row): float => (float) ($row['revenue'] ?? 0), $rows)), 'cost' => 0.1, 'clicks' => 1, 'impressions' => 1]];
}

/** A row of `POST /report/stats` by campaign and ad space: `revenue` is what the advertiser paid, `cost` what the publisher got of it. */
function huntRow(int $campaign, ?int $adSpace, float $paid, int $clicks, int $impressions, array $says = []): array
{
    return ['campCode' => $campaign, 'campaign' => 'Main US Campaign', 'aid' => $adSpace, 'adspace' => 'Main_Header_POP', 'revenue' => $paid, 'cost' => $paid / 2, 'paidCost' => $paid / 2, 'clicks' => $clicks, 'impressions' => $impressions, ...$says];
}

/** @return list<string> every call made, in order */
function huntCalls(): array
{
    return Http::recorded()->map(fn (array $pair): string => $pair[0]->method().' '.explode('/v3/', $pair[0]->url())[1])->values()->all();
}

/** @return list<array{0: string, 1: array<mixed>}> the changes of what campaigns exclude, in order, each with what was sent */
function huntChanges(): array
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'DELETE' || str_ends_with($request->url(), '/adspaces'))
        ->map(fn (array $pair): array => [$pair[0]->method().' '.explode('/v3/', $pair[0]->url())[1], $pair[0]->data()])->values()->all();
}

/**
 * TrafficHunt as its files describe it: the campaigns given, by ID, each with
 * the fields a test names over the documentation's, and `excluded`, its
 * blacklist, changed as the calls change it. Campaign 422 is another
 * account's.
 *
 * @param  array<int, array<string, mixed>>  $campaigns
 * @param  (Closure(array<string, mixed>): array<string, mixed>)|null  $report  the answer to a report
 * @param  list<int>  $gone  ad spaces it no longer has
 */
function huntNetwork(array &$campaigns, ?Closure $report = null, array $gone = []): void
{
    Http::fake(['adv.traffichunt.com/apiv3/v3/*' => function (Request $request) use (&$campaigns, $report, $gone) {
        $path = explode('/v3/', $request->url())[1];

        if ($path === 'auth/stat/login') {
            return ($request->data()['password'] ?? null) === md5('hunt-pass') ? huntLogin() : Http::response(['errors' => [['message' => 'Incorrect username or password! '.$request->body()]]], 422);
        }

        if (! $request->hasHeader('sessionid', 's1') || $request->hasHeader('Authorization')) {
            return Http::response(['message' => 'Unauthorized'], 401);
        }

        if ($path === 'report/stats') {
            return Http::response($report === null ? huntReport([]) : $report($request->data()));
        }

        preg_match('#^campaign/(?:exclude/)?(\d+)(?:/exclude|/adspaces)?(?:/(\d+)/remove)?$#', $path, $match);
        $id = (int) ($match[1] ?? 0);

        if (! isset($campaigns[$id])) {
            return Http::response(['message' => 'No'], $id === 422 ? 422 : 404);
        }

        $excluded = $campaigns[$id]['excluded'] ?? [];

        if ($path === 'campaign/'.$id) {
            return Http::response([
                'campCode' => $id, 'name' => 'Main US Campaign', 'adFormat' => 'POPUNDER', 'integrationType' => 'DEFAULT', 'orderType' => 'RON', 'paytype' => 1,
                'offerPrice' => 0.25, 'ronOfferprice' => 0.25, 'dailyBudget' => 100.0, 'lifeTimeBudget' => 1000.0, 'isCountriesInclude' => true,
                'countries' => [['code' => 'US', 'name' => 'UNITED STATES OF AMERICA'], ['code' => 'CA', 'name' => 'CANADA']], 'devices' => [], 'inventories' => [],
                ...array_diff_key($campaigns[$id], ['excluded' => 0]),
            ]);
        }

        if ($request->method() === 'GET') {
            return Http::response($excluded === 'unsaid' ? [['name' => 'No ID']] : array_map(fn (int $adSpace): array => ['id' => $adSpace, 'name' => 'Named'], $excluded));
        }

        if ($request->method() === 'DELETE') {
            $campaigns[$id]['excluded'] = array_values(array_diff($excluded, [(int) $match[2]]));

            return Http::response('');
        }

        $sent = $request->data();

        if (array_filter($sent, 'is_int') !== $sent || array_intersect($sent, $gone) !== []) {
            return Http::response(['message' => 'Bad request'], 400);
        }

        $campaigns[$id]['excluded'] = array_values(array_unique([...$excluded, ...$sent]));

        return Http::response('');
    }]);
}
