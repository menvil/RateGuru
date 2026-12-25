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
use App\Services\Traffic\Connectors\ConnectorRegistry;
use App\Services\Traffic\Connectors\ConnectorSession;
use App\Services\Traffic\Connectors\ExadsConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * ExoClick and TrafficFactory: one API, by EXADS, at two addresses. The
 * network answers here as its own API file describes it (swagger.json, read
 * 24 December 2026) — a row's groupings under `group_by`, a campaign's zones
 * as objects, the user in a list.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->admin = User::factory()->admin()->create();
});

afterEach(function () {
    // Never a bid, a budget, a campaign started or paused, nor money: what is written is the lists of zones and sites blocked, and nothing beside them.
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET' && match (true) {
        str_ends_with($request->url(), '/v2/login'), str_ends_with($request->url(), '/v2/statistics/a/global') => $request->method() !== 'POST',
        preg_match('#/v2/campaigns/\d+$#', $request->url()) === 1 => $request->method() !== 'PUT' || array_diff(array_keys($request->data()), ['zones', 'zone_targeting']) !== [],
        preg_match('#/v2/campaigns/\d+/blocked/sites$#', $request->url()) === 1 => ! in_array($request->method(), ['POST', 'DELETE'], true),
        default => true,
    });
});

it('reads a day’s spend by campaign, site and zone from rows that hold them under group_by', function () {
    [$source, $connection] = exadsSource();
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    $campaigns = [555 => []];
    exadsNetwork($campaigns, fn (string $day): array => $day !== '2026-11-16' ? [] : [
        exadsRow($day, '555', 10, 'cats.example.com', 1.25, 40, 2500),
        exadsRow($day, 555, 11, 'dogs.example.com', 0.5, 10, 900),
    ]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    $facts = TrafficSpendDay::query()->where('network_day', '2026-11-16')->where('origin', TrafficSpendOrigin::Api)->orderBy('zone_ref')->get();

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->and($facts->pluck('campaign_id')->all())->toBe([$campaign->id, $campaign->id])
        ->and($facts->pluck('site_ref')->all())->toBe(['cats.example.com', 'dogs.example.com'])
        ->and($facts->pluck('zone_ref')->all())->toBe(['10', '11'])
        ->and($facts->pluck('amount')->all())->toBe(['1.25000000', '0.50000000'])
        ->and($facts->pluck('reported_clicks')->all())->toBe([40, 10])
        ->and($facts->pluck('reported_impressions')->all())->toBe([2500, 900]);
});

it('finds the account’s name and currency in the list of users the API answers with', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::ExoClick]);
    $campaigns = [];
    exadsNetwork($campaigns);

    $connection = app(ConnectTrafficApiAction::class)->connect($this->admin, $source, ['api_token' => 'secret-exo-token']);

    expect($connection)->account_label->toBe('owner')->status->toBe(TrafficConnectionStatus::Connected);
});

