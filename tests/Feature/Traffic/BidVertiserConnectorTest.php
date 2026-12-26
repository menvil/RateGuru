<?php

use App\Actions\Traffic\BlockTrafficRefsAction;
use App\Actions\Traffic\ReplaceCampaignBlockListAction;
use App\Actions\Traffic\SyncTrafficNetworkAction;
use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficBlockNetworkState;
use App\Enums\TrafficConnectionStatus;
use App\Enums\TrafficConnector;
use App\Enums\TrafficConnectorFailure;
use App\Models\TrafficApiConnection;
use App\Models\TrafficBlock;
use App\Models\TrafficBlockEvent;
use App\Models\TrafficBlockListing;
use App\Models\TrafficCampaign;
use App\Models\TrafficSource;
use App\Models\TrafficSpendDay;
use App\Models\User;
use App\Services\Traffic\Connectors\BidVertiserConnector;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorSession;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * BidVertiser answers here as its API file says it does
 * (https://api.swaggerhub.com/apis/BidVertiser/Advertisers/2.5-oas3), the
 * report's CAMPAGINS spelled as there; and refuses as it does without a key,
 * with HTTP 200.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['api_key' => 'k']);
    $this->connector = new BidVertiserConnector;
    $this->admin = User::factory()->admin()->create();
    $this->calledTooOften = [];
});

afterEach(function () {
    // One call an hour about a campaign's list, a read counted with the writes.
    expect($this->calledTooOften)->toBe([]);
});

it('reads a day a turn by campaign, so that no report is asked for twice within the hour, and what the campaigns are', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::BidVertiser, 'preset_key' => 'bidvertiser', 'link_params' => config('traffic_presets.presets.bidvertiser.link_params')]);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::BidVertiser, 'credentials' => ['api_key' => 'k'], 'backfill_cursor' => null, 'day_turn' => 1]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '555', 'name' => null, 'countries' => ['US']]);
    bidVertiser([bidVertiserCampaign(), bidVertiserCampaign(['ID' => '999'])], ['11/16/2026' => [555 => [1.25, 40], 999 => [4, 90]], '11/17/2026' => [555 => [0.5, 10]]]);

    $reports = fn (): array => Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'REPORTS'))->map(fn (array $pair): array => $pair[0]->data())->values()->all();

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($reports())->toBe([['START_DATE' => '11/16/2026', 'END_DATE' => '11/16/2026']])
        ->and($connection->fresh()->next_sync_at->toDateTimeString())->toBe('2026-11-17 13:05:00');

    $this->travel(65)->minutes();
    app(SyncTrafficNetworkAction::class)->handle($connection->fresh(), CarbonImmutable::now());

    expect($reports()[1])->toBe(['START_DATE' => '11/17/2026', 'END_DATE' => '11/17/2026'])
        ->and($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->and(TrafficSpendDay::query()->orderBy('network_day')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '2026-11-16', '', '', '1.25000000', 40, null],
            [$campaign->id, '2026-11-17', '', '', '0.50000000', 10, null],
        ])
        ->and($campaign->fresh())->name->toBe('US adult popunder')->format->toBe('Popunder')->countries->toBe(['US'])->devices->toBe(['mobile'])
        ->bid_model->toBe('click')->bid_mobile->toBe('0.002000')->daily_budget->toBe('50.00');
    // Two calls a turn, one more in the first for the sources the campaign blocks, and nothing changed there.
    Http::assertSentCount(5);
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET' && ! str_ends_with($request->url(), '/0/REPORTS/'));
});

it('takes a day without campaigns for one without spend, and an answer of another shape for no report', function (array $results, bool $read) {
    Http::fake(['*/0/REPORTS/' => Http::response(['BDV_API' => ['API TYPE' => 'REPORTS', 'ACCOUNT ID' => '77', 'RESULTS' => $results]])]);
    $day = fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['555']);

    $read
        ? expect($day())->rows->toBe([])->complete->toBeTrue()
        : expect($day)->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
})->with([
    'none' => [['CAMPAGINS' => []], true],
    'spelled as elsewhere in the file' => [['CAMPAIGNS' => []], true],
    'no list of them' => [[], false],
    'a campaign without its ID' => [['CAMPAGINS' => [['COST' => ['AMOUNT' => 1, 'UNITS' => 'USD'], 'VISITS' => 1]]], false],
    'one without its cost' => [['CAMPAGINS' => [['ID' => 555, 'VISITS' => 1]]], false],
    'a cost without its unit' => [['CAMPAGINS' => [['ID' => 555, 'COST' => ['AMOUNT' => 1], 'VISITS' => 1]]], false],
]);

