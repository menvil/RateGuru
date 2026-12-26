<?php

use App\Actions\Traffic\ApplyTrafficBlocksAction;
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
use App\Models\TrafficBlockEvent;
use App\Models\TrafficCampaign;
use App\Models\TrafficSource;
use App\Models\TrafficSpendDay;
use App\Models\User;
use App\Services\Traffic\Connectors\ClickAdillaConnector;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorSession;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * ClickAdilla answers here as its API file shows it (OpenAPI 2.7.1, read in
 * its panel on 26 December 2026): everything under `data`, statistics by one
 * thing at a time, campaigns fifteen a page with `meta`. Onclicka is taken to
 * answer the same at an address of its own.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['api_token' => 't']);
    $this->connector = new ClickAdillaConnector('https://core.clickadilla.com/api/v1');
    $this->admin = User::factory()->admin()->create();
});

afterEach(function () {
    // Nothing is ever changed there but the spots a campaign is denied, and it is never left to buy them alone.
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET'
        && ! str_ends_with($request->url(), '/spots/collection') && preg_match('#/campaigns/\d+/targets/spot\?accept=0(&|$)#', $request->url()) !== 1);
});

it('reads a turn of either network at its own address: each day’s campaigns, by site those that cost something, and what they are', function (TrafficConnector $network, string $host) {
    $source = TrafficSource::factory()->create(['connector' => $network, 'preset_key' => $network->value, 'link_params' => config("traffic_presets.presets.{$network->value}.link_params")]);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => $network, 'credentials' => ['api_token' => 't'], 'backfill_cursor' => null]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '50', 'name' => null, 'countries' => ['US']]);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => 'a click made up']);
    // Campaign 7 is of the same account, sent elsewhere.
    clickAdilla([clickAdillaCampaign()], ['2026-11-16' => [50 => ['cats.example.com' => 1.25, '' => 0.5], 7 => ['dogs.example.com' => 4]]], $host);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 12:15:00')
        ->and(TrafficSpendDay::query()->orderByDesc('amount')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '2026-11-16', 'cats.example.com', '', '1.25000000', 30, 60],
            // Traffic of no known site still cost the campaign its money.
            [$campaign->id, '2026-11-16', '', '', '0.50000000', 30, 60],
        ])
        ->and($campaign->fresh())->name->toBe('EU popunder')->format->toBe('Popunder')->countries->toBe(['US'])
        ->bid_model->toBe('cpm')->bid_mobile->toBe('3.700000')->bid_desktop->toBe('3.700000')->daily_budget->toBe('25.00');

    // Two days' campaigns, one campaign's sites, one page of campaigns.
    Http::assertSentCount(4);
})->with([
    [TrafficConnector::ClickAdilla, 'core.clickadilla.com'],
    [TrafficConnector::Onclicka, 'core.onclicka.com'],
]);

it('names the account a token opens, and says one it won’t take is refused', function () {
    clickAdilla([]);

    expect($this->connector->verify($this->session))->label->toBe('ads@example.com')->currency->toBe('USD')
        ->and(fn () => $this->connector->verify(new ConnectorSession(['api_token' => 'another'])))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::Auth));
});

it('takes a day without rows for one without spend, and a day for whole only once its sites add up to it', function () {
    clickAdilla([], ['2026-11-16' => [50 => ['cats.example.com' => 1.25]]], costOf: [50 => 2]);

    expect($this->connector->spendForDay($this->session, '2026-11-15', ['50']))->rows->toBe([])->complete->toBeTrue()
        ->and($this->connector->spendForDay($this->session, '2026-11-16', ['50']))->complete->toBeFalse()
        ->rows->toHaveCount(2)->rows->{1}->toMatchArray(['site' => '', 'amount' => '0.75000000']);
});