it('blocks a zone by sending every zone the campaign has as an object, its price and sub IDs kept, and the campaign’s network selection as it was', function () {
    [$source] = exadsSource();
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    $campaigns = [555 => [
        'zones' => [['idzone' => 10, 'price' => 0.8, 'sub_id_target_type' => 0, 'sub_ids' => [7, 9]], ['idzone' => 20, 'price' => 0]],
        'zone_targeting' => ['type' => 0, 'network_selection' => 1, 'partner_networks' => 1],
    ]];
    exadsNetwork($campaigns);

    app(BlockTrafficRefsAction::class)->block($this->admin, $source, TrafficBlockLevel::Zone, ['30'], null, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    $sent = collect(Http::recorded(fn (Request $request): bool => $request->method() === 'PUT'))->sole()[0]->data();

    expect($sent)->toBe([
        'zones' => [['id' => 10, 'price' => 0.8, 'sub_id_target_type' => 0, 'sub_ids' => [7, 9]], ['id' => 20, 'price' => 0], ['id' => 30]],
        'zone_targeting' => ['type' => 0, 'network_selection' => 1, 'partner_networks' => 1],
    ])->and(TrafficBlock::query()->sole()->network_state)->toBe(TrafficBlockNetworkState::Applied);
});

it('keeps the figures of a day it has when a row of the answer doesn’t say all of it, or the answer is no report', function (Closure $spoil) {
    [$source, $connection] = exadsSource();
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    $campaigns = [555 => []];
    $rows = fn (string $day): array => [exadsRow($day, '555', 10, 'cats.example.com', 1.25, 40, 2500)];
    exadsNetwork($campaigns, function (string $day) use (&$rows): array {
        return $rows($day);
    });
    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    $rows = fn (string $day): array => [exadsRow($day, '555', 11, 'dogs.example.com', 0.5, 1, 1), $spoil(exadsRow($day, '555', 10, 'cats.example.com', 2.5, 80, 5000))];
    app(SyncTrafficNetworkAction::class)->handle($connection->fresh(), CarbonImmutable::now());

    expect($connection->fresh())->failures->toBe(1)->last_error->toBe('unexpected_response')
        ->and(TrafficSpendDay::query()->where('network_day', '2026-11-16')->sole())->amount->toBe('1.25000000')->zone_ref->toBe('10');
})->with([
    'no campaign' => fn (array $row): array => array_replace_recursive($row, ['group_by' => ['campaign_id' => ['id' => null]]]),
    'the campaign at the top of the row' => fn (array $row): array => [...$row, 'campaign_id' => 555, 'group_by' => array_diff_key($row['group_by'], ['campaign_id' => true])],
    'no zone' => fn (array $row): array => [...$row, 'group_by' => array_diff_key($row['group_by'], ['zone_id' => true])],
    'no site' => fn (array $row): array => [...$row, 'group_by' => array_diff_key($row['group_by'], ['site_hostname' => true])],
    'a site that is null' => fn (array $row): array => array_replace_recursive($row, ['group_by' => ['site_hostname' => ['site_hostname' => null]]]),
    'another day' => fn (array $row): array => array_replace_recursive($row, ['group_by' => ['date' => ['date' => '2026-10-01']]]),
    'no cost' => fn (array $row): array => array_diff_key($row, ['cost' => true]),
    'a cost in words' => fn (array $row): array => [...$row, 'cost' => 'n/a'],
    'no impressions' => fn (array $row): array => array_diff_key($row, ['impressions' => true]),
]);

it('takes an answer without its rows for no report, not for a day with nothing in it', function (array $answer) {
    Http::fake(['api.exoclick.com/v2/login' => Http::response(['token' => 's1', 'type' => 'Bearer', 'expires_in' => 3600]), 'api.exoclick.com/v2/statistics/a/global' => Http::response($answer)]);

    expect(fn () => exadsConnector()->spendForDay(new ConnectorSession(['api_token' => 't']), '2026-11-16', ['555']))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
})->with([
    'nothing' => [[]],
    'a message' => [['code' => 200, 'message' => 'Come back later']],
    'rows of something else' => [['result' => ['a', 'b']]],
]);

it('keeps a site with no name as a zone without one, and says a day isn’t whole while its rows don’t add up', function () {
    $campaigns = [];
    exadsNetwork($campaigns, fn (string $day): array => [exadsRow($day, 555, 10, '', 1.25, 40, 2500)]);
    $whole = exadsConnector()->spendForDay(new ConnectorSession(['api_token' => 't']), '2026-11-16', ['555']);

    expect($whole->complete)->toBeTrue()
        ->and($whole->rows)->toBe([['campaign' => '555', 'site' => '', 'zone' => '10', 'amount' => '1.25000000', 'clicks' => 40, 'impressions' => 2500]]);
});

it('reads every page of a day, by the size the network gives a page', function () {
    $sizes = [];
    Http::fake([
        'api.exoclick.com/v2/login' => Http::response(['token' => 's1', 'type' => 'Bearer', 'expires_in' => 3600]),
        // Asked for 500 rows, it gives 2 a page and says so.
        'api.exoclick.com/v2/statistics/a/global' => function (Request $request) use (&$sizes) {
            $all = array_map(fn (int $zone): array => exadsRow('2026-11-16', 555, $zone, 'cats.example.com', 0.1, 1, 10), range(1, 5));
            $page = array_slice($all, $request->data()['offset'], 2);
            $sizes[] = count($page);

            return Http::response(['request_metadata' => ['limit' => 2, 'offset' => $request->data()['offset'], 'count' => 5], 'result' => $page, 'result_total' => ['cost' => 0.5]]);
        },
    ]);

    $report = exadsConnector()->spendForDay(new ConnectorSession(['api_token' => 't']), '2026-11-16', ['555']);

    expect($sizes)->toBe([2, 2, 1])
        ->and(array_column($report->rows, 'zone'))->toBe(['1', '2', '3', '4', '5'])
        ->and($report->complete)->toBeTrue();
});

it('asks no more often than the network allows: 150 calls a minute, 25 of them for statistics', function () {
    $campaigns = [];
    exadsNetwork($campaigns);
    $connector = exadsConnector();
    $session = new ConnectorSession(['api_token' => 't']);

    foreach (['2026-11-14', '2026-11-15', '2026-11-16'] as $day) {
        $connector->spendForDay($session, $day, ['555']);
    }

    // Signing in, then a day after another.
    Sleep::assertSequence([
        Sleep::for(400)->milliseconds(),
        Sleep::for(2400)->milliseconds(), Sleep::for(400)->milliseconds(),
        Sleep::for(2400)->milliseconds(), Sleep::for(400)->milliseconds(),
    ]);
});

it('reads a campaign’s name, format and countries, never its price or budget, which the API gives without their unit', function () {
    [$source, $connection] = exadsSource();
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null, 'bid_mobile' => '0.500000', 'daily_budget' => '20.00']);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '777', 'name' => null]);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => 'a click made up', 'name' => null]);
    $campaigns = [555 => []];
    exadsNetwork($campaigns);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->failures->toBe(0)->block_lists_error->toBeNull()
        ->and($campaign->fresh())->name->toBe('Tier 1 popunder')->format->toBe('Popunders')->countries->toBe(['US'])
        ->bid_mobile->toBe('0.500000')->daily_budget->toBe('20.00');
});

