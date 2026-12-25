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
use App\Filament\Pages\TrafficSourcesPage;
use App\Models\TrafficApiConnection;
use App\Models\TrafficBlock;
use App\Models\TrafficBlockEvent;
use App\Models\TrafficBlockListing;
use App\Models\TrafficCampaign;
use App\Models\TrafficSource;
use App\Models\TrafficSpendDay;
use App\Models\User;
use App\Services\Traffic\Connectors\AdniumConnector;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorRegistry;
use App\Services\Traffic\Connectors\ConnectorSession;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Livewire\Livewire;

/*
 * Adnium and AdZumo: one API at two addresses. The network answers here as
 * its reference shows it (adnium.readme.io/reference, read 25 December
 * 2026): statistics by campaign, then by site or day, every figure in a
 * string, `is_excluded` beside each site, and a refusal sent with HTTP 200.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->admin = User::factory()->admin()->create();
    $this->session = new ConnectorSession(['api_key' => 'k']);
});

afterEach(function () {
    // Never a bid, a budget, a campaign started or paused, nor money: all that is written is a site excluded or let back in.
    Http::assertNotSent(fn (Request $request): bool => match ($request->method()) {
        'GET' => preg_match('#/v1/advertiser/stats/(date|sites)/\?#', $request->url()) !== 1,
        'PUT' => preg_match('#/v1/advertiser/stats/\d+/site/\d+/(exclude|include)/\?token=k$#', $request->url()) !== 1 || $request->body() !== '',
        default => true,
    });
});

it('reads a day’s spend by campaign and site, held to what the day says each campaign cost', function () {
    [$source, $connection] = adniumSource();
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => 'a click made up']);
    // Another campaign of the account, sent elsewhere.
    adniumNetwork([555 => [7 => ['1.25', '2500', '0'], 8 => ['0.5', '900', '3']], 999 => [7 => ['4', '100', '1']]]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    $facts = TrafficSpendDay::query()->where('origin', TrafficSpendOrigin::Api)->orderBy('site_ref')->get();

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 12:15:00')
        ->and($facts->map(fn (TrafficSpendDay $fact): array => [$fact->network_day, $fact->campaign_id, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            ['2026-11-16', $campaign->id, '7', '', '1.25000000', 0, 2500],
            ['2026-11-16', $campaign->id, '8', '', '0.50000000', 3, 900],
        ]);
    // The statistics by site don't say their day, so each day is asked for alone.
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.adnium.com/v1/advertiser/stats/sites/?token=k&from=2026-11-16&to=2026-11-16&campaigns=all');
});

it('says a day isn’t whole while its sites cost less than the day says', function () {
    adniumNetwork([555 => [7 => ['1.25', '2500', '0']]], costs: [555 => '1.75']);

    expect(adniumConnector()->spendForDay($this->session, '2026-11-16', ['555']))->complete->toBeFalse()
        // What no site accounts for stays the campaign's.
        ->rows->toHaveCount(2)->rows->{1}->toMatchArray(['site' => '', 'amount' => '0.50000000']);
});

it('takes empty rows for a day with no spend, and asks nothing with no campaign to ask about', function () {
    adniumNetwork([]);

    expect(adniumConnector()->spendForDay($this->session, '2026-11-16', ['555']))->complete->toBeTrue()->rows->toBe([]);

    $asked = count(Http::recorded());
    adniumConnector()->spendForDay($this->session, '2026-11-16', ['a click made up']);

    expect(Http::recorded())->toHaveCount($asked);
});

it('refuses a report of another shape, never taking it for a day with no spend', function (array $sites, ?array $days = null) {
    Http::fake([
        '*/stats/sites/*' => Http::response($sites),
        '*/stats/date/*' => Http::response($days ?? ['count' => 1, 'rows' => ['555' => ['2026-11-16' => ['created' => '2026-11-16', 'campaign_id' => '555', 'impressions' => '2500', 'clicks' => '0', 'cpmv' => '0.5', 'spend' => '1.25']]]]),
    ]);

    expect(fn () => adniumConnector()->spendForDay($this->session, '2026-11-16', ['555']))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
})->with([
    'nothing' => [[]],
    'a count without its rows' => [['count' => 1]],
    'rows not by campaign' => [['count' => 1, 'rows' => [adniumRow(555, 7, ['1.25', '2500', '0'])]]],
    'no campaign' => [['rows' => [[array_diff_key(adniumRow(555, 7, ['1.25', '2500', '0']), ['campaign_id' => true])]]]],
    'no site' => [['rows' => [[array_diff_key(adniumRow(555, 7, ['1.25', '2500', '0']), ['site_id' => true])]]]],
    'no spend' => [['rows' => [[array_diff_key(adniumRow(555, 7, ['1.25', '2500', '0']), ['spend' => true])]]]],
    'spend in words' => [['rows' => [[adniumRow(555, 7, ['$1.25', '2500', '0'])]]]],
    'no impressions' => [['rows' => [[array_diff_key(adniumRow(555, 7, ['1.25', '2500', '0']), ['impressions' => true])]]]],
    'another day' => [['rows' => []], ['rows' => ['555' => [['created' => '2026-11-15', 'campaign_id' => '555', 'spend' => '1.25']]]]],
]);

it('takes a refusal sent with HTTP 200 for one, and the key for refused where it is about the key or the address the call came from', function (string $message, TrafficConnectorFailure $failure) {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::AdZumo]);
    Http::fake(['*' => Http::response(json_encode(['error' => 1, 'message' => $message]), 200, ['Content-Type' => 'text/html; charset=UTF-8'])]);

    expect(fn () => app(ConnectTrafficApiAction::class)->connect($this->admin, $source, ['api_key' => 'k']))->toThrow(CannotManageTrafficException::class, $failure->message())
        ->and(fn () => adniumConnector()->spendForDay($this->session, '2026-11-16', ['555']))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
})->with([
    'the key' => ['Authentication is required, please provide a valid API token', TrafficConnectorFailure::Auth],
    'the address' => ['Your IP is not allowed', TrafficConnectorFailure::Auth],
    'anything else' => ['Invalid date', TrafficConnectorFailure::Rejected],
]);

it('excludes each site in a call of its own and lets it back in, one the network refuses costing the others nothing', function () {
    [$source] = adniumSource();
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    $excluded = [555 => [6]];
    adniumNetwork([555 => [6 => ['1', '100', '0'], 7 => ['1', '100', '0'], 8 => ['1', '100', '0'], 13 => ['1', '100', '0']]], $excluded, refusing: [13]);
    $act = app(BlockTrafficRefsAction::class);
    $stands = fn (): array => TrafficBlock::query()->orderBy('id')->get()->map(fn (TrafficBlock $block): array => [$block->ref, $block->network_state])->all();

    $act->block($this->admin, $source, TrafficBlockLevel::Site, ['7', '13', '8', 'cats.example.com'], null, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect(sentToAdnium())->toBe(['555/site/7/exclude', '555/site/13/exclude', '555/site/8/exclude'])
        ->and($stands())->toBe([['7', TrafficBlockNetworkState::Applied], ['13', TrafficBlockNetworkState::Failed], ['8', TrafficBlockNetworkState::Applied], ['cats.example.com', TrafficBlockNetworkState::Failed]]);

    TrafficBlock::query()->get()->each(fn (TrafficBlock $block) => $act->unblock($this->admin, $block));
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    // The site excluded in the panel stays so.
    expect($excluded)->toBe([555 => [6]])
        ->and($stands())->toBe([])
        // One that is no number was never sent, and isn't left blocked for that.
        ->and(adniumConnector()->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, [], ['cats.example.com']))->applied->toBeTrue()->listed->toBe(['6']);
});

it('excludes a site on a campaign whose statistics don’t have it, and takes it off there again, by what the network answers to the call', function () {
    [$source, $connection] = adniumSource();
    $seen = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    // A campaign that has only just begun, and one the network doesn't take the site on.
    $new = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '556']);
    $refusing = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '557']);
    $excluded = [];
    adniumNetwork([555 => [7 => ['1', '100', '0']]], $excluded, refusing: ['557/7']);
    $act = app(BlockTrafficRefsAction::class);

    $act->block($this->admin, $source, TrafficBlockLevel::Site, ['7'], null, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();
    $listed = fn (): array => TrafficBlockListing::query()->orderBy('campaign_id')->get()->map(fn (TrafficBlockListing $listing): array => [$listing->campaign_id, $listing->listed, $listing->error])->all();

    expect($excluded)->toBe([555 => [7], 556 => [7]])
        ->and($listed())->toBe($stands = [[$seen->id, true, null], [$new->id, true, null], [$refusing->id, false, 'rejected']]);

    // The read of the lists doesn't speak of the site there, and says nothing against it.
    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh()->block_lists_error)->toBeNull()
        ->and($listed())->toBe($stands);

    $act->unblock($this->admin, TrafficBlock::query()->sole());
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect($excluded)->toBe([555 => [], 556 => []])
        ->and(TrafficBlock::query()->count())->toBe(0);
});

it('reads the sites excluded in the panel, takes none for let back in because its traffic stopped, and one its statistics say is back in for that', function () {
    [$source, $connection] = adniumSource();
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    $sites = [555 => [6 => ['1', '100', '0'], 7 => ['1', '100', '0']]];
    $excluded = [555 => [6]];
    adniumNetwork(function () use (&$sites): array {
        return $sites;
    }, $excluded);
    $read = function () use ($connection): array {
        app(SyncTrafficNetworkAction::class)->handle($connection->fresh(), CarbonImmutable::now());
        // The lists are read again six hours later.
        $this->travel(6)->hours();

        return TrafficBlock::query()->get()->map(fn (TrafficBlock $block): array => [$block->ref, $block->method, $block->network_state])->all();
    };

    expect($read())->toBe($blocked = [['6', TrafficBlockMethod::Panel, TrafficBlockNetworkState::Applied]])
        ->and(sentToAdnium())->toBe([]);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/stats/sites/?token=k&from=2026-10-18&to=2026-11-17&campaigns=555'));

    // Excluded, it sent nothing for a month, and the statistics have no more of it.
    unset($sites[555][6]);
    expect($read())->toBe($blocked);

    $sites[555][6] = ['1', '100', '0'];
    $excluded = [];
    expect($read())->toBe([])
        ->and(TrafficBlockEvent::query()->where('kind', 'gone')->sole()->ref)->toBe('6');
});

it('refuses a day whose sites cost something on a campaign the day itself doesn’t speak of', function () {
    Http::fake([
        '*/stats/sites/*' => Http::response(['count' => 1, 'rows' => ['555' => ['7' => adniumRow(555, 7, ['1.25', '100', '0'], false)]]]),
        '*/stats/date/*' => Http::response(['count' => 0, 'rows' => []]),
    ]);

    expect(fn () => adniumConnector()->spendForDay($this->session, '2026-11-16', ['555']))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
});

it('leaves a site the network was slow to exclude as it stands while its statistics don’t speak of it', function () {
    [$source, $connection] = adniumSource();
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    $block = TrafficBlock::factory()->create(['source_id' => $source->id, 'level' => TrafficBlockLevel::Site, 'ref' => '7', 'method' => 'api', 'network_state' => TrafficBlockNetworkState::Failed]);
    TrafficBlockListing::query()->create(['block_id' => $block->id, 'campaign_id' => $campaign->id, 'listed' => false, 'error' => 'timeout', 'checked_at' => now()]);
    $excluded = [];
    adniumNetwork([555 => [6 => ['1', '100', '0']]], $excluded);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    // Known not to have landed, an unblock would leave it alone, excluded there or not.
    expect(TrafficBlockListing::query()->sole())->listed->toBeFalse()->error->toBe('timeout');
});

it('writes nothing on statistics that don’t say whether a site is excluded', function (Closure $spoil) {
    Http::fake(['*' => Http::response(['count' => 1, 'rows' => ['555' => ['7' => $spoil(adniumRow(555, 7, ['1', '100', '0'], true))]]])]);

    expect(fn () => adniumConnector()->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['7'], []))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse))
        ->and(sentToAdnium())->toBe([]);
})->with([
    'not said' => [fn (array $row): array => array_diff_key($row, ['is_excluded' => true])],
    'said another way' => [fn (array $row): array => [...$row, 'is_excluded' => 'no']],
]);

it('says beside AdZumo’s key that the server’s address has to be given to it, and on its card what is read', function () {
    [$source] = adniumSource(TrafficConnector::AdZumo);
    $this->actingAs($this->admin);

    Livewire::withQueryParams(['tab' => 'sources', 'edit' => $source->id])->test(TrafficSourcesPage::class)
        ->assertSee('Add this server’s IP address (IPv4, and IPv6 if it has one) to the whitelist there first');
    Livewire::withQueryParams(['tab' => 'sources'])->test(TrafficSourcesPage::class)->set('adding', true)
        ->assertSeeInOrder(['Adnium', 'Read through the built-in connector: spend and blocking.', 'AdZumo', 'Read through the built-in connector: spend and blocking.', 'ExoClick', 'Read through the built-in connector: spend, campaigns and blocking.']);
});

it('talks to AdZumo the same way at its own address', function () {
    [$source, $connection] = adniumSource(TrafficConnector::AdZumo);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555']);
    TrafficBlock::factory()->create(['source_id' => $source->id, 'level' => TrafficBlockLevel::Site, 'ref' => '7', 'method' => 'api', 'network_state' => TrafficBlockNetworkState::Pending]);
    $excluded = [];
    adniumNetwork([555 => [7 => ['1.25', '2500', '0']]], $excluded, host: 'api.adzumo.net');
    $connection->forceFill(['next_sync_at' => now()])->save();

    $this->artisan('traffic:sync-networks')->assertSuccessful();

    Http::assertNotSent(fn (Request $request): bool => ! str_starts_with($request->url(), 'https://api.adzumo.net/v1/advertiser/'));
    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()
        ->and(TrafficSpendDay::query()->sole())->site_ref->toBe('7')->amount->toBe('1.25000000')
        ->and($excluded)->toBe([555 => [7]])
        ->and(TrafficBlock::query()->sole()->network_state)->toBe(TrafficBlockNetworkState::Applied);
});

/** Adnium's connector, as the registry gives it. */
function adniumConnector(): AdniumConnector
{
    return app(ConnectorRegistry::class)->connector(TrafficConnector::Adnium);
}

