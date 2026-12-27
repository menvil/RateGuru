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
use App\Enums\TrafficSpendOrigin;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Models\TrafficApiConnection;
use App\Models\TrafficBlock;
use App\Models\TrafficCampaign;
use App\Models\TrafficSource;
use App\Models\TrafficSpendDay;
use App\Models\User;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorSession;
use App\Services\Traffic\Connectors\PopCashConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * PopCash answers here as its own API file describes it (swagger.yaml 2.1,
 * read 25 December 2026) — a report under `report` beside `isQueued`, a
 * campaign at the top of its answer, its excluded websites under `website`
 * with what the list is for.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    $this->admin = User::factory()->admin()->create();
    $this->session = new ConnectorSession(['api_key' => 'k']);
    $this->popcash = new PopCashConnector;
});

afterEach(function () {
    // Never a bid, a budget, a campaign started or paused, money, nor the account's blacklist: reports are asked for, and what is written is the websites a campaign excludes.
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET' && ($request->method() !== 'POST' || preg_match('#^https://api\.popcash\.net/(reports/advertiser(/campaign/\d+)?|campaigns/\d+/targeting)$#', $request->url()) !== 1));
});

it('connects with a key it checked, sent in a header and never in an address, to an account that counts in dollars', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::PopCash]);
    popcashNetwork();

    $connection = app(ConnectTrafficApiAction::class)->connect($this->admin, $source, ['api_key' => 'secret-popcash-key']);

    expect($connection)->status->toBe(TrafficConnectionStatus::Connected)->account_label->toBe('user123')
        ->and($this->popcash->verify($this->session)->currency)->toBe('USD');
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('X-Api-Key', 'secret-popcash-key') && $request->url() === 'https://api.popcash.net/me');
});

it('knows a refused key by what PopCash says of it, whatever the status', function (int $status, string $said) {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::PopCash]);
    Http::fake(['*' => Http::response(['errors' => ['message' => $said, 'status' => $status]], $status)]);

    expect(fn () => app(ConnectTrafficApiAction::class)->connect($this->admin, $source, ['api_key' => 'wrong']))->toThrow(CannotManageTrafficException::class, TrafficConnectorFailure::Auth->message())
        ->and(fn () => $this->popcash->spendForDay($this->session, '2026-11-16', ['555']))->toThrow(popcashFailure(TrafficConnectorFailure::Auth));
})->with([
    'as it answers' => [400, 'Missing access token!'],
    'as its file says' => [404, 'Token is invalid or missing.'],
    'without the right' => [403, 'Provided token doesn\'t have right to access this endpoint.'],
]);

it('reads a day by campaign, then each of its own campaigns that cost something by website', function () {
    [$source, $connection] = popcashSource();
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '556']);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => 'a click made up']);
    $campaigns = [555 => [], 556 => []];
    popcashNetwork($campaigns, [
        '11/16/2026' => [
            [popcashRow(['campaign' => 555], 1.75, 3400), popcashRow(['campaign' => '556'], 0, 0), popcashRow(['campaign' => 999], 4.2, 900)],
            555 => [popcashRow(['website' => 202621], 1.25, 2500), popcashRow(['website' => '215189'], '0.5', '900')],
        ],
    ]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    $facts = TrafficSpendDay::query()->where('origin', TrafficSpendOrigin::Api)->orderBy('site_ref')->get();
    $asked = Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/reports/'))->map(fn (array $pair): array => [str_replace('https://api.popcash.net/reports/advertiser', '', $pair[0]->url()), $pair[0]->data()])->values()->all();

    expect($asked)->toBe([
        ['', ['startDate' => '11/17/2026', 'endDate' => '11/17/2026', 'reportType' => 3]],
        ['', ['startDate' => '11/16/2026', 'endDate' => '11/16/2026', 'reportType' => 3]],
        ['/campaign/555', ['startDate' => '11/16/2026', 'endDate' => '11/16/2026', 'reportType' => 2]],
    ])->and($connection->fresh())->last_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->and($connection->fresh()->next_sync_at->equalTo(now()->addMinutes(15)))->toBeTrue()
        ->and($facts->map(fn (TrafficSpendDay $fact): array => [$fact->network_day, $fact->campaign_id, $fact->site_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            ['2026-11-16', $campaign->id, '202621', '1.25000000', null, 2500],
            ['2026-11-16', $campaign->id, '215189', '0.50000000', null, 900],
        ]);
});