it('names the account, and refuses one whose balance isn’t in dollars', function () {
    Http::fake(['*/BALANCE/' => Http::sequence()
        ->push(['BDV_API' => ['API TYPE' => 'BALANCE', 'ACCOUNT ID' => '77', 'RESULTS' => ['BALANCE' => ['AMOUNT' => 100, 'UNITS' => 'USD']]]])
        ->push(['BDV_API' => ['API TYPE' => 'BALANCE', 'ACCOUNT ID' => '77', 'RESULTS' => ['BALANCE' => ['AMOUNT' => 100, 'UNITS' => 'EUR']]]])]);

    expect($this->connector->verify($this->session))->label->toBe('BidVertiser account 77')->currency->toBe('USD')
        ->and(fn () => $this->connector->verify($this->session))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::Currency));
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('api_key', 'k'));
});

it('tells a refused key from a limit reached by the words of the answer', function (int $status, array $refusal, TrafficConnectorFailure $spend, TrafficConnectorFailure $verify) {
    Http::fake(['*' => Http::response(['BDV_API' => $refusal], $status)]);

    expect(fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['555']))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($spend))
        ->and(fn () => $this->connector->verify($this->session))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($verify));
})->with([
    'no key, as it answers today' => [200, ['ERROR' => ['ACTION' => 'BALANCE', 'NOTE' => 'Missing Headers', 'ADVICE' => '', 'ID' => 1]], TrafficConnectorFailure::Auth, TrafficConnectorFailure::Auth],
    'a limit' => [200, ['ERROR' => ['NOTE' => 'Reports are limited to 1 type of report per 1 hour per campaign', 'ID' => 9]], TrafficConnectorFailure::RateLimited, TrafficConnectorFailure::RateLimited],
    'a limit, refused as the file says' => [403, ['ID' => 9, 'NOTE' => 'Token calls exceeded'], TrafficConnectorFailure::RateLimited, TrafficConnectorFailure::RateLimited],
    'words it doesn’t know' => [200, ['ERROR' => ['NOTE' => 'Access denied', 'ID' => 3]], TrafficConnectorFailure::Rejected, TrafficConnectorFailure::Auth],
]);

it('reads a budget of nought, which is no limit, and nothing it has no word for', function () {
    bidVertiser([bidVertiserCampaign(['AD' => ['MEDIA' => 'TABLET', 'SOURCE' => 'PORN', 'TYPE' => 'VIDEO'], 'DAILY BUDGET' => ['AMOUNT' => 0, 'UNITS' => 'USD']])]);

    expect($this->connector->campaigns($this->session, ['555', '404']))->toHaveCount(1)
        ->{0}->dailyBudget->toBe('0.00')->{0}->devices->toBeNull()->{0}->format->toBeNull();
});

