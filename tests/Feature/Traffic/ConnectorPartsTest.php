<?php

use App\Actions\Traffic\ApplyTrafficBlocksAction;
use App\Enums\TrafficBlockLevel;
use App\Enums\TrafficBlockNetworkState;
use App\Enums\TrafficConnectorFailure;
use App\Models\TrafficApiConnection;
use App\Models\TrafficBlock;
use App\Models\TrafficCampaign;
use App\Services\Traffic\Connectors\CallsNetworkApi;
use App\Services\Traffic\Connectors\CampaignBlockList;
use App\Services\Traffic\Connectors\ConnectorAccount;
use App\Services\Traffic\Connectors\ConnectorException;
use App\Services\Traffic\Connectors\ConnectorSession;
use App\Services\Traffic\Connectors\EditsBlockLists;
use App\Services\Traffic\Connectors\KeepsCampaignBlockLists;
use App\Services\Traffic\Connectors\PopAdsConnector;
use App\Services\Traffic\Connectors\ReadsSpend;
use App\Services\Traffic\Connectors\ReplacesBlockLists;
use App\Services\Traffic\Connectors\SignsInForASession;
use App\Services\Traffic\Connectors\SpendDayReport;
use App\Services\Traffic\Connectors\StrictAnswer;
use App\Services\Traffic\Connectors\TrafficNetworkConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * The parts connectors are made of, on networks made up to need them: the
 * ones PopAds and EXADS stand on are tested with them as well.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['key' => 'k']);
});