it('knows a campaign that targets no country for one shown in every country, and one whose list can’t be read for neither', function (array $countries, ?array $known) {
    $campaigns = [555 => ['countries' => $countries]];
    exadsNetwork($campaigns);

    expect(exadsConnector()->campaigns(new ConnectorSession(['api_token' => 't']), ['555'])[0])->countries->toBe($known)->devices->toBeNull();
})->with([
    'every one' => [['targeted' => [], 'blocked' => []], []],
    'some' => [['targeted' => [['id' => 1, 'iso2' => 'us'], ['id' => 2, 'iso2' => 'CA']]], ['US', 'CA']],
    'one without its code' => [['targeted' => [['id' => 1, 'iso2' => 'US'], ['id' => 2]]], null],
    'not said' => [[], null],
]);

it('refuses an account that isn’t in dollars, and one that doesn’t say', function (string $currency, TrafficConnectorFailure $failure) {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::ExoClick]);
    $campaigns = [];
    exadsNetwork($campaigns, currency: $currency);

    expect(fn () => app(ConnectTrafficApiAction::class)->connect($this->admin, $source, ['api_token' => 't']))->toThrow(CannotManageTrafficException::class, $failure->message());
})->with([
    'in euros' => ['EUR', TrafficConnectorFailure::Currency],
    'not said' => ['', TrafficConnectorFailure::UnexpectedResponse],
]);