it('reads a campaign’s list and writes it with the change in it at the campaign’s next turn, an hour later, what its panel blocks kept', function () {
    [$source, $us, $eu] = bidVertiserSource(['555', '556']);
    $lists = ['555' => ['panel1'], '556' => []];
    bidVertiserLists($lists);
    // Read at a turn of its own: the second campaign's hour is over sooner.
    $eu->forceFill(['block_list_seen' => [], 'block_list_seen_at' => now()->subMinutes(41), 'block_list_called_at' => now()->subMinutes(41)])->save();
    app(BlockTrafficRefsAction::class)->block($this->admin, $source, TrafficBlockLevel::Site, ['abc1', 'made up, by a click'], null, true);
    $blocks = fn (): array => TrafficBlock::query()->orderBy('id')->get()->mapWithKeys(fn (TrafficBlock $block): array => [$block->ref => $block->network_state])->all();
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    // What the panel blocks is known here from the read; nothing is written yet, and the blocks wait.
    expect($lists)->toBe(['555' => ['panel1'], '556' => []])
        ->and($blocks())->toBe(['abc1' => TrafficBlockNetworkState::Pending, 'made up, by a click' => TrafficBlockNetworkState::Pending, 'panel1' => TrafficBlockNetworkState::Applied])
        ->and(TrafficBlockEvent::query()->where('kind', 'applied')->exists())->toBeFalse();

    $this->travel(21)->minutes();
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    // The second campaign's turn: the first's is still to come, so the block isn't through.
    expect($lists)->toBe(['555' => ['panel1'], '556' => ['abc1']])
        ->and($blocks()['abc1'])->toBe(TrafficBlockNetworkState::Pending)
        ->and(TrafficBlockEvent::query()->where('kind', 'applied')->sole())->partial->toBeTrue()->note->toBe('0 of 1 campaigns · 1 blocked, 1 not blocked · other campaigns’ turns are still to come');

    // One more in the meantime goes along; the second campaign has to be called again for it.
    app(BlockTrafficRefsAction::class)->block($this->admin, $source, TrafficBlockLevel::Site, ['abc2'], null, true);
    $this->travel(40)->minutes();
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect($lists)->toBe(['555' => ['panel1', 'abc1', 'abc2'], '556' => ['abc1']])
        ->and($blocks())->toBe(['abc1' => TrafficBlockNetworkState::Applied, 'made up, by a click' => TrafficBlockNetworkState::Failed, 'panel1' => TrafficBlockNetworkState::Applied, 'abc2' => TrafficBlockNetworkState::Pending]);

    $this->travel(21)->minutes();
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect($lists['556'])->toBe(['abc1', 'abc2'])->and($blocks()['abc2'])->toBe(TrafficBlockNetworkState::Applied)
        ->and(TrafficBlock::query()->where('ref', 'abc2')->sole()->listings()->pluck('listed', 'campaign_id')->all())->toBe([$us->id => true, $eu->id => true]);
});

