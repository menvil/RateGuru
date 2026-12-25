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
use App\Services\Traffic\Connectors\EroAdvertisingConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * EroAdvertising answers here as its manual shows it
 * (https://www.eroadvertising.com/api/, "Advertiser Functions"): amounts in
 * cents beside the account's currency, IDs in a line between commas; and
 * refuses as it does without a hash, with HTTP 200.
 */

beforeEach(function () {
    // The hour in which yesterday is the day whose turn it is.
    $this->travelTo(CarbonImmutable::parse('2026-11-17 13:00:00'));
    Http::preventStrayRequests();
    Sleep::fake();
    $this->session = new ConnectorSession(['hash' => 'h']);
    $this->connector = new EroAdvertisingConnector;
});

afterEach(function () {
    // The hash is in no address, and nothing is changed there but the ad spaces a filter names.
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '?')
        || preg_match('#/(stats/\w+|roncampaigns/getlist|adspaceblockfilters/(getlist|append|remove|save))$#', $request->url()) !== 1);
});

it('reads a turn: a day by campaign and ad space, what the campaigns are and whom their filters block', function () {
    $source = TrafficSource::factory()->create(['connector' => TrafficConnector::EroAdvertising, 'preset_key' => 'eroadvertising', 'reporting_timezone' => 'Europe/Amsterdam', 'link_params' => config('traffic_presets.presets.eroadvertising.link_params')]);
    $connection = TrafficApiConnection::factory()->create(['source_id' => $source->id, 'connector' => TrafficConnector::EroAdvertising, 'credentials' => ['hash' => 'h'], 'backfill_cursor' => null, 'day_turn' => 1]);
    $campaign = TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '54993', 'name' => null]);
    TrafficCampaign::factory()->create(['source_id' => $source->id, 'external_id' => '404']);
    $filters = [889 => ['global', '0', '1,2'], 890 => ['popads', '54993,7', '10225']];
    eroAdvertising($filters, ['popads' => [54993 => 'Tier 1 popunder']], ['2026-11-16' => [
        ['popads', 54993, [[327714, 1, 50.4, 9, 4000], [327714, 2, 0.6, 1, 60], [234748, 1, 100, 20, 9000]]],
        // Of the same account, sent elsewhere.
        ['bannerads', 99, [[5, 3, 9000, 1, 1]]],
    ]]);

    app(SyncTrafficNetworkAction::class)->handle($connection, CarbonImmutable::now());

    expect($connection->fresh())->status->toBe(TrafficConnectionStatus::Connected)->last_error->toBeNull()->block_lists_error->toBeNull()->spend_closed_through->toBe('2026-11-16')
        ->next_sync_at->toDateTimeString()->toBe('2026-11-17 14:00:00')
        ->and(TrafficSpendDay::query()->orderBy('zone_ref')->get()->map(fn (TrafficSpendDay $fact): array => [$fact->campaign_id, $fact->network_day, $fact->site_ref, $fact->zone_ref, $fact->amount, $fact->reported_clicks, $fact->reported_impressions])->all())->toBe([
            [$campaign->id, '2026-11-16', '', '234748', '1.00000000', 20, 9000],
            // Two ads in one ad space.
            [$campaign->id, '2026-11-16', '', '327714', '0.51000000', 10, 4060],
        ])
        ->and($campaign->fresh())->name->toBe('Tier 1 popunder')->format->toBe('Popunder')
        // A filter of the whole account names no campaign, and is left out.
        ->and(TrafficBlock::query()->sole())->level->toBe(TrafficBlockLevel::Zone)->ref->toBe('10225')->method->toBe(TrafficBlockMethod::Panel);
    // The day, the campaign's ad spaces, the list of each type of ad and the filters.
    Http::assertSentCount(1 + 1 + 8 + 1);
});

it('reads a CPM campaign by its own report, and an ad space rented for a time as the whole campaign’s', function () {
    $filters = [];
    eroAdvertising($filters, [], ['2026-11-16' => [['cpmads', 24890, [[142316, 0, 20.184, 33, 5046]]], ['adspaces', 11, []]]]);

    expect($this->connector->spendForDay($this->session, '2026-11-16', ['24890', '11']))->complete->toBeTrue()->rows->toBe([
        ['campaign' => '24890', 'site' => '', 'zone' => '142316', 'amount' => '0.20184000', 'clicks' => 33, 'impressions' => 5046],
        ['campaign' => '11', 'site' => '', 'zone' => '', 'amount' => '5.00000000', 'clicks' => null, 'impressions' => null],
    ]);
});