it('reads nothing from an answer that isn’t the one documented', function (array $byCampaign, array $bySite) {
    Http::fake(['*group=campaign*' => Http::response($byCampaign), '*group=site*' => Http::response($bySite)]);

    expect(fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['50']))
        ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
})->with([
    'no rows' => [['message' => 'Come back later'], []],
    'the days, by which it groups when it knows no other' => [['data' => [['date' => '2026-11-16', 'cost' => 2]]], []],
    'a campaign without its cost' => [['data' => [['campaign_id' => 50]]], []],
    'sites that name none' => [['data' => [['campaign_id' => 50, 'cost' => 2]]], ['data' => [['cost' => 2, 'clicks' => 1, 'impressions' => 2]]]],
    'a site without its cost' => [['data' => [['campaign_id' => 50, 'cost' => 2]]], ['data' => [['site' => 'cats.example.com', 'clicks' => 1, 'impressions' => 2]]]],
]);

it('looks for the campaigns page by page until it has them, and leaves out those the account doesn’t have', function () {
    clickAdilla(array_map(fn (int $id): array => clickAdillaCampaign(['id' => $id]), range(1, 40)));
    $pages = fn (): int => Http::recorded()->count();

    expect(array_column($this->connector->campaigns($this->session, ['3', '20', 'a click made up']), 'id'))->toBe(['3', '20'])
        ->and($pages())->toBe(2)
        ->and(array_column($this->connector->campaigns($this->session, ['40', '404']), 'id'))->toBe(['40'])
        ->and($pages())->toBe(5)
        ->and($this->connector->campaigns($this->session, ['a click made up']))->toBe([])
        ->and($pages())->toBe(5);
});

it('reads of a campaign what it says of itself', function (array $says, array $expected) {
    clickAdilla([clickAdillaCampaign($says)]);
    $campaign = $this->connector->campaigns($this->session, ['50'])[0];

    expect([$campaign->format, $campaign->bidModel, $campaign->bidMobile, $campaign->dailyBudget])->toBe($expected);
})->with([
    'a click’s price, no limit' => [['ad_format' => 'web-push', 'pricing_model' => 'cpc', 'price' => 0.02, 'daily_money_limit' => null], ['Push', 'click', '0.020000', '0.00']],
    'a price for an action, a format of another name' => [['ad_format' => 'hologram', 'pricing_model' => 'cpa', 'price' => 5], [null, null, null, '25.00']],
    'no price of its own' => [['price' => null], ['Popunder', null, null, '25.00']],
]);

it('says the campaigns can’t be read, and no more, where the token is good for the statistics alone', function (mixed $answer, int $status, TrafficConnectorFailure $failure) {
    Http::fake(['*' => Http::response($answer, $status)]);

    expect(fn () => $this->connector->campaigns($this->session, ['50']))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
})->with([
    'closed to it' => [['message' => 'Forbidden'], 403, TrafficConnectorFailure::Rejected],
    'pages not counted' => [['data' => []], 200, TrafficConnectorFailure::UnexpectedResponse],
    'pages without end' => [['data' => [], 'meta' => ['current_page' => 1, 'last_page' => 4000]], 200, TrafficConnectorFailure::UnexpectedResponse],
]);