describe('spend from a report of one breakdown a call', function () {
    it('asks for each campaign that cost something by site, and holds its rows to what the day says it cost', function (array $sites, bool $complete) {
        $asked = [];
        Http::fake(function (Request $request) use ($sites, &$asked) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $asked[] = $query['campaign'] ?? 'the day';

            return isset($query['campaign'])
                ? Http::response(['rows' => $sites])
                : Http::response(['rows' => [['campaign' => 555, 'cost' => '1.75'], ['campaign' => 556, 'cost' => 0], ['campaign' => 999, 'cost' => 4]]]);
        });

        $report = oneBreakdownNetwork()->spendForDay($this->session, '2026-11-16', ['555', '556', '557']);

        expect($asked)->toBe(['the day', '555'])
            ->and($report->complete)->toBe($complete)
            ->and(array_values(array_filter($report->rows, fn (array $row): bool => $row['site'] !== '')))->toBe(array_map(fn (array $row): array => ['campaign' => '555', 'site' => (string) $row['site'], 'zone' => '', 'amount' => StrictAnswer::amount($row['cost']), 'clicks' => 3, 'impressions' => null], $sites));
    })->with([
        'whole' => [[['site' => 7, 'cost' => 1.25, 'clicks' => 3], ['site' => 8, 'cost' => '0.5', 'clicks' => 3]], true],
        'a site missing' => [[['site' => 7, 'cost' => 1.25, 'clicks' => 3]], false],
    ]);

    it('takes a day a whole cent short for one with a row missing, and less for the network’s rounding', function (string $cost, bool $complete) {
        $report = SpendDayReport::campaignByCampaign(['555'], ['555' => $cost], fn (): array => [
            ['site' => '7', 'zone' => '', 'amount' => '0.01', 'clicks' => null, 'impressions' => null],
            ['site' => '8', 'zone' => '', 'amount' => '0.01', 'clicks' => null, 'impressions' => null],
        ]);

        expect($report->complete)->toBe($complete);
    })->with([
        'as much' => ['0.02', true],
        'less than a cent' => ['0.0299', true],
        'a cent short' => ['0.03', false],
        'a cent over' => ['0.01', false],
    ]);

    it('keeps for the campaign what it cost beyond its rows, named for no place', function (array $places, array $rows) {
        $report = SpendDayReport::campaignByCampaign(['555'], ['555' => '1.75'], fn (): array => $places);

        expect($report->complete)->toBeFalse()->and(array_map(fn (array $row): array => [$row['site'], $row['amount']], $report->rows))->toBe($rows);
    })->with([
        'a row missing' => [[['site' => '7', 'zone' => '', 'amount' => '1.25', 'clicks' => null, 'impressions' => 9]], [['7', '1.25'], ['', '0.50000000']]],
        'every row missing' => [[], [['', '1.75000000']]],
        'more than it cost' => [[['site' => '7', 'zone' => '', 'amount' => '2', 'clicks' => null, 'impressions' => 9]], [['7', '2']]],
    ]);

    it('adds a day’s rows up to its total in decimals, to the cent and what the network’s rounding of each may make', function (string $total, string $rounding, bool $adds) {
        $rows = array_fill(0, 200, ['amount' => '0.0001']);

        expect(SpendDayReport::addsUp([['amount' => '0.29'], ...$rows], $total, $rounding))->toBe($adds);
    })->with([
        'as much' => ['0.31', '0', true],
        'less than a cent more' => ['0.3199', '0', true],
        'a cent more' => ['0.32', '0', false],
        'a cent less' => ['0.30', '0', false],
        'a cent more, in rows cut to four decimals' => ['0.32', '0.00005', true],
        'more than that' => ['0.3301', '0.00005', false],
    ]);

    it('holds an account’s one report to its total, and keeps what it says of the campaigns asked about', function (array $costs, mixed $total, ?bool $complete) {
        $rows = array_map(fn (string $campaign, string $cost): array => ['campaign' => $campaign, 'site' => '7', 'zone' => '', 'amount' => $cost, 'clicks' => 1, 'impressions' => 9], array_map('strval', array_keys($costs)), $costs);
        $read = fn (): SpendDayReport => SpendDayReport::ofAccount($rows, $total, ['555']);

        $complete === null
            ? expect($read)->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse))
            : expect($read())->complete->toBe($complete)->and(array_column($read()->rows, 'campaign'))->toBe(array_values(array_intersect(['555'], array_map('strval', array_keys($costs)))));
    })->with([
        'as much' => [['555' => '1.25', '999' => '4'], 5.25, true],
        'a row missing' => [['555' => '1.25'], '5.25', false],
        'nothing, and no total' => [[], null, true],
        'nothing, which it says' => [[], 0, true],
        'a total of rows that didn’t come' => [[], '5.25', null],
        'rows without a total' => [['555' => '1.25'], null, null],
    ]);

    it('refuses places that cost something on a campaign the day says cost nothing, or doesn’t speak of', function (array $costs, bool $taken) {
        $places = ['555' => [['site' => '7', 'zone' => '', 'amount' => '1.25', 'clicks' => null, 'impressions' => 9]]];

        $taken
            ? expect(SpendDayReport::ofTwoReports(['555'], $costs, $places))->complete->toBeTrue()->rows->toHaveCount(1)
            : expect(fn () => SpendDayReport::ofTwoReports(['555'], $costs, $places))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
    })->with([
        'the same' => [['555' => '1.25'], true],
        'nothing' => [['555' => '0'], false],
        'not spoken of' => [[], false],
    ]);

    it('fails on a row without its cost, and asks nothing with no campaign to ask about', function () {
        Http::fake(fn (Request $request) => Http::response(['rows' => str_contains($request->url(), 'campaign=') ? [['site' => 7, 'clicks' => 3]] : [['campaign' => 555, 'cost' => 1]]]));

        expect(fn () => oneBreakdownNetwork()->spendForDay($this->session, '2026-11-16', ['555']))
            ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse))
            ->and(oneBreakdownNetwork()->spendForDay($this->session, '2026-11-16', []))->complete->toBeTrue()->rows->toBe([]);
    });
});