it('takes a day without campaigns for one without spend, and an answer of another shape for no report', function (array $answer, bool $read) {
    Http::fake(['*/sumcampaignstats' => Http::response($answer)]);
    $day = fn () => $this->connector->spendForDay($this->session, '2026-11-16', ['54993']);

    $read
        ? expect($day())->rows->toBe([])->complete->toBeTrue()
        : expect($day)->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::UnexpectedResponse));
})->with([
    'no day in it' => [['success' => 1, 'currency' => 'usd', 'data' => ['total' => 0, 'stats' => []]], true],
    'an error for having none' => [['success' => 0, 'errors' => [['errorcode' => 9, 'message' => 'No statistics found']]], true],
    'a cost and no campaign' => [['success' => 1, 'currency' => 'usd', 'data' => ['total' => 150, 'stats' => ['2026-11-16' => ['total' => 150]]]], false],
    'another day' => [['success' => 1, 'currency' => 'usd', 'data' => ['total' => 0, 'stats' => ['2026-11-17' => ['items' => []]]]], false],
    'no total' => [['success' => 1, 'currency' => 'usd', 'data' => ['stats' => []]], false],
    'no currency' => [['success' => 1, 'data' => ['total' => 0, 'stats' => []]], false],
    'neither a report nor an error' => [['message' => 'Hello'], false],
]);

it('takes only an account in dollars, and tells why it was refused by the words', function (array $answer, ?TrafficConnectorFailure $failure) {
    Http::fake(['*/sumstats' => Http::response($answer)]);

    $failure === null
        ? expect($this->connector->verify($this->session))->currency->toBe('USD')
        : expect(fn () => $this->connector->verify($this->session))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe($failure));
})->with([
    'dollars' => [['success' => 1, 'currency' => 'usd', 'data' => ['total' => 5]], null],
    'euros' => [['success' => 1, 'currency' => 'eur', 'data' => ['total' => 5]], TrafficConnectorFailure::Currency],
    'no hash, as it answers today' => [['success' => 0, 'errors' => ['No secure hash given']], TrafficConnectorFailure::Auth],
    'a wrong hash, as its page says' => [['success' => 0, 'errors' => [['errorcode' => 2, 'message' => 'Invalid login hash ']]], TrafficConnectorFailure::Auth],
    'too many calls, as its page says' => [['error' => [['errcode' => 4, 'errmsg' => 'Too many API calls.']], 'data' => null], TrafficConnectorFailure::RateLimited],
    'an address it wasn’t told of, in words it doesn’t document' => [['success' => 0, 'errors' => ['Request blocked']], TrafficConnectorFailure::Auth],
]);

it('blocks ad spaces by a filter of the campaign’s own, made with the first of them, in a call each time', function () {
    $filters = [890 => ['popads', '54993,7', '10225']];
    eroAdvertising($filters, ['popads' => [54993 => 'Tier 1']]);
    $block = fn (array $spaces) => $this->connector->applyBlockDelta($this->session, '54993', TrafficBlockLevel::Zone, $spaces, []);

    expect($block(['10225', '3', '0', 'cats']))->applied->toBeFalse()->httpStatus->toBe(200)->listed->toBe(['10225', '3'])
        ->and($block(['4', '5']))->applied->toBeTrue()->listed->toBe(['10225', '3', '4', '5'])
        ->and($filters)->toBe([890 => ['popads', '54993,7', '10225'], 891 => ['popads', '54993', '3,4,5']])
        ->and($block(['4']))->applied->toBeTrue()->httpStatus->toBeNull();
    // The popunders' list and the filters, read once; then a call for each change.
    Http::assertSentCount(4);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/save') && $request['adtype'] === 'popads' && $request['campaignids'] === '54993' && $request['title'] === site_name().' 54993');
});

it('takes ad spaces off every filter that names the campaign, and reads them again', function () {
    $filters = [890 => ['popads', '54993,7', '10225,3'], 891 => ['popads', '54993', '3'], 889 => ['global', '0', '3']];
    eroAdvertising($filters, ['popads' => [54993 => 'Tier 1']]);

    expect($this->connector->applyBlockDelta($this->session, '54993', TrafficBlockLevel::Zone, ['9'], ['3', '77']))->applied->toBeTrue()->listed->toBe(['10225', '9'])
        ->and($filters)->toBe([890 => ['popads', '54993,7', '10225'], 891 => ['popads', '54993', '9'], 889 => ['global', '0', '3']]);
});

it('leaves alone a CPM campaign, which lists what it buys, and one it doesn’t have', function () {
    $filters = [];
    eroAdvertising($filters, ['popads' => [54993 => 'Tier 1'], 'cpmads' => [24890 => 'Bought by space']]);
    $lists = $this->connector->blockLists($this->session, ['24890', '404', 'made-up', '54993'], TrafficBlockLevel::Zone);

    expect($lists)->lists->toBe([54993 => []])->failure->toBeNull()
        ->and(fn () => $this->connector->applyBlockDelta($this->session, '24890', TrafficBlockLevel::Zone, ['3'], []))->toThrow(fn (ConnectorException $exception) => expect($exception->failure)->toBe(TrafficConnectorFailure::Unsupported))
        ->and($this->connector->campaigns($this->session, ['24890', '404']))->toHaveCount(1)->{0}->format->toBe('CPM')
        ->and($filters)->toBe([]);
});