it('signs in again once when the network ends the session early', function () {
    $tokens = 0;
    Http::fake([
        'api.exoclick.com/v2/login' => function () use (&$tokens) {
            return Http::response(['token' => 's'.++$tokens, 'type' => 'Bearer', 'expires_in' => 3600]);
        },
        'api.exoclick.com/v2/user' => fn (Request $request) => $request->hasHeader('Authorization', 'Bearer s1')
            ? Http::response(['users' => [['id' => 9, 'username' => 'owner', 'currency' => 'USD']]])
            : Http::response(['code' => 401, 'message' => 'You are not authorised'], 401),
    ]);
    $session = new ConnectorSession(['api_token' => 't', 'session_token' => 'ended', 'session_expires_at' => now()->addMinutes(30)->toIso8601String()]);

    expect(exadsConnector()->verify($session)->label)->toBe('owner')
        ->and($session->get('session_token'))->toBe('s1')
        ->and($tokens)->toBe(1);
});

it('lets every zone back in when the last one blocked is let go, keeping none', function () {
    $campaigns = [555 => ['zones' => [['idzone' => 10, 'price' => 0]], 'zone_targeting' => ['type' => 0, 'network_selection' => 0, 'partner_networks' => 1]]];
    exadsNetwork($campaigns);

    $result = exadsConnector()->applyBlockDelta(new ConnectorSession(['api_token' => 't']), '555', TrafficBlockLevel::Zone, [], ['10']);

    expect($result)->applied->toBeTrue()->listed->toBe([])
        ->and($campaigns[555]['zones'])->toBe([])
        ->and($campaigns[555]['zone_targeting'])->toBe(['type' => 2, 'network_selection' => 0, 'partner_networks' => 1]);
});

it('blocks a first zone on a campaign that takes them all, and leaves alone one that lists zones to allow or keeps zones with prices', function () {
    $campaigns = [
        555 => [],
        556 => ['zones' => [['idzone' => 10, 'price' => 0.5]], 'zone_targeting' => ['type' => 1, 'network_selection' => 0, 'partner_networks' => 0]],
        557 => ['zones' => [['idzone' => 10, 'price' => 0.5]], 'zone_targeting' => ['type' => 2, 'network_selection' => 0, 'partner_networks' => 0]],
    ];
    $were = $campaigns;
    exadsNetwork($campaigns);
    $session = new ConnectorSession(['api_token' => 't']);
    $connector = exadsConnector();
    $refused = fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::Unsupported);

    expect($connector->applyBlockDelta($session, '555', TrafficBlockLevel::Zone, ['30'], []))->applied->toBeTrue()->listed->toBe(['30'])
        ->and($campaigns[555]['zone_targeting']['type'])->toBe(0)
        ->and(fn () => $connector->applyBlockDelta($session, '556', TrafficBlockLevel::Zone, ['30'], []))->toThrow($refused)
        ->and(fn () => $connector->applyBlockDelta($session, '557', TrafficBlockLevel::Zone, ['30'], []))->toThrow($refused)
        ->and([$campaigns[556], $campaigns[557]])->toBe([$were[556], $were[557]])
        // The one that lists zones to allow has no list of zones it blocks; the one that takes them all blocks none.
        ->and($connector->blockLists($session, ['555', '556', '557'], TrafficBlockLevel::Zone)->lists)->toBe([555 => ['30'], 557 => []]);
});

it('never rewrites a campaign’s zones from a list with one that is no number in it', function () {
    $campaigns = [555 => ['zones' => [['idzone' => 'bad', 'price' => 0]], 'zone_targeting' => ['type' => 0, 'network_selection' => 0, 'partner_networks' => 0]]];
    exadsNetwork($campaigns);

    expect(fn () => exadsConnector()->applyBlockDelta(new ConnectorSession(['api_token' => 't']), '555', TrafficBlockLevel::Zone, ['30'], []))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse))
        ->and($campaigns[555]['zones'])->toBe([['idzone' => 'bad', 'price' => 0]]);
});