describe('a block list', function () {
    it('changed an entry at a time sends only what changes, each in a call, one refused costing the others nothing', function () {
        $lists = ['mine' => ['7', '8']];
        $network = listNetwork($lists, refuses: ['13']);

        $result = $network->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['8', '12', '13', '14'], ['7', '99']);

        // 8 is on it already and 99 isn't: neither is sent.
        expect(sentToLists())->toBe(['PUT mine/12', 'PUT mine/13', 'PUT mine/14', 'DELETE mine/7'])
            ->and($result)->applied->toBeFalse()->listed->toBe(['8', '12', '14'])
            ->and($network->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['12'], ['7']))->applied->toBeTrue()->httpStatus->toBeNull();
    });

    it('stops at the first call a network that is down fails, telling why', function () {
        $lists = ['mine' => []];
        $network = listNetwork($lists, downAt: '13');

        expect(fn () => $network->applyBlockDelta($this->session, '555', TrafficBlockLevel::Site, ['12', '13', '14'], []))
            ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::Unavailable))
            ->and(sentToLists())->toBe(['PUT mine/12', 'PUT mine/13']);
    });

    it('that campaigns point to is written where it is, once for those that share it', function () {
        $lists = ['mine' => ['7'], 'shared' => ['8']];
        $network = listNetwork($lists, ['555' => 'mine', '556' => 'shared', '557' => 'shared']);

        $network->applyBlockDelta($this->session, '556', TrafficBlockLevel::Site, ['12'], ['8']);

        expect($network->applyBlockDelta($this->session, '557', TrafficBlockLevel::Site, ['12'], ['8']))->applied->toBeTrue()
            ->and(sentToLists())->toBe(['PUT shared/12', 'DELETE shared/8'])
            ->and($network->blockLists($this->session, ['555', '556', '557', 'no such campaign'], TrafficBlockLevel::Site)->lists)->toBe([555 => ['7'], 556 => ['12'], 557 => ['12']])
            ->and(fn () => $network->blockLists($this->session, ['555'], TrafficBlockLevel::Zone))
            ->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::Unsupported));
    });
});

it('waits only for what is left of the pause since the last call', function () {
    $lists = ['mine' => []];
    $network = listNetwork($lists);

    $network->blockLists($this->session, ['555'], TrafficBlockLevel::Site);
    $this->travel(300)->milliseconds();
    $network->blockLists($this->session, ['555'], TrafficBlockLevel::Site);
    $this->travel(5)->seconds();
    $network->blockLists($this->session, ['555'], TrafficBlockLevel::Site);

    Sleep::assertSequence([Sleep::for(700)->milliseconds()]);
});

it('signs in again before a session ends, by how long the network says it is good', function (int $seconds, int $goodFor) {
    $signedIn = 0;
    Http::fake(['*/ping' => Http::response([])]);
    $network = new class($seconds, $signedIn)
    {
        use CallsNetworkApi;
        use SignsInForASession;

        public function __construct(private int $seconds, private int &$signedIn) {}

        public function ping(ConnectorSession $session): void
        {
            $this->authed($session, fn (PendingRequest $client): Response => $client->get('https://network.example/ping'));
        }

        private function openSession(ConnectorSession $session): array
        {
            return ['token' => 's'.++$this->signedIn, 'seconds' => $this->seconds];
        }
    };

    $network->ping($this->session);
    $this->travel($goodFor - 1)->seconds();
    $network->ping($this->session);
    expect($signedIn)->toBe(1);

    $this->travel(2)->seconds();
    $network->ping($this->session);
    expect($signedIn)->toBe(2)
        ->and($this->session->get('session_token'))->toBe('s2');
})->with([
    'an hour, but a minute' => [3600, 3540],
    'a minute, but a quarter of it' => [60, 45],
]);

it('takes from an answer only what it says', function (Closure $read, mixed $expected) {
    if ($expected !== null) {
        expect($read())->toBe($expected);

        return;
    }

    expect($read)->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
})->with([
    'an amount' => [fn () => StrictAnswer::amount('1.5'), '1.50000000'],
    'an amount of nothing' => [fn () => StrictAnswer::amount(0), '0.00000000'],
    'no amount' => [fn () => StrictAnswer::amount(null), null],
    'an amount in words' => [fn () => StrictAnswer::amount('n/a'), null],
    'a count' => [fn () => StrictAnswer::count('12'), 12],
    'half a count' => [fn () => StrictAnswer::count(1.5), null],
    'a count below nothing' => [fn () => StrictAnswer::count(-1), null],
    'an ID' => [fn () => StrictAnswer::id(12), '12'],
    'a blank ID' => [fn () => StrictAnswer::id(' '), null],
    'a place' => [fn () => StrictAnswer::place(['site' => 'cats.example.com'], 'site'), 'cats.example.com'],
    'a row of no place' => [fn () => StrictAnswer::place(['site' => null], 'site'), ''],
    'a row that doesn’t speak of one' => [fn () => StrictAnswer::place(['cost' => 1], 'site'), null],
    'rows' => [fn () => StrictAnswer::rows(['a' => ['x' => 1]]), [['x' => 1]]],
    'no rows' => [fn () => StrictAnswer::rows([]), []],
    'rows not there' => [fn () => StrictAnswer::rows(null), null],
    'rows that are none' => [fn () => StrictAnswer::rows([['x' => 1], 'error']), null],
]);