it('reads no filter it can’t read whole', function (array $answer) {
    Http::fake([
        '*/roncampaigns/getlist' => Http::response(['success' => 1, 'data' => ['54993' => ['id' => '54993', 'name' => 'Tier 1']]]),
        '*/adspaceblockfilters/getlist' => Http::response($answer),
    ]);

    expect($this->connector->blockLists($this->session, ['54993'], TrafficBlockLevel::Zone))->lists->toBe([])->failure->not->toBeNull();
})->with([
    'no spaces' => [['success' => 1, 'data' => [['id' => '1', 'campaignids' => '54993']]]],
    'spaces in words' => [['success' => 1, 'data' => [['id' => '1', 'campaignids' => '54993', 'spaceids' => 'all']]]],
    'a refusal it has no word for' => [['success' => 0, 'errors' => ['Something went wrong']]],
]);

/**
 * EroAdvertising for the hash "h": its campaigns by type of ad, its filters
 * at work by ID — type of ad, campaigns and ad spaces — changed as the calls
 * change them, and each day's campaigns: type of ad, ID, and the rows of
 * their ad spaces (ad space, ad, cents, clicks, views), 500 cents for one
 * without any.
 *
 * @param  array<int, array{0: string, 1: string, 2: string}>  $filters
 * @param  array<string, array<int, string>>  $campaigns
 * @param  array<string, list<array{0: string, 1: int, 2: list<list<int|float>>}>>  $days
 */
function eroAdvertising(array &$filters, array $campaigns = [], array $days = []): void
{
    $cents = fn (array $spent): float => $spent[2] === [] ? 500 : array_sum(array_column($spent[2], 2));

    Http::fake(['userpanel.eroadvertising.com/apitool/advertiser/*' => function (Request $request) use (&$filters, $campaigns, $days, $cents) {
        $asked = $request->data();
        $answer = fn (mixed $data): mixed => Http::response(['success' => 1, 'data' => $data]);
        $report = fn (mixed $data): mixed => Http::response(['success' => 1, 'currency' => 'usd', 'data' => $data]);

        if (($asked['hash'] ?? null) !== 'h') {
            return Http::response(['success' => 0, 'errors' => ['No secure hash given']]);
        }

        $day = $days[$asked['datestart'] ?? ''] ?? [];
        $id = (int) ($asked['id'] ?? 0);

        if (str_ends_with($request->url(), 'stats/sumcampaignstats')) {
            $items = [];

            foreach ($day as $spent) {
                $items[$spent[0]][$spent[1]] = ['total' => $cents($spent), 'views' => 1, 'clicks' => 1, 'campaignid' => $spent[1], 'name' => 'Tier 1', 'id' => $spent[1]];
            }

            $total = array_sum(array_map($cents, $day));

            return $report(['total' => $total, 'views' => 1, 'clicks' => 1, 'stats' => $day === [] ? [] : [$asked['datestart'] => ['total' => $total, 'items' => $items]]]);
        }

        if (preg_match('#stats/(ron|cpm)statsdetails$#', $request->url(), $by) === 1) {
            $spent = array_find($day, fn (array $spent): bool => (string) $spent[1] === $asked['campaignid'] && ($by[1] === 'cpm' || $spent[0] === $asked['adtype']));
            $rows = array_map(fn (array $row): array => ['clicks' => $row[3], 'views' => $row[4], 'campaignid' => $spent[1], 'paid' => $row[2], 'spaceid' => $row[0], 'adid' => $row[1]], $spent[2]);

            return $report($by[1] === 'cpm' ? $rows : array_combine(array_map(fn (array $row): string => $row['spaceid'].'_'.$row['adid'], $rows), $rows));
        }

        if (str_ends_with($request->url(), 'roncampaigns/getlist')) {
            $found = $campaigns[$asked['adtype']] ?? [];

            return $found === []
                ? Http::response(['success' => 0, 'errors' => ['Something the manual doesn’t say']])
                : $answer(array_map(fn (int $id, string $name): array => ['id' => (string) $id, 'name' => $name, 'traffic_type' => '0', 'ispaused' => '0', 'paytype' => '1'], array_keys($found), $found));
        }

        $spaces = array_filter(explode(',', $filters[$id][2] ?? ''));

        switch (basename($request->url())) {
            case 'getlist':
                return $answer(array_map(fn (int $id, array $filter): array => ['id' => (string) $id, 'adtype' => $filter[0], 'campaignids' => $filter[1], 'spaceids' => $filter[2], 'title' => 'A filter', 'isactive' => '1'], array_keys($filters), $filters));
            case 'remove':
                $filters[$id][2] = implode(',', array_diff($spaces, explode(',', $asked['spaceids']))) ?: '0';

                return $answer(['warnings' => [], 'results' => ['1 Spaceids removed']]);
            case 'append':
                $filters[$id][2] = implode(',', array_unique([...array_diff($spaces, ['0']), ...explode(',', $asked['spaceids'])]));
                break;
            default:
                $id = ($filters === [] ? 0 : max(array_keys($filters))) + 1;
                $filters[$id] = [$asked['adtype'], $asked['campaignids'], $asked['spaceids']];
        }

        return $answer(['id' => $id, 'spaceids' => $filters[$id][2], 'campaignids' => $filters[$id][1], 'message' => 'The filter is updated']);
    }]);
}