it('takes an answer of another shape for no report, never for a day without spend', function (mixed $day, mixed $byWebsite = null, TrafficConnectorFailure $failure = TrafficConnectorFailure::UnexpectedResponse) {
    Http::fake([
        'api.popcash.net/reports/advertiser' => Http::response($day),
        'api.popcash.net/reports/advertiser/campaign/555' => Http::response($byWebsite),
    ]);

    expect(fn () => $this->popcash->spendForDay($this->session, '2026-11-16', ['555']))->toThrow(popcashFailure($failure));
})->with(function () {
    $report = fn (array ...$rows): array => ['report' => $rows, 'isQueued' => false];
    $day = $report(popcashRow(['campaign' => 555], 1.25, 2500));

    return [
        'nothing' => [[]],
        'rows and no word of the queue' => [['report' => []]],
        'no rows' => [['isQueued' => false]],
        'still queued' => [['report' => [], 'isQueued' => true], null, TrafficConnectorFailure::Timeout],
        'a row without its campaign' => [$report(popcashRow([], 1.25, 2500))],
        'a campaign by its name' => [$report(popcashRow(['campaign' => 'US popunder'], 1.25, 2500))],
        'a campaign without its cost' => [$report(array_diff_key(popcashRow(['campaign' => 555], 0, 1), ['ssp' => true]))],
        'a row without its website' => [$day, $report(popcashRow([], 1.25, 2500))],
        'a website by its domain' => [$day, $report(popcashRow(['website' => 'cats.example.com'], 1.25, 2500))],
        'a website’s cost in words' => [$day, $report(popcashRow(['website' => 7], 'n/a', 2500))],
        'a website without its impressions' => [$day, $report(array_diff_key(popcashRow(['website' => 7], 1.25, 1), ['svis' => true]))],
    ];
});

it('closes a day without spend, and leaves open one whose websites don’t add up to it', function () {
    $campaigns = [555 => []];
    popcashNetwork($campaigns, ['11/16/2026' => [[popcashRow(['campaign' => 555], 1.75, 3400)], 555 => [popcashRow(['website' => 7], 1.25, 2500)]]]);

    expect($this->popcash->spendForDay($this->session, '2026-11-15', ['555']))->rows->toBe([])->complete->toBeTrue()
        ->and($this->popcash->spendForDay($this->session, '2026-11-16', ['555']))->rows->toHaveCount(2)->complete->toBeFalse()
        // What no website accounts for stays the campaign's.
        ->rows->{1}->toMatchArray(['campaign' => '555', 'site' => '', 'amount' => '0.50000000']);
});

it('reads a campaign’s name, countries, bid and daily budget, and leaves out one PopCash doesn’t know', function () {
    [$source, $connection] = popcashSource();
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null, 'devices' => ['mobile']]);
    $everywhere = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '556', 'name' => null, 'countries' => ['US'], 'daily_budget' => '12.43']);

    foreach (['777', '778', '0555', 'a click made up'] as $unknown) {
        TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => $unknown, 'name' => null]);
    }

    // 556 is shown in every country and has its daily budget taken off; 778 is another account's.
    $campaigns = [555 => [], 556 => ['name' => 'Everyone', 'countries' => [], 'dailyBudget' => 0], 778 => null];
    popcashNetwork($campaigns);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->failures->toBe(0)->block_lists_error->toBeNull()
        ->and($campaign->fresh())->name->toBe('Campaign DEMO')->countries->toBe(['DE', 'AT'])->format->toBe('Popunder')
        ->bid_model->toBe('click')->bid_mobile->toBe('0.001500')->bid_desktop->toBe('0.001500')->daily_budget->toBe('12.43')->devices->toBe(['mobile'])
        ->and($everywhere->fresh())->name->toBe('Everyone')->countries->toBe([])->daily_budget->toBeNull()
        ->and(TrafficCampaign::query()->whereIn('external_id', ['777', '778', '0555', 'a click made up'])->whereNotNull('synced_at')->exists())->toBeFalse();
});