/**
 * A connected source of a network of Adnium's software.
 *
 * @return array{0: TrafficSource, 1: TrafficApiConnection}
 */
function adniumSource(TrafficConnector $network = TrafficConnector::Adnium): array
{
    $source = TrafficSource::factory()->create(['connector' => $network, 'block_level' => TrafficBlockLevel::Site]);

    return [$source, TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => $network, 'credentials' => ['api_key' => 'k'], 'next_sync_at' => now()->addHour(), 'backfill_cursor' => null])];
}

/**
 * A row of `GET /advertiser/stats/sites/`.
 *
 * @param  array{0: string, 1: string, 2: string}  $figures  spend, impressions, clicks
 */
function adniumRow(int $campaign, int $site, array $figures, bool $excluded = false): array
{
    [$spend, $impressions, $clicks] = $figures;

    return ['site_id' => (string) $site, 'campaign_id' => (string) $campaign, 'impressions' => $impressions, 'clicks' => $clicks, 'cpmv' => '0.5', 'spend' => $spend, 'site_name' => 'http://www.site'.$site.'.example/', 'is_excluded' => $excluded];
}

/**
 * The network, with traffic on 16 November 2026 alone: the excluded sites
 * of each campaign change as the calls change them, and a site is spoken of
 * only where it sent something in the days asked for.
 *
 * @param  array<int, array<int, array{0: string, 1: string, 2: string}>>|Closure  $sites  each campaign's sites, with their spend, impressions and clicks
 * @param  array<int, list<int>>  $excluded  by campaign
 * @param  array<int, string>  $costs  what the day says a campaign cost, where it isn't what its sites did
 * @param  list<int|string>  $refusing  the sites it takes no change of, on every campaign or as `campaign/site`
 */