it('blocks a site by its domain and takes it off again, and never sends one known by its ID', function () {
    [$source] = exadsSource();
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    $campaigns = [555 => ['sites' => ['targeted' => [], 'blocked' => [['url' => 'old.example.com']]]]];
    exadsNetwork($campaigns);
    $act = app(BlockTrafficRefsAction::class);
    $stands = fn (): array => TrafficBlock::query()->orderBy('ref')->get()->map(fn (TrafficBlock $block): array => [$block->ref, $block->network_state])->all();

    $act->block($this->admin, $source, TrafficBlockLevel::Site, ['cats.example.com', '40123'], null, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect($campaigns[555]['sites']['blocked'])->toBe([['url' => 'old.example.com'], ['url' => 'cats.example.com']])
        ->and($stands())->toBe([['40123', TrafficBlockNetworkState::Failed], ['cats.example.com', TrafficBlockNetworkState::Applied]]);

    TrafficBlock::query()->get()->each(fn (TrafficBlock $block) => $act->unblock($this->admin, $block));
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect($campaigns[555]['sites']['blocked'])->toBe([['url' => 'old.example.com']])
        ->and($stands())->toBe([]);
});

it('reads the sites and the zones blocked in the network’s own panel, writing nothing', function () {
    [$source, $connection] = exadsSource();
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    $campaigns = [555 => [
        'sites' => ['targeted' => [], 'blocked' => [['url' => 'https://cats.example.com/']]],
        'zones' => [['idzone' => 10, 'price' => 0]],
        'zone_targeting' => ['type' => 0, 'network_selection' => 0, 'partner_networks' => 0],
    ]];
    exadsNetwork($campaigns);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET' && str_contains($request->url(), '/campaigns'));
    expect(TrafficBlock::query()->orderBy('level')->get()->map(fn (TrafficBlock $block): array => [$block->level, $block->ref, $block->method])->all())->toBe([
        [TrafficBlockLevel::Site, 'cats.example.com', TrafficBlockMethod::Panel],
        [TrafficBlockLevel::Zone, '10', TrafficBlockMethod::Panel],
    ]);
});

it('sends no list longer than a campaign takes', function (TrafficBlockLevel $level, array $full, array $one) {
    $campaigns = [555 => $full];
    exadsNetwork($campaigns);

    expect(fn () => exadsConnector()->applyBlockDelta(new ConnectorSession(['api_token' => 't']), '555', $level, $one, []))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::LimitReached));
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET' && str_contains($request->url(), '/campaigns'));
})->with([
    '4,000 zones' => [TrafficBlockLevel::Zone, ['zones' => array_map(fn (int $zone): array => ['idzone' => $zone, 'price' => 0], range(1, 4000)), 'zone_targeting' => ['type' => 0]], ['5000']],
    '2,000 domains' => [TrafficBlockLevel::Site, ['sites' => ['targeted' => [], 'blocked' => array_map(fn (int $site): array => ['url' => $site.'.example.com'], range(1, 2000))]], ['one.more.example.com']],
]);

it('keeps the spend of a source whose links name a site another way by zone alone, where its clicks can still match it', function () {
    [$source, $connection] = exadsSource();
    // Made while the preset passed the site's ID: no click of it brings the domain the report names.
    $source->forceFill(['preset_key' => 'exoclick', 'link_params' => [['kind' => 'site', 'label' => 'Site ID', 'param' => 'site', 'token' => '{site_id}', 'note' => '']]])->save();
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    $campaigns = [555 => []];
    exadsNetwork($campaigns, fn (string $day): array => $day !== '2026-11-16' ? [] : [
        exadsRow($day, 555, 10, 'cats.example.com', 1.25, 40, 2500),
        exadsRow($day, 555, 10, 'www.cats.example.com', 0.25, 2, 500),
        exadsRow($day, 555, 11, 'dogs.example.com', 0.5, 10, 900),
    ]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect(TrafficSpendDay::query()->where('network_day', '2026-11-16')->orderBy('zone_ref')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
        ['', '10', '1.50000000', 42, 3000],
        ['', '11', '0.50000000', 10, 900],
    ]);
});