it('adds the websites it blocks to those a campaign excludes, and takes one off by writing the rest', function () {
    [$source] = popcashSource();
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    $campaigns = [555 => ['website' => [202621], 'type' => 1]];
    popcashNetwork($campaigns);
    $act = app(BlockTrafficRefsAction::class);
    $written = fn (): array => Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/targeting') && $request->method() === 'POST')->map(fn (array $pair): array => $pair[0]->data())->values()->all();

    // A site named by no number PopCash could have is not sent: refused, it would cost the others their block.
    $act->block($this->admin, $source, TrafficBlockLevel::Site, ['215189', '222787', 'cats.example.com', '99999999999'], null, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect($written())->toBe([['append' => true, 'siteTargeting' => 1, 'websitesIds' => [215189, 222787]]])
        ->and(TrafficBlock::query()->orderBy('ref')->get()->map(fn (TrafficBlock $block): array => [$block->ref, $block->network_state])->all())->toBe([
            ['215189', TrafficBlockNetworkState::Applied],
            ['222787', TrafficBlockNetworkState::Applied],
            ['99999999999', TrafficBlockNetworkState::Failed],
            ['cats.example.com', TrafficBlockNetworkState::Failed],
        ]);

    $act->unblock($this->admin, TrafficBlock::query()->where('ref', '215189')->sole());
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect($written()[1])->toBe(['append' => false, 'siteTargeting' => 1, 'websitesIds' => [202621, 222787]])
        ->and($campaigns[555]['website'])->toBe([202621, 222787])
        ->and(TrafficBlock::query()->where('ref', '215189')->exists())->toBeFalse();
});

it('judges a change by the list read back: a site PopCash kept on it is no site taken off', function () {
    Http::fake(['api.popcash.net/campaigns/555/targeting' => Http::response(['website' => [202621, 215189], 'type' => 1])]);

    expect($this->popcash->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, [], ['202621']))->applied->toBeFalse()->listed->toBe(['202621', '215189']);
});

it('reads what PopCash’s own panel excluded, writing nothing, and leaves alone a campaign that lists websites to allow', function () {
    [$source, $connection] = popcashSource();
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    $campaigns = [555 => ['website' => [202621], 'type' => 1], 556 => ['website' => [215189], 'type' => 2], 557 => ['website' => [], 'type' => null]];
    popcashNetwork($campaigns);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect(TrafficBlock::query()->sole())->ref->toBe('202621')->method->toBe(TrafficBlockMethod::Panel)
        ->and($this->popcash->blockLists($this->session, ['555', '556', '557', '777'], TrafficBlockLevel::Site))->failure->toBeNull()->lists->toBe([555 => ['202621'], 557 => []])
        ->and(fn () => $this->popcash->applyBlockDelta($this->session, '556', TrafficBlockLevel::Site, ['7'], []))->toThrow(popcashFailure(TrafficConnectorFailure::Unsupported));
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/targeting') && $request->method() !== 'GET');
});

it('never rewrites a list it can’t read for what it is', function (array $answer) {
    Http::fake(['api.popcash.net/campaigns/555/targeting' => Http::response($answer)]);

    expect(fn () => $this->popcash->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['7'], []))->toThrow(popcashFailure(TrafficConnectorFailure::UnexpectedResponse));
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
})->with([
    'without its websites' => [['type' => 1]],
    'websites, and no word of what they are for' => [['website' => [202621]]],
    'a website that is no ID' => [['website' => [['id' => 202621]], 'type' => 1]],
]);

/** Holds a connector's failure to the reason expected. */
function popcashFailure(TrafficConnectorFailure $failure): Closure
{
    return fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure);
}