it('says from when a campaign’s list may be written: at the next call once it was seen lately, else at the one after a read', function (?int $called, ?int $seen, int $callable, int $writable) {
    $now = CarbonImmutable::parse('2026-11-17 12:00:00');
    $campaign = new TrafficCampaign([
        'block_list_called_at' => $called === null ? null : $now->subMinutes($called),
        'block_list_seen_at' => $seen === null ? null : $now->subMinutes($seen),
    ]);

    expect((int) $now->diffInMinutes($campaign->blockListCallableAt(60, $now)))->toBe($callable)
        ->and((int) $now->diffInMinutes($campaign->blockListWritableAt(60, $now)))->toBe($writable);
})->with([
    'never called about' => [null, null, 0, 60],
    'read twenty minutes ago' => [20, 20, 40, 40],
    'read an hour ago' => [60, 60, 0, 0],
    'read two hours ago' => [120, 120, 0, 0],
    'read longer ago' => [121, 121, 0, 60],
    'called in vain since it was read' => [10, 71, 50, 110],
    'called in vain, never seen' => [10, null, 50, 110],
]);

it('goes on to the next batch after the network renewed its session, but not once the word is taken back meanwhile', function (bool $takenBack, array $called) {
    // PopAds' place taken by a network whose lists nothing shows, and which renews its session with every call.
    $network = new class implements ReplacesBlockLists, TrafficNetworkConnector
    {
        /** @var list<string> */
        public array $called = [];

        public ?Closure $during = null;

        public function verify(ConnectorSession $session): ConnectorAccount
        {
            return new ConnectorAccount('An account', 'USD');
        }

        public function blockLevels(): array
        {
            return [TrafficBlockLevel::Site];
        }

        public function listable(ConnectorSession $session, TrafficBlockLevel $level, array $refs): array
        {
            return [$refs, []];
        }

        public function replaceBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, array $refs): array
        {
            $this->called[] = $campaignId;
            $session->put('session_token', 's'.count($this->called));
            ($this->during)();

            return [204, $refs];
        }
    };
    $this->app->instance(PopAdsConnector::class, $network);
    $connection = TrafficApiConnection::factory()->create(['may_replace_block_lists' => true])->fresh();
    $network->during = fn () => TrafficApiConnection::query()->whereKey($connection->id)->update(['may_replace_block_lists' => ! $takenBack]);
    [$first, $second] = collect(['1', '2'])->map(fn (string $id): TrafficCampaign => TrafficCampaign::factory()->create(['source_id' => $connection->source_id, 'external_id' => $id]))->all();

    // A batch for each: one names the first campaign, one the second.
    foreach ([[$first, '11'], [$second, '12']] as [$campaign, $site]) {
        TrafficBlock::factory()->create(['source_id' => $connection->source_id, 'campaign_id' => $campaign->id, 'level' => TrafficBlockLevel::Site, 'ref' => $site, 'method' => 'api', 'network_state' => TrafficBlockNetworkState::Pending]);
    }

    app(ApplyTrafficBlocksAction::class)->handle($connection);

    expect($network->called)->toBe($called)
        ->and($connection->fresh()->credentials['session_token'])->toBe('s'.count($called))
        ->and(TrafficBlock::query()->where('ref', '12')->sole()->network_state)->toBe($takenBack ? TrafficBlockNetworkState::Pending : TrafficBlockNetworkState::Applied);
})->with(['kept' => [false, ['1', '2']], 'taken back' => [true, ['1']]]);