it('lets a source back in at the campaign’s next turn, and one that was never sent at once', function () {
    [$source, $campaign] = bidVertiserSource(['555']);
    $campaign->forceFill(['block_list_seen' => ['panel1', 'abc1'], 'block_list_seen_at' => now()->subMinutes(30), 'block_list_called_at' => now()->subMinutes(30)])->save();
    $lists = ['555' => ['panel1', 'abc1']];
    bidVertiserLists($lists);
    $sent = TrafficBlock::factory()->create(['source_id' => $source->id, 'level' => TrafficBlockLevel::Site, 'ref' => 'abc1', 'method' => 'api', 'network_state' => TrafficBlockNetworkState::Applied]);
    TrafficBlockListing::factory()->create(['block_id' => $sent->id, 'campaign_id' => $campaign->id, 'listed' => true]);
    $blocking = app(BlockTrafficRefsAction::class);
    $blocking->block($this->admin, $source, TrafficBlockLevel::Site, ['abc2'], null, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();
    $unsent = TrafficBlock::query()->where('ref', 'abc2')->sole();
    $blocking->unblock($this->admin, $sent);
    $blocking->unblock($this->admin, $unsent);
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect($unsent->fresh())->toBeNull()->and($sent->fresh()->network_state)->toBe(TrafficBlockNetworkState::Removing);
    Http::assertNothingSent();

    $this->travel(31)->minutes();
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect($lists)->toBe(['555' => ['panel1']])->and($sent->fresh())->toBeNull();
    Http::assertSentCount(1);
});

it('keeps a block waiting when the network says it was asked too often, or is down, and drops none for it', function (int $status, array $refusal) {
    [$source, $campaign] = bidVertiserSource(['555']);
    $campaign->forceFill(['block_list_seen' => ['panel1'], 'block_list_seen_at' => now()->subMinutes(70), 'block_list_called_at' => now()->subMinutes(70)])->save();
    $lists = ['555' => ['panel1']];
    $refuse = true;
    bidVertiserLists($lists, function () use (&$refuse, $status, $refusal) {
        return $refuse ? Http::response($refusal, $status) : null;
    });
    app(BlockTrafficRefsAction::class)->block($this->admin, $source, TrafficBlockLevel::Site, ['abc1'], null, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();
    $block = TrafficBlock::query()->where('ref', 'abc1')->sole();

    expect($block->network_state)->toBe(TrafficBlockNetworkState::Pending)->and($block->listings()->sole()->mayBeListed())->toBeTrue();

    // Not asked again until the campaign's hour is over.
    $refuse = false;
    $this->travel(30)->minutes();
    $this->artisan('traffic:sync-networks')->assertSuccessful();
    Http::assertSentCount(1);

    // The list was seen too long ago by then: read again first.
    foreach ([31, 61] as $minutes) {
        $this->travel($minutes)->minutes();
        $this->artisan('traffic:sync-networks')->assertSuccessful();
    }

    expect($lists)->toBe(['555' => ['panel1', 'abc1']])->and($block->fresh()->network_state)->toBe(TrafficBlockNetworkState::Applied);
})->with([
    'the limit' => [200, ['BDV_API' => ['ERROR' => ['NOTE' => 'Targeting calls are limited to 1 call per hour per campaign', 'ID' => 9]]]],
    'the limit, said of the campaign' => [200, ['BDV_API' => ['RESULTS' => ['CAMPAIGNS' => ['ID' => '555', 'ERROR' => ['NOTE' => '1 call per hour', 'ID' => 9]]]]]],
    'down' => [503, []],
]);

it('takes a source off a list it went on, though the answer failed or what came of it was never written down, before its block goes', function (bool $answerFails) {
    [$source, $campaign] = bidVertiserSource(['555']);
    $campaign->forceFill(['block_list_seen' => ['panel1'], 'block_list_seen_at' => now()->subMinutes(61), 'block_list_called_at' => now()->subMinutes(61)])->save();
    $lists = ['555' => ['panel1']];
    $fails = true;
    bidVertiserLists($lists, answering: function () use (&$fails, $answerFails) {
        return $fails && $answerFails ? Http::response('', 504) : null;
    });
    TrafficBlockEvent::creating(function (TrafficBlockEvent $event) use (&$fails, $answerFails): void {
        if ($fails && ! $answerFails && $event->kind === 'applied') {
            throw new RuntimeException('The log is unavailable.');
        }
    });
    $blocking = app(BlockTrafficRefsAction::class);
    $blocking->block($this->admin, $source, TrafficBlockLevel::Site, ['abc1'], null, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();
    $fails = false;
    $block = TrafficBlock::query()->where('ref', 'abc1')->sole();

    expect($lists)->toBe(['555' => ['panel1', 'abc1']])->and($block->network_state)->toBe(TrafficBlockNetworkState::Pending);

    $blocking->unblock($this->admin, $block);

    // Read again first, where no answer said what the list became.
    foreach (range(1, 3) as $hour) {
        $this->artisan('traffic:sync-networks')->assertSuccessful();
        expect($block->fresh() === null)->toBe(! in_array('abc1', $lists['555'], true));
        $this->travel(61)->minutes();
    }

    expect($lists)->toBe(['555' => ['panel1']])->and($block->fresh())->toBeNull();
})->with(['the answer failed' => true, 'its outcome wasn’t written down' => false]);

it('keeps a block on its way to a campaign that came since, though it may be there already, and takes it off there when it is unblocked', function () {
    [$source, $first, $new] = bidVertiserSource(['555', '556']);

    foreach ([[$first, ['abc1']], [$new, []]] as [$campaign, $seen]) {
        $campaign->forceFill(['block_list_seen' => $seen, 'block_list_seen_at' => now()->subMinutes(61), 'block_list_called_at' => now()->subMinutes(61)])->save();
    }

    $block = TrafficBlock::factory()->create(['source_id' => $source->id, 'level' => TrafficBlockLevel::Site, 'ref' => 'abc1', 'method' => 'api', 'network_state' => TrafficBlockNetworkState::Pending, 'request_version' => 1]);
    TrafficBlockListing::factory()->create(['block_id' => $block->id, 'campaign_id' => $first->id, 'listed' => true]);
    TrafficBlockListing::factory()->create(['block_id' => $block->id, 'campaign_id' => $new->id, 'listed' => false, 'error' => TrafficBlockListing::PENDING]);
    $lists = ['555' => ['abc1'], '556' => []];
    $fails = true;
    bidVertiserLists($lists, answering: function () use (&$fails) {
        return $fails ? Http::response('', 504) : null;
    });
    $this->artisan('traffic:sync-networks')->assertSuccessful();
    $fails = false;

    expect($lists)->toBe(['555' => ['abc1'], '556' => ['abc1']])
        ->and($block->listings()->where('campaign_id', $new->id)->sole())->listed->toBeFalse()->error->toBe(TrafficBlockListing::PENDING)->mayBeListed()->toBeTrue();

    app(BlockTrafficRefsAction::class)->unblock($this->admin, $block->fresh());

    foreach (range(1, 4) as $hour) {
        $this->artisan('traffic:sync-networks')->assertSuccessful();
        expect($block->fresh() === null)->toBe($lists === ['555' => [], '556' => []]);
        $this->travel(61)->minutes();
    }

    expect($block->fresh())->toBeNull();
});

it('counts as called only the campaigns the network was called about before it had enough', function () {
    $campaigns = bidVertiserSource(['555', '556', '557']);
    $source = array_shift($campaigns);
    $lists = array_fill_keys(['555', '556', '557'], []);
    $answers = 0;
    bidVertiserLists($lists, function () use (&$answers) {
        return ++$answers === 2 ? Http::response(['BDV_API' => ['ERROR' => ['NOTE' => 'Token calls exceeded', 'ID' => 9]]]) : null;
    });
    app(SyncTrafficNetworkAction::class)->handle($source->apiConnection()->sole(), CarbonImmutable::now());

    expect(array_map(fn (TrafficCampaign $campaign): array => [$campaign->fresh()->block_list_called_at !== null, $campaign->fresh()->block_list_seen], $campaigns))->toBe([[true, []], [true, null], [false, null]]);
});

it('reads no list while another run changes one, and reads them at the next turn', function () {
    [$source, $campaign] = bidVertiserSource(['555']);
    $connection = $source->apiConnection()->sole();
    $lists = ['555' => ['panel1']];
    bidVertiserLists($lists);
    $another = ReplaceCampaignBlockListAction::lock($connection);
    $another->get();
    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->last_error->toBeNull()->last_synced_at->not->toBeNull()->block_lists_read_at->toBeNull()
        ->and($campaign->fresh())->block_list_seen->toBeNull()->block_list_called_at->toBeNull();

    $another->release();
    app(SyncTrafficNetworkAction::class)->handle($connection->fresh(), CarbonImmutable::now());

    expect($connection->fresh()->block_lists_read_at)->not->toBeNull()->and($campaign->fresh()->block_list_seen)->toBe(['panel1']);
});

it('never writes over a list it didn’t understand, nor one of a campaign the network doesn’t know', function (mixed $sources, TrafficConnectorFailure $failure) {
    [$source] = bidVertiserSource(['555']);
    Http::fake(['*' => Http::response(['BDV_API' => ['ACCOUNT ID' => '77', 'RESULTS' => ['CAMPAIGNS' => $sources]]])]);
    app(BlockTrafficRefsAction::class)->block($this->admin, $source, TrafficBlockLevel::Site, ['abc1'], null, true);

    foreach (range(1, 3) as $hour) {
        $this->artisan('traffic:sync-networks')->assertSuccessful();
        $this->travel(61)->minutes();
    }

    expect(TrafficBlock::query()->sole())->network_state->toBe(TrafficBlockNetworkState::Failed)->network_error->toBe($failure->value);
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
})->with([
    'separated by lines' => [[['ID' => 555, 'BLACKLIST' => [['SOURCES' => "panel1\npanel2"]]]], TrafficConnectorFailure::UnexpectedResponse],
    'separated by semicolons' => [[['ID' => 555, 'BLACKLIST' => [['SOURCES' => 'panel1;panel2']]]], TrafficConnectorFailure::UnexpectedResponse],
    'without its sources' => [[['ID' => 555, 'BLACKLIST' => [['LIST' => 'panel1']]]], TrafficConnectorFailure::UnexpectedResponse],
    'of another campaign' => [[['ID' => 556, 'BLACKLIST' => []]], TrafficConnectorFailure::UnexpectedResponse],
    'no such campaign' => [[], TrafficConnectorFailure::Rejected],
    'an error in its place' => [[['ID' => 555, 'ERROR' => ['ID' => 4, 'NOTE' => 'Not found']]], TrafficConnectorFailure::Rejected],
]);

it('says in the log what the network left out of a list it was sent whole', function () {
    [$source, $campaign] = bidVertiserSource(['555']);
    $campaign->forceFill(['block_list_seen' => ['panel1', 'panel2'], 'block_list_seen_at' => now()->subMinutes(70), 'block_list_called_at' => now()->subMinutes(70)])->save();
    Http::fake(['*' => Http::response(['BDV_API' => ['ACCOUNT ID' => '77', 'RESULTS' => ['CAMPAIGNS' => ['ID' => '555', 'BLACKLIST' => ['SOURCES' => ['panel1', 'abc1']]]]]])]);
    app(BlockTrafficRefsAction::class)->block($this->admin, $source, TrafficBlockLevel::Site, ['abc1'], null, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect(TrafficBlock::query()->sole()->network_state)->toBe(TrafficBlockNetworkState::Applied)
        ->and(TrafficBlockEvent::query()->where('kind', 'applied')->sole())->ok->toBeFalse()->note->toBe('1 of 1 campaigns · no longer on a list they were sent with again: panel2');
});

it('reads every six hours the lists it wasn’t called about within the hour, and sends a campaign that came since what it lacks', function () {
    [$source, $campaign] = bidVertiserSource(['555']);
    $connection = $source->apiConnection()->sole();
    $campaign->forceFill(['block_list_seen' => ['abc1'], 'block_list_seen_at' => now()->subMinutes(10), 'block_list_called_at' => now()->subMinutes(10)])->save();
    $new = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '556']);
    $block = TrafficBlock::factory()->create(['source_id' => $source->id, 'level' => TrafficBlockLevel::Site, 'ref' => 'abc1', 'method' => 'api', 'network_state' => TrafficBlockNetworkState::Applied]);
    TrafficBlockListing::factory()->create(['block_id' => $block->id, 'campaign_id' => $campaign->id, 'listed' => true]);
    $lists = ['555' => ['abc1'], '556' => ['panel1']];
    bidVertiserLists($lists);
    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->last_error->toBeNull()->block_lists_error->toBeNull()
        ->and($new->fresh()->block_list_seen)->toBe(['panel1'])
        ->and($campaign->fresh()->block_list_called_at->toDateTimeString())->toBe('2026-11-17 11:50:00')
        ->and($block->fresh()->network_state)->toBe(TrafficBlockNetworkState::Pending);

    $this->travel(61)->minutes();
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    // To the new campaign alone.
    expect($lists)->toBe(['555' => ['abc1'], '556' => ['panel1', 'abc1']])->and($block->fresh()->network_state)->toBe(TrafficBlockNetworkState::Applied);
    Http::assertSentCount(4);
});

/**
 * A source bought from BidVertiser, its API connected, and its campaigns.
 *
 * @param  list<string>  $campaigns
 * @return list<TrafficSource|TrafficCampaign>
 */
function bidVertiserSource(array $campaigns): array
{
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::BidVertiser, 'preset_key' => 'bidvertiser', 'block_level' => TrafficBlockLevel::Site, 'link_params' => config('traffic_presets.presets.bidvertiser.link_params')]);
    TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::BidVertiser, 'credentials' => ['api_key' => 'k'], 'next_sync_at' => now()->addDays(2), 'backfill_cursor' => null]);

    return [$source, ...array_map(fn (string $id): TrafficCampaign => TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => $id]), $campaigns)];
}