/**
 * A connected PopCash source.
 *
 * @return array{0: TrafficSource, 1: TrafficApiConnection}
 */
function popcashSource(): array
{
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::PopCash, 'block_level' => TrafficBlockLevel::Site]);

    return [$source, TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::PopCash, 'credentials' => ['api_key' => 'k'], 'next_sync_at' => now()->addHour(), 'backfill_cursor' => null])];
}

/**
 * A row of a report (ReportAdv), with what it is broken down by.
 *
 * @param  array<string, int|string>  $by
 */
function popcashRow(array $by, float|int|string $spent, int|string $impressions): array
{
    return [...$by, 'svis' => $impressions, 'ssp' => $spent, 'conversions' => '0', 'payout' => '0.00000000'];
}

/**
 * PopCash as its API file describes it: the campaigns given, by ID, each
 * with the fields a test names over the file's — null for one of another
 * account — and their excluded websites changed as the calls change them.
 *
 * @param  array<int, array<string, mixed>|null>  $campaigns
 * @param  array<string, array<int, list<array<string, mixed>>>>  $reports  by the day as it is asked for: its rows by campaign first, then a campaign's by website, under its ID
 */
function popcashNetwork(array &$campaigns = [], array $reports = []): void
{
    $refused = fn (int $status, string $said) => Http::response(['errors' => ['message' => $said, 'status' => $status]], $status);

    Http::fake(['api.popcash.net/*' => function (Request $request) use (&$campaigns, $reports, $refused) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        if ($path === '/me') {
            return Http::response(['id' => '1234', 'username' => 'user123', 'country' => ['code' => 'DE', 'name' => 'Germany'], 'email' => 'myemail@example.org', 'phone' => '139123456', 'lifetimeEarnings' => 2928.1212, 'currentBalance' => 10018.1456]);
        }

        if (preg_match('#^/reports/advertiser(?:/campaign/(\d+))?$#', $path, $match) === 1) {
            return Http::response(['report' => $reports[$request->data()['startDate']][(int) ($match[1] ?? 0)] ?? [], 'isQueued' => false]);
        }

        if (preg_match('#^/campaigns/(\d+)(/parting|/targeting)?$#', $path, $match) !== 1 || ! array_key_exists((int) $match[1], $campaigns)) {
            return $refused(404, 'Campaign not found!');
        }

        $id = (int) $match[1];

        if ($campaigns[$id] === null) {
            return $refused(403, 'Insufficient rights');
        }

        $campaign = [
            'id' => $id, 'status' => 1, 'url' => 'http://example.org', 'name' => 'Campaign DEMO', 'bid' => 0.0015, 'frequencyCap' => 1, 'remainingBudget' => 0.002, 'budget' => 10, 'isAdult' => true,
            'countries' => [['id' => 80, 'code' => 'DE', 'name' => 'Germany'], ['id' => 14, 'code' => 'at', 'name' => 'Austria']],
            'devices' => [['id' => 2, 'name' => 'Desktop', 'operatingSystems' => []]],
            'dailyBudget' => 12.43, 'website' => [], 'type' => 1,
            ...$campaigns[$id],
        ];

        if (($match[2] ?? '') === '/parting') {
            return Http::response(['dailyBudget' => $campaign['dailyBudget'], 'remainingDailyBudget' => 2.43, 'parting' => ['timezone' => 'Etc/GMT', 'monday' => range(0, 23)]]);
        }

        if (($match[2] ?? '') === '/targeting') {
            if ($request->method() === 'POST') {
                ['append' => $append, 'siteTargeting' => $type, 'websitesIds' => $websites] = $request->data();
                $campaigns[$id] = [...$campaigns[$id], 'website' => $append ? [...$campaign['website'], ...$websites] : $websites, 'type' => $type];
                $campaign = [...$campaign, ...$campaigns[$id]];
            }

            return Http::response(['website' => $campaign['website'], 'type' => $campaign['type']]);
        }

        return Http::response(array_diff_key($campaign, ['dailyBudget' => true, 'website' => true, 'type' => true]));
    }]);
}