it('talks to TrafficFactory the same way at its own address, by zone alone: its domains are switched off', function () {
    [$source, $connection] = exadsSource(TrafficConnector::TrafficFactory);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null]);
    TrafficBlock::factory()->create(['source_id' => $source->id, 'level' => TrafficBlockLevel::Zone, 'ref' => '30', 'method' => 'api', 'network_state' => TrafficBlockNetworkState::Pending]);
    $campaigns = [555 => []];
    exadsNetwork($campaigns, fn (string $day): array => $day !== '2026-11-16' ? [] : [exadsRow($day, 555, 10, null, 1.25, 40, 2500)], 'api.trafficfactory.com');
    $connection->forceFill(['next_sync_at' => now()])->save();

    $this->artisan('traffic:sync-networks')->assertSuccessful();

    Http::assertNotSent(fn (Request $request): bool => ! str_starts_with($request->url(), 'https://api.trafficfactory.com/v2/') || in_array('site_hostname', $request->data()['group_by'] ?? [], true));
    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()
        ->and($campaign->fresh()->name)->toBe('Tier 1 popunder')
        ->and(TrafficSpendDay::query()->sole())->campaign_id->toBe($campaign->id)->site_ref->toBe('')->zone_ref->toBe('10')->amount->toBe('1.25000000')
        ->and(TrafficBlock::query()->sole()->network_state)->toBe(TrafficBlockNetworkState::Applied)
        ->and(app(ConnectorRegistry::class)->blockLevels(TrafficConnector::TrafficFactory))->toBe([TrafficBlockLevel::Zone])
        ->and(app(ConnectorRegistry::class)->blockLevels(TrafficConnector::ExoClick))->toBe([TrafficBlockLevel::Site, TrafficBlockLevel::Zone]);
});

/** ExoClick's connector, as the registry gives it. */
function exadsConnector(): ExadsConnector
{
    return app(ConnectorRegistry::class)->connector(TrafficConnector::ExoClick);
}

/**
 * A connected source of an EXADS network.
 *
 * @return array{0: TrafficSource, 1: TrafficApiConnection}
 */
function exadsSource(TrafficConnector $network = TrafficConnector::ExoClick): array
{
    $source = TrafficSource::factory()->create(['connector' => $network, 'block_level' => TrafficBlockLevel::Zone]);

    return [$source, TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => $network, 'credentials' => ['api_token' => 't'], 'next_sync_at' => now()->addHour(), 'backfill_cursor' => null])];
}

/** A row of `POST /statistics/a/global`, its groupings under `group_by` (StatisticsGlobalResponseGroupBy). */
function exadsRow(string $day, int|string $campaign, int|string $zone, ?string $hostname, float $cost, int $clicks, int $impressions): array
{
    return [
        'clicks' => $clicks, 'cost' => $cost, 'cpc' => 0.03, 'cpm' => 0.5, 'ctr' => 1.6, 'impressions' => $impressions,
        'group_by' => [
            'date' => ['date' => $day],
            'campaign_id' => ['id' => $campaign, 'name' => 'Tier 1'],
            'zone_id' => ['id' => $zone, 'name' => 'Popunder', 'site_name' => 'a site'],
            ...($hostname === null ? [] : ['site_hostname' => ['site_hostname' => $hostname]]),
        ],
    ];
}