/**
 * BidVertiser with the sources each campaign blocks. It takes one call an
 * hour about a campaign's, a read or a write alike, and a test that makes two
 * fails; a write is answered with the list as it then is.
 *
 * @param  array<string, list<string>>  $lists
 * @param  (Closure(): mixed)|null  $refusing  its answer in place of its own, nothing done
 * @param  (Closure(): mixed)|null  $answering  its answer in place of its own to a write that is done all the same
 */
function bidVertiserLists(array &$lists, ?Closure $refusing = null, ?Closure $answering = null): void
{
    $called = [];

    Http::fake(['my.bidvertiser.com/bdv/bidvertiser/api/adv/*' => function (Request $request) use (&$lists, &$called, $refusing, $answering) {
        if (preg_match('#/(\d+)/TARGETING/BLACKLIST/$#', $request->url(), $match) !== 1) {
            return Http::response(['BDV_API' => ['ACCOUNT ID' => '77', 'RESULTS' => ['CAMPAIGNS' => []]]]);
        }

        $id = $match[1];

        if (isset($called[$id]) && $called[$id]->diffInMinutes(now()) < 60) {
            test()->calledTooOften[] = $id.' at '.now()->toDateTimeString();
        }

        $called[$id] = now()->toImmutable();

        if ($refusing !== null && ($refusal = $refusing()) !== null) {
            return $refusal;
        }

        if ($request->method() === 'GET') {
            return Http::response(['BDV_API' => ['ACCOUNT ID' => '77', 'RESULTS' => ['CAMPAIGNS' => [['ID' => (int) $id, 'BLACKLIST' => [['SOURCES' => implode(',', $lists[$id])]]]]]]]);
        }

        $lists[$id] = array_values(array_filter(explode(',', $request->data()['SOURCES'])));

        return ($answering === null ? null : $answering()) ?? Http::response(['BDV_API' => ['ACCOUNT ID' => '77', 'ACTION' => 'UPDATE', 'RESULTS' => ['CAMPAIGNS' => ['ID' => $id, 'BLACKLIST' => ['SOURCES' => $lists[$id]]]]]]);
    }]);
}