function adniumNetwork(array|Closure $sites, array &$excluded = [], array $costs = [], array $refusing = [], string $host = 'api.adnium.com'): void
{
    Http::fake([$host.'/v1/advertiser/stats/*' => function (Request $request) use ($sites, &$excluded, $costs, $refusing) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        if ($request->method() === 'PUT') {
            [, , , , $campaign, , $site, $change] = explode('/', (string) parse_url($request->url(), PHP_URL_PATH));

            if (in_array((int) $site, $refusing, true) || in_array($campaign.'/'.$site, $refusing, true)) {
                return Http::response(['error' => 1, 'message' => 'Unable to change the site']);
            }

            $others = array_values(array_diff($excluded[(int) $campaign] ?? [], [(int) $site]));
            $excluded[(int) $campaign] = $change === 'exclude' ? [...$others, (int) $site] : $others;

            return Http::response(['error' => 0]);
        }

        $reported = $query['from'] <= '2026-11-16' && $query['to'] >= '2026-11-16' ? value($sites) : [];
        $reported = $query['campaigns'] === 'all' ? $reported : array_intersect_key($reported, array_flip(explode(',', $query['campaigns'])));
        $rows = [];

        foreach ($reported as $campaign => $figures) {
            $rows[$campaign] = str_contains($request->url(), '/stats/sites/')
                ? collect($figures)->map(fn (array $of, int $site): array => adniumRow($campaign, $site, $of, in_array($site, $excluded[$campaign] ?? [], true)))->all()
                : ['2026-11-16' => ['created' => '2026-11-16', 'campaign_id' => (string) $campaign, 'impressions' => '1', 'clicks' => '0', 'cpmv' => '1', 'spend' => $costs[$campaign] ?? (string) array_sum(array_column($figures, 0))]];
        }

        return Http::response(['count' => count($rows), 'rows' => $rows]);
    }]);
}

/** @return list<string> the changes sent, in their order: the campaign, the site and what was done with it */
function sentToAdnium(): array
{
    return Http::recorded(fn (Request $request): bool => $request->method() !== 'GET')
        ->map(fn (array $pair): string => (string) preg_replace('#^.*/stats/|/\?.*$#', '', $pair[0]->url()))->values()->all();
}