it('replaces a campaign’s list of spots only once an administrator lets it, by all that is blocked here, what was marked by hand among it', function () {
    [$source, $connection] = clickAdillaSource(['50', '51']);
    $lists = ['50' => ['accept' => 1, 'spots' => [9]], '51' => ['accept' => 0, 'spots' => [9]]];
    clickAdillaSpots($lists);
    $blocking = app(BlockTrafficRefsAction::class);
    $blocking->block($this->admin, $source, TrafficBlockLevel::Zone, ['12345'], null, false);
    $states = fn (): array => TrafficBlock::query()->orderBy('id')->get()->mapWithKeys(fn (TrafficBlock $block): array => [$block->ref => [$block->method, $block->network_state]])->all();

    expect($blocking->canBlockViaApi($source, TrafficBlockLevel::Zone))->toBeFalse()
        ->and(fn () => $blocking->block($this->admin, $source, TrafficBlockLevel::Zone, ['23456'], null, true))->toThrow(CannotManageTrafficException::class);
    $this->artisan('traffic:sync-networks')->assertSuccessful();
    Http::assertNothingSent();

    app(ConnectTrafficApiAction::class)->mayReplaceBlockLists($this->admin, $source, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();
    // Let to, it still writes nothing until there is something to block.
    Http::assertNothingSent();
    expect($blocking->canBlockViaApi($source, TrafficBlockLevel::Zone))->toBeTrue()
        ->and($blocking->canBlockViaApi($source, TrafficBlockLevel::Site))->toBeFalse();

    $blocking->block($this->admin, $source, TrafficBlockLevel::Zone, ['23456'], null, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    // The network's own numbers of the spots, ten times those it shows.
    expect($lists)->toBe(['50' => ['accept' => 0, 'spots' => [123450, 234560]], '51' => ['accept' => 0, 'spots' => [123450, 234560]]])
        ->and($states())->toBe(['12345' => [TrafficBlockMethod::Api, TrafficBlockNetworkState::Applied], '23456' => [TrafficBlockMethod::Api, TrafficBlockNetworkState::Applied]])
        ->and(TrafficBlockEvent::query()->where('kind', 'applied')->sole())->ok->toBeTrue()->http_status->toBe(204)->note->toBe('2 of 2 campaigns');

    $blocking->block($this->admin, $source, TrafficBlockLevel::Zone, ['34567'], null, true);
    $blocking->unblock($this->admin, TrafficBlock::query()->where('ref', '12345')->sole());
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect($lists['50']['spots'])->toBe([234560, 345670])->and(array_keys($states()))->toBe([23456, 34567]);

    foreach (TrafficBlock::query()->get() as $block) {
        $blocking->unblock($this->admin, $block);
    }

    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect($lists)->toBe(['50' => ['accept' => 0, 'spots' => []], '51' => ['accept' => 0, 'spots' => []]])->and(TrafficBlock::query()->count())->toBe(0);
});

it('stops replacing lists once the word is taken back or the API disconnected, and asks for it again once connected again', function () {
    [$source] = clickAdillaSource(['50'], mayReplace: true);
    $lists = ['50' => ['accept' => 0, 'spots' => [9]]];
    clickAdillaSpots($lists);
    $connecting = app(ConnectTrafficApiAction::class);
    app(BlockTrafficRefsAction::class)->block($this->admin, $source, TrafficBlockLevel::Zone, ['12345'], null, true);
    $connecting->mayReplaceBlockLists($this->admin, $source, false);
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect($lists['50']['spots'])->toBe([9])->and(TrafficBlock::query()->sole()->network_state)->toBe(TrafficBlockNetworkState::Pending);

    $connecting->mayReplaceBlockLists($this->admin, $source, true);
    $connecting->disconnect($this->admin, $source);

    expect(fn () => $connecting->mayReplaceBlockLists($this->admin, $source, true))->toThrow(CannotManageTrafficException::class);

    $connecting->connect($this->admin, $source, ['api_token' => 't']);

    expect($source->apiConnection()->sole()->may_replace_block_lists)->toBeFalse()
        ->and(app(BlockTrafficRefsAction::class)->canBlockViaApi($source, TrafficBlockLevel::Zone))->toBeFalse();
});

it('keeps the word for the account it was given for: a new key of the same one keeps it, another account’s doesn’t', function () {
    [$source] = clickAdillaSource(['50'], mayReplace: true);
    $source->apiConnection()->update(['account_label' => 'ads@example.com']);
    $email = 'ads@example.com';
    Http::fake(['*/profile' => function () use (&$email) {
        return Http::response(['data' => ['email' => $email]]);
    }]);
    $connect = fn (): bool => app(ConnectTrafficApiAction::class)->connect($this->admin, $source, ['api_token' => 't2'])->fresh()->may_replace_block_lists;

    expect($connect())->toBeTrue();

    $email = 'other@example.com';

    expect($connect())->toBeFalse();

    $email = 'ads@example.com';

    // Back to the first, it has to be given again.
    expect($connect())->toBeFalse();
});

it('replaces no further list once the word is taken back, even while a campaign is being called', function () {
    [$source] = clickAdillaSource(['50', '51'], mayReplace: true);
    $lists = ['50' => ['accept' => 0, 'spots' => []], '51' => ['accept' => 0, 'spots' => [9]]];
    $taken = false;
    clickAdillaSpots($lists, during: function (string $campaign) use ($source, &$taken): void {
        if (! $taken) {
            $taken = true;
            app(ConnectTrafficApiAction::class)->mayReplaceBlockLists($this->admin, $source, false);
        }
    });
    app(BlockTrafficRefsAction::class)->block($this->admin, $source, TrafficBlockLevel::Zone, ['11'], null, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect(array_column($lists, 'spots'))->toBe([[110], [9]])
        ->and(TrafficBlock::query()->sole()->network_state)->toBe(TrafficBlockNetworkState::Pending)
        ->and(TrafficBlockEvent::query()->where('kind', 'applied')->sole())->ok->toBeTrue()->note->toBe('1 of 1 campaigns · other campaigns’ turns are still to come');

    app(ConnectTrafficApiAction::class)->mayReplaceBlockLists($this->admin, $source, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect(array_column($lists, 'spots'))->toBe([[110], [110]])->and(TrafficBlock::query()->sole()->network_state)->toBe(TrafficBlockNetworkState::Applied);
});

it('lets one run at a time change a connection’s lists, so neither drops what the other added', function () {
    [$source, $connection] = clickAdillaSource(['50'], mayReplace: true);
    $lists = ['50' => ['accept' => 0, 'spots' => []]];
    $met = false;
    // A second run comes while the first is slow to be answered, with one more to block.
    clickAdillaSpots($lists, during: function () use ($source, $connection, &$met): void {
        if (! $met) {
            $met = true;
            app(BlockTrafficRefsAction::class)->block($this->admin, $source, TrafficBlockLevel::Zone, ['12'], null, true);
            app(ApplyTrafficBlocksAction::class)->handle($connection->fresh());
        }
    });
    app(BlockTrafficRefsAction::class)->block($this->admin, $source, TrafficBlockLevel::Zone, ['11'], null, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect($lists['50']['spots'])->toBe([110])
        ->and(TrafficBlock::query()->orderBy('id')->pluck('network_state', 'ref')->all())->toBe(['11' => TrafficBlockNetworkState::Applied, '12' => TrafficBlockNetworkState::Pending]);

    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect($lists['50']['spots'])->toBe([110, 120])->and(TrafficBlock::query()->pluck('network_state')->unique()->all())->toBe([TrafficBlockNetworkState::Applied]);
});

it('takes a spot off the lists it went on though what came of it was never written down, and touches none for one that never went', function () {
    [$source] = clickAdillaSource(['50', '51'], mayReplace: true);
    $lists = ['50' => ['accept' => 0, 'spots' => [9]], '51' => ['accept' => 0, 'spots' => [9]]];
    clickAdillaSpots($lists);
    $blocking = app(BlockTrafficRefsAction::class);
    $block = function (string $spot) use ($blocking, $source): TrafficBlock {
        $blocking->block($this->admin, $source, TrafficBlockLevel::Zone, [$spot], null, true);

        return TrafficBlock::query()->where('ref', $spot)->sole();
    };

    // Unblocked before it went: nothing to take off, and the lists the panel has stay.
    $blocking->unblock($this->admin, $block('10'));
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect(array_column($lists, 'spots'))->toBe([[9], [9]])->and(TrafficBlock::query()->count())->toBe(0);

    $fails = true;
    TrafficBlockEvent::creating(function (TrafficBlockEvent $event) use (&$fails): void {
        if ($fails && $event->kind === 'applied') {
            throw new RuntimeException('The log is unavailable.');
        }
    });
    $sent = $block('11');
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect(array_column($lists, 'spots'))->toBe([[110], [110]])->and($sent->fresh()->network_state)->toBe(TrafficBlockNetworkState::Pending);

    $fails = false;
    $blocking->unblock($this->admin, $sent);
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect(array_column($lists, 'spots'))->toBe([[], []])->and($sent->fresh())->toBeNull();
});

it('takes a spot off a list it went on though the answer failed, before its block goes', function () {
    [$source] = clickAdillaSource(['50', '51'], mayReplace: true);
    $lists = ['50' => ['accept' => 0, 'spots' => []], '51' => ['accept' => 0, 'spots' => []]];
    $slow = '51';
    $lands = true;
    clickAdillaSpots($lists, slow: $slow, lands: $lands);
    app(BlockTrafficRefsAction::class)->block($this->admin, $source, TrafficBlockLevel::Zone, ['11'], null, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();
    $block = TrafficBlock::query()->sole();

    expect(array_column($lists, 'spots'))->toBe([[110], [110]])->and($block->network_state)->toBe(TrafficBlockNetworkState::Partial);

    // Down for the unblock too, and this time in earnest: the block stays as long as the spot does.
    $lands = false;
    app(BlockTrafficRefsAction::class)->unblock($this->admin, $block);
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect(array_column($lists, 'spots'))->toBe([[], [110]])->and($block->fresh())->not->toBeNull();

    $slow = '';
    app(BlockTrafficRefsAction::class)->unblock($this->admin, $block->fresh());
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect(array_column($lists, 'spots'))->toBe([[], []])->and($block->fresh())->toBeNull();
});

it('still knows a spot may be on a list it is to be sent to again, and takes it off there', function () {
    [$source, $connection] = clickAdillaSource(['50', '51'], mayReplace: true);
    $lists = ['50' => ['accept' => 0, 'spots' => []], '51' => ['accept' => 0, 'spots' => []]];
    $slow = '51';
    $lands = true;
    clickAdillaSpots($lists, slow: $slow, lands: $lands);
    app(BlockTrafficRefsAction::class)->block($this->admin, $source, TrafficBlockLevel::Zone, ['11'], null, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();
    app(SyncTrafficNetworkAction::class)->handle($connection->fresh(), CarbonImmutable::now());
    $block = TrafficBlock::query()->sole();

    // On its way to the second campaign again, when it is unblocked.
    expect($block->network_state)->toBe(TrafficBlockNetworkState::Pending)->and($block->listings()->pluck('error')->all())->toBe([null, 'pending']);

    $slow = '';
    app(BlockTrafficRefsAction::class)->unblock($this->admin, $block);
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect(array_column($lists, 'spots'))->toBe([[], []])->and($block->fresh())->toBeNull();
});

it('asks for only so many spots a turn, takes none for unknown it didn’t ask of, and gets through them all turn by turn', function () {
    [$source, $connection] = clickAdillaSource(['50', '51'], mayReplace: true);
    $lists = ['50' => ['accept' => 0, 'spots' => []], '51' => ['accept' => 0, 'spots' => []]];
    $unknown = range(1003, 1200, 7);
    clickAdillaSpots($lists, $unknown, refusesTogether: true);
    app(BlockTrafficRefsAction::class)->block($this->admin, $source, TrafficBlockLevel::Zone, array_map('strval', range(1001, 1200)), null, true);
    $known = array_values(array_diff(range(1001, 1200), $unknown));
    $asked = fn (): int => Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/spots/collection'))->count();
    $turns = 0;

    do {
        $before = $asked();
        $this->artisan('traffic:sync-networks')->assertSuccessful();
        $rejected = TrafficBlock::query()->where('network_error', 'rejected')->pluck('ref')->map(fn (string $ref): int => (int) $ref)->all();

        expect($asked() - $before)->toBeLessThanOrEqual(40)->and(array_diff($rejected, $unknown))->toBe([]);

        app(SyncTrafficNetworkAction::class)->handle($connection->fresh(), CarbonImmutable::now());
    } while (++$turns < 20 && TrafficBlock::query()->where('network_state', TrafficBlockNetworkState::Pending)->exists());

    expect($turns)->toBeGreaterThan(1)->toBeLessThan(10)
        ->and($rejected)->toEqualCanonicalizing($unknown)
        ->and($lists['50']['spots'])->toEqualCanonicalizing(array_map(fn (int $spot): int => $spot * 10, $known))
        ->and($lists['51']['spots'])->toEqualCanonicalizing($lists['50']['spots']);
});

it('leaves out a spot the network doesn’t know, whichever way it says so, and changes no list for such spots alone', function (bool $refusesTogether) {
    [$source] = clickAdillaSource(['50'], mayReplace: true);
    $lists = ['50' => ['accept' => 0, 'spots' => [9]]];
    $unknown = [404];
    clickAdillaSpots($lists, $unknown, $refusesTogether);
    app(BlockTrafficRefsAction::class)->block($this->admin, $source, TrafficBlockLevel::Zone, ['404', 'a click made up'], null, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect($lists['50']['spots'])->toBe([9])
        ->and(TrafficBlock::query()->pluck('network_error')->all())->toBe(['rejected', 'rejected']);

    app(BlockTrafficRefsAction::class)->block($this->admin, $source, TrafficBlockLevel::Zone, ['11', '12', '404', '13'], null, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect($lists['50']['spots'])->toBe([110, 120, 130])
        ->and(TrafficBlock::query()->where('network_state', TrafficBlockNetworkState::Applied)->orderBy('id')->pluck('ref')->all())->toBe(['11', '12', '13']);
})->with(['it leaves it out' => false, 'it refuses the rest with it' => true]);

it('never takes a spot for let back in in the panel, and sends one the network was slow to take again by itself', function () {
    [$source, $connection] = clickAdillaSource(['50', '51'], mayReplace: true);
    $lists = ['50' => ['accept' => 0, 'spots' => []], '51' => ['accept' => 0, 'spots' => []]];
    $slow = '51';
    clickAdillaSpots($lists, slow: $slow);
    $block = function (string $spot) use ($source): void {
        app(BlockTrafficRefsAction::class)->block($this->admin, $source, TrafficBlockLevel::Zone, [$spot], null, true);
        $this->artisan('traffic:sync-networks')->assertSuccessful();
    };
    $block('11');

    expect(TrafficBlock::query()->sole())->network_state->toBe(TrafficBlockNetworkState::Partial)->network_error->toBe('unavailable');

    // What it was slow to take may have gone through: the next list has it.
    $slow = '';
    $block('12');

    expect($lists['51']['spots'])->toBe([110, 120]);

    // Seven hours on, the lists would be read, were there a call for it; and a campaign has come that has none of it.
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '52']);
    $lists = ['50' => ['accept' => 0, 'spots' => [9]], '51' => ['accept' => 0, 'spots' => []], '52' => ['accept' => 0, 'spots' => []]];
    $this->travel(7)->hours();
    app(SyncTrafficNetworkAction::class)->handle($connection->fresh(), CarbonImmutable::now());
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    expect(TrafficBlock::query()->orderBy('id')->pluck('network_state', 'ref')->all())->toBe(['11' => TrafficBlockNetworkState::Applied, '12' => TrafficBlockNetworkState::Applied])
        ->and($lists['51']['spots'])->toEqualCanonicalizing([110, 120])->and($lists['52']['spots'])->toEqualCanonicalizing([110, 120])
        // Nothing was missing there.
        ->and($lists['50']['spots'])->toBe([9])
        ->and($connection->fresh()->block_lists_read_at)->toBeNull();
});

it('lets no spot back in unsaid because the network no longer knows it: the change fails and the list stays', function () {
    [$source] = clickAdillaSource(['50'], mayReplace: true);
    $lists = ['50' => ['accept' => 0, 'spots' => []]];
    $unknown = [];
    clickAdillaSpots($lists, $unknown);
    $block = function (string $spot) use ($source): TrafficBlock {
        app(BlockTrafficRefsAction::class)->block($this->admin, $source, TrafficBlockLevel::Zone, [$spot], null, true);
        $this->artisan('traffic:sync-networks')->assertSuccessful();

        return TrafficBlock::query()->where('ref', $spot)->sole();
    };
    $gone = $block('11');
    $unknown = [11];

    expect($block('12'))->network_state->toBe(TrafficBlockNetworkState::Failed)->network_error->toBe('unexpected_response')
        ->and($lists['50']['spots'])->toBe([110])->and($gone->fresh()->network_state)->toBe(TrafficBlockNetworkState::Applied);

    // Unblocked, it holds the others back no longer.
    app(BlockTrafficRefsAction::class)->unblock($this->admin, $gone);
    $block('13');

    expect($lists['50']['spots'])->toBe([130])->and($gone->fresh())->toBeNull();
});

it('takes no spot for one the network doesn’t know because it couldn’t be asked', function () {
    [$source] = clickAdillaSource(['50', '51'], mayReplace: true);
    Http::fake(['*/spots/collection' => Http::response('', 503)]);
    app(BlockTrafficRefsAction::class)->block($this->admin, $source, TrafficBlockLevel::Zone, ['11'], null, true);
    $this->artisan('traffic:sync-networks')->assertSuccessful();

    // Neither campaign refused it, so it goes again.
    expect(TrafficBlock::query()->sole()->listings()->pluck('error')->all())->toBe(['unavailable', 'unavailable']);
});

it('says why a campaign didn’t take its list', function (int $status, TrafficConnectorFailure $failure) {
    Http::fake(['*/spots/collection' => Http::response(['data' => [['id' => 110, 'tds_id' => 11]]], 201), '*' => Http::response(['message' => 'No'], $status)]);

    expect(fn () => $this->connector->replaceBlockList($this->session, '50', TrafficBlockLevel::Zone, ['11']))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
})->with([
    'one the account doesn’t have' => [404, TrafficConnectorFailure::Rejected],
    'a token that may only read' => [403, TrafficConnectorFailure::Auth],
    'a list longer than an address can be' => [414, TrafficConnectorFailure::LimitReached],
]);

/** A campaign of `GET /campaigns`, as the file shows one. */
function clickAdillaCampaign(array $says = []): array
{
    return [
        'id' => 50, 'name' => 'EU popunder', 'status' => 'active', 'ad_format' => 'popunder', 'ad_format_id' => 2, 'ad_type_id' => 1, 'active_from' => '2026-10-01T00:00:00+00:00', 'active_to' => null,
        'price' => 3.7, 'pricing_model' => 'cpm', 'limit_type' => 'money', 'daily_click_limit' => null, 'daily_impression_limit' => null, 'daily_money_limit' => 25,
        'created_at' => '2026-09-13T13:28:13+00:00', 'updated_at' => '2026-09-25T09:58:31+00:00', 'deleted_at' => null, ...$says,
    ];
}

/**
 * The network for the token "t": its campaigns, and what each spent on every
 * site, by day.
 *
 * @param  list<array<string, mixed>>  $campaigns
 * @param  array<string, array<int, array<string, float|int>>>  $spent  by day, campaign and site
 * @param  array<int, float|int>  $costOf  what a campaign cost, where its sites don't add up to it
 */
function clickAdilla(array $campaigns, array $spent = [], string $host = 'core.clickadilla.com', array $costOf = []): void
{
    Http::fake(["{$host}/api/v1/*" => function (Request $request) use ($campaigns, $spent, $costOf) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $asked);
        $day = ($asked['start_date'] ?? '') === ($asked['end_date'] ?? '') ? $spent[$asked['start_date'] ?? ''] ?? [] : [];
        $figures = fn (float|int $cost): array => ['impressions' => 60, 'clicks' => 30, 'cost' => $cost, 'ctr' => 50];

        return match (true) {
            ! $request->hasHeader('Authorization', 'Bearer t') => Http::response(['message' => 'Unauthenticated.'], 401),
            str_ends_with($request->url(), '/profile') => Http::response(['data' => ['name' => 'Ads', 'email' => 'ads@example.com', 'balance' => 100.5, 'reserved_balance' => 0, 'postback_endpoint' => '']]),
            isset($asked['page']) => Http::response([
                'data' => array_slice($campaigns, 15 * ($asked['page'] - 1), 15),
                'meta' => ['current_page' => (int) $asked['page'], 'last_page' => max(1, (int) ceil(count($campaigns) / 15)), 'per_page' => 15, 'total' => count($campaigns)],
            ]),
            $asked['group'] === 'campaign' => Http::response(['data' => array_map(fn (int $id): array => ['campaign_id' => $id, 'campaign' => 'EU popunder', ...$figures($costOf[$id] ?? array_sum($day[$id]))], array_keys($day))]),
            $asked['group'] === 'site' && count($asked['campaigns']) === 1 => Http::response(['data' => array_map(fn (string $site): array => ['site' => $site, ...$figures($day[$asked['campaigns'][0]][$site])], array_keys($day[$asked['campaigns'][0]] ?? []))]),
            default => Http::response(['code' => 404, 'message' => 'error message'], 404),
        };
    }]);
}

/**
 * A source bought from ClickAdilla, its API connected, with its campaigns.
 *
 * @param  list<string>  $campaigns
 * @return array{0: TrafficSource, 1: TrafficApiConnection}
 */
function clickAdillaSource(array $campaigns, bool $mayReplace = false): array
{
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::ClickAdilla, 'preset_key' => 'clickadilla', 'block_level' => TrafficBlockLevel::Zone, 'link_params' => config('traffic_presets.presets.clickadilla.link_params')]);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::ClickAdilla, 'credentials' => ['api_token' => 't'], 'next_sync_at' => now()->addDays(2), 'backfill_cursor' => null, 'may_replace_block_lists' => $mayReplace]);

    foreach ($campaigns as $id) {
        TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => $id]);
    }

    return [$source, $connection];
}