/** A campaign of `GET /CAMPAIGNS/`, as the file lists its fields. */
function bidVertiserCampaign(array $says = []): array
{
    return [
        'ID' => '555', 'NAME' => 'US adult popunder', 'AD' => ['MEDIA' => 'MOBILE', 'SOURCE' => 'PORN', 'TYPE' => 'POP-UNDER'],
        'STATUS' => [['DAY_PARTING' => false, 'ID' => 1, 'NOTE' => 'RUNNING']], 'EDITORIAL_REVIEW' => ['RESULT' => 'APPROVED'], 'URL' => 'https://rateguru.test/',
        'BID' => ['AMOUNT' => 0.002, 'UNITS' => 'USD'], 'DAILY BUDGET' => ['AMOUNT' => 50, 'UNITS' => 'USD'], ...$says,
    ];
}

/**
 * BidVertiser for the key "k": its campaigns, and what each cost and how many
 * visits it sent, by day.
 *
 * @param  list<array<string, mixed>>  $campaigns
 * @param  array<string, array<int, array{0: float|int, 1: int}>>  $spent
 */
function bidVertiser(array $campaigns, array $spent = []): void
{
    Http::fake(['my.bidvertiser.com/bdv/bidvertiser/api/adv/*' => function (Request $request) use ($campaigns, $spent) {
        $found = $spent[$request->data()['START_DATE'] ?? ''] ?? [];

        return Http::response(['BDV_API' => match (true) {
            ! $request->hasHeader('api_key', 'k') => ['ERROR' => ['ACTION' => 'CAMPAIGNS', 'NOTE' => 'Missing Headers', 'ADVICE' => '', 'ID' => 1]],
            str_ends_with($request->url(), '/CAMPAIGNS/') => ['API TYPE' => 'CAMPAIGNS', 'ACCOUNT ID' => '77', 'ACTION' => 'LIST', 'RESULTS' => ['CAMPAIGNS' => $campaigns]],
            default => ['API TYPE' => 'REPORTS', 'ACCOUNT ID' => '77', 'RESULTS' => ['CAMPAGINS' => array_map(fn (int $id): array => [
                'ID' => $id, 'NAME' => 'US adult popunder', 'COST' => ['AMOUNT' => $found[$id][0], 'UNITS' => 'USD'], 'VISITS' => $found[$id][1], 'REQUESTS' => 9000, 'CTR' => ['AMOUNT' => 0.4, 'UNITS' => '%'],
            ], array_keys($found))]],
        }]);
    }]);
}