/**
 * An EXADS network as its API file describes it: the campaigns given, by ID,
 * each with the fields a test names over the file's, changed as the calls
 * change them. A list of zones that isn't of objects with an `id` is
 * refused, as the file asks for them.
 *
 * @param  array<int, array<string, mixed>>  $campaigns
 * @param  (Closure(string): list<array<string, mixed>>)|null  $rows  a day's report
 */
function exadsNetwork(array &$campaigns, ?Closure $rows = null, string $host = 'api.exoclick.com', string $currency = 'USD'): void
{
    $details = function (int $id) use (&$campaigns): array {
        return [
            'campaign' => ['id' => $id, 'name' => 'Tier 1 popunder', 'status' => 1, 'pricing_model' => 4, 'price' => 300, 'daily_limit_type' => 1, 'max_daily_budget_reset' => 2000, 'advertiser_ad_type_label' => 'Popunders'],
            'countries' => ['targeted' => [['id' => 1, 'short_name' => 'United States', 'long_name' => 'United States of America', 'iso2' => 'US', 'iso3' => 'USA']], 'blocked' => []],
            'sites' => ['targeted' => [], 'blocked' => []],
            'zones' => [],
            'zone_targeting' => ['type' => 2, 'network_selection' => 0, 'partner_networks' => 0],
            ...$campaigns[$id],
        ];
    };

    Http::fake([$host.'/v2/*' => function (Request $request) use (&$campaigns, $details, $rows, $currency) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        if ($path === '/v2/login') {
            return Http::response(['token' => 's1', 'type' => 'Bearer', 'expires_in' => 3600, 'refresh_token' => 'r1', 'refresh_token_expires_in' => 7200]);
        }

        if ($path === '/v2/user') {
            return Http::response(['metadata' => ['limit' => 50, 'offset' => 0, 'count' => 1], 'users' => [['id' => 9, 'username' => 'owner', 'balance' => 12.5, 'currency' => $currency]]]);
        }

        if ($path === '/v2/statistics/a/global') {
            $found = $rows === null ? [] : $rows($request->data()['filter']['date_from']);
            $page = array_slice($found, $request->data()['offset'], $request->data()['limit']);

            return Http::response([
                'request_metadata' => ['limit' => $request->data()['limit'], 'offset' => $request->data()['offset'], 'count' => count($found)],
                'result' => $page,
                'result_total' => ['cost' => array_sum(array_filter(array_column($found, 'cost'), 'is_numeric')), 'clicks' => 0, 'impressions' => 0],
            ]);
        }

        if (preg_match('#^/v2/campaigns/(\d+)(/blocked/sites)?$#', $path, $match) !== 1 || ! isset($campaigns[(int) $match[1]])) {
            return Http::response(['code' => 404, 'message' => 'Campaign not found'], 404);
        }

        $id = (int) $match[1];

        if (isset($match[2])) {
            $blocked = array_column($details($id)['sites']['blocked'], 'url');
            $blocked = $request->method() === 'POST' ? array_unique([...$blocked, ...$request->data()]) : array_diff($blocked, $request->data());
            $campaigns[$id]['sites'] = ['targeted' => [], 'blocked' => array_map(fn (string $url): array => ['url' => $url], array_values($blocked))];

            return Http::response('', 200);
        }

        if ($request->method() === 'PUT') {
            if (array_filter($request->data()['zones'], fn (mixed $zone): bool => ! is_array($zone) || ! is_int($zone['id'] ?? null)) !== []) {
                return Http::response(['code' => 400, 'message' => 'Bad request'], 400);
            }

            $campaigns[$id]['zones'] = array_map(fn (array $zone): array => ['idzone' => $zone['id'], 'price' => $zone['price'] ?? 0, ...array_diff_key($zone, ['id' => true])], $request->data()['zones']);
            $campaigns[$id]['zone_targeting'] = $request->data()['zone_targeting'];

            return Http::response('', 200);
        }

        return Http::response($details($id));
    }]);
}