/** A network whose report takes one breakdown a call: the day by campaign, or a campaign's day by site. */
function oneBreakdownNetwork(): ReadsSpend
{
    return new class implements ReadsSpend
    {
        use CallsNetworkApi;

        public function spendForDay(ConnectorSession $session, string $networkDay, array $campaignIds): SpendDayReport
        {
            if ($campaignIds === []) {
                return new SpendDayReport([], true);
            }

            $day = $this->report(['day' => $networkDay]);

            return SpendDayReport::campaignByCampaign(
                $campaignIds,
                array_combine(array_map(fn (array $row): string => StrictAnswer::id($row['campaign'] ?? null), $day), array_map(fn (array $row): string => StrictAnswer::amount($row['cost'] ?? null), $day)),
                fn (string $id): array => array_map(fn (array $row): array => [
                    'site' => StrictAnswer::id($row['site'] ?? null), 'zone' => '', 'amount' => StrictAnswer::amount($row['cost'] ?? null), 'clicks' => StrictAnswer::count($row['clicks'] ?? null), 'impressions' => null,
                ], $this->report(['day' => $networkDay, 'campaign' => $id])),
            );
        }

        /** @return list<array<mixed>> */
        private function report(array $query): array
        {
            return StrictAnswer::rows($this->json($this->call(fn (PendingRequest $client): Response => $client->get('https://network.example/report', $query)))['rows'] ?? null);
        }
    };
}

/**
 * A network that keeps block lists apart from its campaigns, each pointing
 * to one, and changes them an entry a call.
 *
 * @param  array<string, list<string>>  $lists  by the list's name, changed as the calls change them
 * @param  array<string, string>  $campaigns  the list each campaign points to
 * @param  list<string>  $refuses  entries it doesn't know
 */
function listNetwork(array &$lists, array $campaigns = ['555' => 'mine'], array $refuses = [], ?string $downAt = null): EditsBlockLists
{
    Http::fake(function (Request $request) use (&$lists, $campaigns, $refuses, $downAt) {
        [, $what, $id] = explode('/', (string) parse_url($request->url(), PHP_URL_PATH), 3);

        if ($what === 'campaigns') {
            $list = $campaigns[rawurldecode($id)] ?? null;

            return $list === null ? Http::response([], 404) : Http::response(['list' => $list, 'blocked' => $lists[$list]]);
        }

        [$list, $ref] = explode('/', $id);

        if ($ref === $downAt) {
            return Http::response('', 503);
        }

        if (in_array($ref, $refuses, true)) {
            return Http::response(['error' => 'No such site'], 422);
        }

        $lists[$list] = $request->method() === 'PUT' ? [...$lists[$list], $ref] : array_values(array_diff($lists[$list], [$ref]));

        return Http::response([]);
    });

    return new class implements EditsBlockLists
    {
        use CallsNetworkApi;
        use KeepsCampaignBlockLists;

        public function blockLevels(): array
        {
            return [TrafficBlockLevel::Site];
        }

        private function campaignBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level): CampaignBlockList
        {
            $answer = $this->json($this->call(fn (PendingRequest $client): Response => $client->get('https://network.example/campaigns/'.rawurlencode($campaignId))));

            return new CampaignBlockList(array_map(StrictAnswer::id(...), $answer['blocked']), $answer['list']);
        }

        private function changeBlockList(ConnectorSession $session, string $campaignId, TrafficBlockLevel $level, CampaignBlockList $list, array $add, array $remove): array
        {
            $send = fn (string $method): Closure => fn (string $ref): Closure => fn (): Response => $this->call(fn (PendingRequest $client): Response => $client->send($method, 'https://network.example/lists/'.$list->from.'/'.$ref));

            return [$this->eachInTurn([...array_map($send('PUT'), $add), ...array_map($send('DELETE'), $remove)]), null];
        }

        private function pauseBetweenCalls(): int
        {
            return 1_000;
        }
    };
}

/** @return list<string> the changes of lists sent, in their order: the method, the list and the entry */
function sentToLists(): array
{
    return Http::recorded(fn (Request $request): bool => $request->method() !== 'GET')
        ->map(fn (array $pair): string => $pair[0]->method().' '.str_replace('https://network.example/lists/', '', $pair[0]->url()))->values()->all();
}