/**
 * The network's campaigns and the spots each allows (1) or is denied (0): a
 * spot's own number is ten times the one it shows. Nothing shows the lists.
 *
 * @param  array<string, array{accept: int, spots: list<int>}>  $lists
 * @param  list<int>  $unknown  the numbers shown of no spot
 * @param  string  $slow  the campaign the network is down for
 * @param  bool  $lands  whether what it is sent while down for it takes effect all the same
 * @param  (Closure(string): void)|null  $during  what happens while a campaign is being called
 */
function clickAdillaSpots(array &$lists, array &$unknown = [], bool $refusesTogether = false, string &$slow = '', bool &$lands = false, ?Closure $during = null): void
{
    Http::fake(['core.clickadilla.com/api/v1/*' => function (Request $request) use (&$lists, &$unknown, $refusesTogether, &$slow, &$lands, $during) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $asked);

        if (str_contains($request->url(), '/spots/collection')) {
            $known = array_values(array_diff($request->data()['tds_ids'], $unknown));

            return $refusesTogether && count($known) < count($request->data()['tds_ids'])
                ? Http::response(['message' => 'The given data was invalid.'], 422)
                : Http::response(['data' => array_map(fn (int $shown): array => ['id' => $shown * 10, 'tds_id' => $shown], $known)], 201);
        }

        if (preg_match('#/campaigns/(\d+)/targets/spot#', $request->url(), $match) !== 1) {
            return Http::response(str_ends_with($request->url(), '/profile') ? ['data' => ['email' => 'ads@example.com']] : ['data' => [], 'meta' => ['current_page' => 1, 'last_page' => 1]]);
        }

        if ($during !== null) {
            $during($match[1]);
        }

        if ($match[1] !== $slow || $lands) {
            $lists[$match[1]] = ['accept' => (int) $asked['accept'], 'spots' => array_map(intval(...), $asked['spot_ids'] ?? [])];
        }

        return Http::response('', $match[1] === $slow ? 503 : 204);
    }]);
}
