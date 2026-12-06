<?php

use App\Support\Traffic\Money\TrafficMoney;
use App\Support\Traffic\Reports\ReachFigures;
use App\Support\Traffic\Reports\ReportFigures;
use App\Support\Traffic\Reports\SiteZoneList;

/** A site of a network for the list: its state by the block rule, whether it is blocked, and its figures. */
function siteRow(string $ref, string $state, int $visits, string $spend, bool $blocked = false, ?string $campaign = null): array
{
    return [
        'key' => '1:site:'.$ref,
        'ref' => $ref,
        'source' => 'PopAds main',
        'campaign' => $campaign,
        'state' => $state,
        'blocked' => $blocked,
        'figures' => new ReportFigures(visits: $visits, opened: $visits, spend: $spend),
    ];
}

it('puts each site in its segment and counts the segments over what is visible', function () {
    $rows = [
        siteRow('1', 'bots', 40, '1'),
        siteRow('2', 'losing', 300, '3'),
        siteRow('3', 'weak_start', 70, '0.5'),
        siteRow('4', 'profit', 250, '2'),
        siteRow('5', 'watch', 210, '2'),
        siteRow('6', 'early', 5, '0.05'),
        siteRow('7', 'bots', 50, '1', blocked: true),
        siteRow('8', 'low_reach', 90, '0.2'),
    ];

    $list = SiteZoneList::of($rows, 'all', '', 0, 'spend', 'desc', 1);

    expect($list['counts'])->toBe(['all' => 8, 'active' => 7, 'block' => 4, 'profit' => 1, 'watch' => 1, 'early' => 1, 'blocked' => 1])
        ->and(SiteZoneList::of($rows, 'block', '', 0, 'spend', 'desc', 1)['matching'])->toBe(['1:site:2', '1:site:1', '1:site:3', '1:site:8'])
        // Active: every one not blocked, whatever its segment.
        ->and(SiteZoneList::of($rows, 'active', '', 0, 'spend', 'desc', 1)['matching'])->toBe(['1:site:2', '1:site:4', '1:site:5', '1:site:1', '1:site:3', '1:site:8', '1:site:6'])
        // Under 100 clicks: hidden, but for Low reach, which its paid impressions judge.
        ->and(SiteZoneList::of($rows, 'all', '', 100, 'spend', 'desc', 1))->counts->toMatchArray(['all' => 4, 'block' => 2])->hidden->toBe(4);
});

it('keeps Low reach past the clicks threshold, a place with no click at all too, until it is blocked', function () {
    $rows = [siteRow('1', 'low_reach', 0, '0'), siteRow('2', 'low_reach', 0, '0', blocked: true), siteRow('3', 'early', 0, '0'), siteRow('4', 'bots', 40, '1')];

    expect(SiteZoneList::of($rows, 'all', '', 50, 'spend', 'desc', 1)['matching'])->toBe(['1:site:1'])
        ->and(SiteZoneList::of($rows, 'all', '', 0, 'spend', 'desc', 1)['matching'])->toHaveCount(4)
        ->and(SiteZoneList::clears($rows[0], 1000))->toBeTrue()
        ->and(SiteZoneList::clears($rows[1], 1))->toBeFalse()
        ->and(SiteZoneList::clears($rows[3], 40))->toBeTrue();
});

it('finds a site by its ID, its network or its campaign', function () {
    $rows = [siteRow('40123', 'early', 1, '0'), siteRow('50001', 'early', 1, '0', campaign: 'US popunder')];

    expect(SiteZoneList::of($rows, 'all', '401', 0, 'spend', 'desc', 1)['matching'])->toBe(['1:site:40123'])
        ->and(SiteZoneList::of($rows, 'all', 'popunder', 0, 'spend', 'desc', 1)['matching'])->toBe(['1:site:50001'])
        ->and(SiteZoneList::of($rows, 'all', 'POPADS', 0, 'spend', 'desc', 1)['matching'])->toHaveCount(2);
});

it('sorts by any column with the key last, so equal rows keep their places, and pages by 25 with the total of every page', function () {
    $rows = array_map(fn (int $i): array => siteRow((string) $i, 'early', $i % 3, '0.01'), range(1, 30));

    $first = SiteZoneList::of($rows, 'all', '', 0, 'visits', 'desc', 1);
    $last = SiteZoneList::of($rows, 'all', '', 0, 'visits', 'desc', 9);

    expect($first['rows'])->toHaveCount(25)
        ->and($first['rows'][0]['figures']->visits)->toBe(2)
        ->and(array_slice(array_column($first['rows'], 'key'), 0, 6))->toBe(['1:site:11', '1:site:14', '1:site:17', '1:site:2', '1:site:20', '1:site:23'])
        ->and(array_column(SiteZoneList::of(array_reverse($rows), 'all', '', 0, 'visits', 'desc', 1)['rows'], 'key'))->toBe(array_column($first['rows'], 'key'))
        ->and($last['page'])->toBe(2)
        ->and($last['rows'])->toHaveCount(5)
        ->and($first['pages'])->toBe(2)
        ->and($first['total']->visits)->toBe(array_sum(array_map(fn (array $row): int => $row['figures']->visits, $rows)))
        ->and($first['total']->spend)->toBe('0.30000000');
});

it('sorts by the impressions paid and the share that reached RateGuru, the rows the network reported nothing for last either way, and totals the impressions of those that have them', function () {
    $rows = [
        [...siteRow('1', 'early', 10, '0.1'), 'reach' => new ReachFigures(impressions: 900, amount: '0.9', reached: 450)],
        [...siteRow('2', 'early', 10, '0.1'), 'reach' => null],
        [...siteRow('3', 'early', 10, '0.1'), 'reach' => new ReachFigures(impressions: 300, amount: '0.3', reached: 270)],
        [...siteRow('4', 'early', 10, '0.1'), 'reach' => new ReachFigures(impressions: 600, amount: '0.6', reached: 420)],
    ];
    $keys = fn (string $sort, string $direction): array => SiteZoneList::of($rows, 'all', '', 0, $sort, $direction, 1)['matching'];
    $total = SiteZoneList::of($rows, 'all', '', 0, 'spend', 'desc', 1)['reach'];

    expect($keys('impressions', 'desc'))->toBe(['1:site:1', '1:site:4', '1:site:3', '1:site:2'])
        ->and($keys('impressions', 'asc'))->toBe(['1:site:3', '1:site:4', '1:site:1', '1:site:2'])
        ->and($keys('reach', 'desc'))->toBe(['1:site:3', '1:site:4', '1:site:1', '1:site:2'])
        ->and($keys('reach', 'asc'))->toBe(['1:site:1', '1:site:4', '1:site:3', '1:site:2'])
        ->and([$total->impressions, $total->reached])->toBe([1800, 1140])
        ->and(SiteZoneList::of([siteRow('5', 'early', 1, '0')], 'all', '', 0, 'spend', 'desc', 1)['reach'])->toBeNull();
});

it('sorts and keeps rows by the shares of their visits their landing pages measured, a row without visits last', function () {
    $row = fn (string $ref, int $visits, int $human, int $seen) => [...siteRow($ref, 'early', $visits, '0.1'), 'figures' => new ReportFigures(visits: $visits, opened: $visits, measured: $visits, seen: $seen, engaged: $seen, humanLike: $human)];
    $rows = [$row('1', 100, 2, 60), $row('2', 100, 40, 80), $row('3', 0, 0, 0), $row('4', 100, 15, 30)];
    $keys = fn (string $sort, string $direction, ?array $share = null): array => SiteZoneList::of($rows, 'all', '', 0, $sort, $direction, 1, $share)['matching'];

    expect($keys('human', 'desc'))->toBe(['1:site:2', '1:site:4', '1:site:1', '1:site:3'])
        ->and($keys('human', 'asc'))->toBe(['1:site:3', '1:site:1', '1:site:4', '1:site:2'])
        ->and($keys('seen', 'desc'))->toBe(['1:site:2', '1:site:1', '1:site:4', '1:site:3'])
        // Where people are few: those below 20 % human-like; a row with no visits has no share to be below.
        ->and($keys('human', 'asc', ['column' => 'human', 'side' => 'below', 'threshold' => 20.0]))->toBe(['1:site:1', '1:site:4'])
        ->and(SiteZoneList::share($rows[1], 'engaged'))->toBe(0.8);
});

it('costs a start and a finished game as spend over them, a row that spent and never got there dearest, one that spent nothing nowhere', function () {
    $row = fn (string $ref, string $spend, int $started, int $finished) => [...siteRow($ref, 'early', 100, $spend), 'figures' => new ReportFigures(visits: 100, opened: 100, started: $started, completed: $finished, spend: $spend)];
    // 1: $0.02 a start, $0.05 a finish; 2: $0.005 and $0.01; 3: spent with no start; 4: nothing spent, no start; 5: spent less with no start than 3.
    $rows = [$row('1', '0.10', 5, 2), $row('2', '0.05', 10, 5), $row('3', '0.30', 0, 0), $row('4', '0', 0, 0), $row('5', '0.02', 0, 0)];
    $keys = fn (string $sort, string $direction, ?array $share = null): array => SiteZoneList::of($rows, 'all', '', 0, $sort, $direction, 1, $share)['matching'];

    expect(SiteZoneList::cost($rows[0]['figures'], 'cps'))->toBe(0.02)
        ->and(SiteZoneList::cost($rows[0]['figures'], 'cpf'))->toBe(0.05)
        ->and(SiteZoneList::cost($rows[2]['figures'], 'cps'))->toBe(INF)
        ->and(SiteZoneList::cost($rows[3]['figures'], 'cps'))->toBeNull()
        // Dearest first: the ones that spent and never started, the more spent the dearer; nothing spent and nothing started last either way.
        ->and($keys('cps', 'desc'))->toBe(['1:site:3', '1:site:5', '1:site:1', '1:site:2', '1:site:4'])
        ->and($keys('cps', 'asc'))->toBe(['1:site:2', '1:site:1', '1:site:5', '1:site:3', '1:site:4'])
        ->and($keys('cpf', 'desc'))->toBe(['1:site:3', '1:site:5', '1:site:1', '1:site:2', '1:site:4'])
        // Above $0.01 a start: the dear one and both that spent with no start; below it: the cheap one alone.
        ->and($keys('spend', 'desc', ['column' => 'cps', 'side' => 'above', 'threshold' => 0.01]))->toBe(['1:site:3', '1:site:1', '1:site:5'])
        ->and($keys('spend', 'desc', ['column' => 'cps', 'side' => 'below', 'threshold' => 0.01]))->toBe(['1:site:2'])
        // $0.05 a finish exactly is on neither side of 0.05.
        ->and($keys('spend', 'desc', ['column' => 'cpf', 'side' => 'below', 'threshold' => 0.05]))->toBe(['1:site:2'])
        ->and($keys('spend', 'desc', ['column' => 'cpf', 'side' => 'above', 'threshold' => 0.05]))->toBe(['1:site:3', '1:site:5']);
});

it('compares a cost as the column shows it, to a hundredth of a cent', function () {
    // $0.10 over 3 starts: $0.0333 on screen, on neither side of 0.0333.
    $row = [...siteRow('1', 'early', 100, '0.10'), 'figures' => new ReportFigures(visits: 100, opened: 100, started: 3, spend: '0.10')];

    // $1.24999 over 1,000 starts: the column works out $0.001250 and shows $0.0013 — the filter reads the same, not $0.0012.
    $edge = [...siteRow('2', 'early', 1000, '1.24999'), 'figures' => new ReportFigures(visits: 1000, opened: 1000, started: 1000, spend: '1.24999')];

    expect(SiteZoneList::sharePasses($row, ['column' => 'cps', 'side' => 'above', 'threshold' => 0.0333]))->toBeFalse()
        ->and(SiteZoneList::sharePasses($row, ['column' => 'cps', 'side' => 'below', 'threshold' => 0.0333]))->toBeFalse()
        ->and(SiteZoneList::sharePasses($row, ['column' => 'cps', 'side' => 'below', 'threshold' => 0.0334]))->toBeTrue()
        ->and(TrafficMoney::format($edge['figures']->costPerStart(), 4))->toBe('$0.0013')
        ->and(SiteZoneList::sharePasses($edge, ['column' => 'cps', 'side' => 'above', 'threshold' => 0.0012]))->toBeTrue()
        ->and(SiteZoneList::sharePasses($edge, ['column' => 'cps', 'side' => 'below', 'threshold' => 0.0013]))->toBeFalse()
        ->and(SiteZoneList::averageCost([$edge], 'cps'))->toBe(0.0013);
});

it('averages a cost over every row: their spend over their starts or finished games, none without one', function () {
    $row = fn (string $spend, int $started, int $finished) => [...siteRow('1', 'early', 100, $spend), 'figures' => new ReportFigures(visits: 100, opened: 100, started: $started, completed: $finished, spend: $spend)];

    expect(SiteZoneList::averageCost([$row('0.10', 5, 2), $row('0.30', 0, 0), $row('0.05', 10, 5)], 'cps'))->toBe(0.03)
        ->and(SiteZoneList::averageCost([$row('0.10', 5, 2), $row('0.05', 10, 5)], 'cpf'))->toBe(0.0214)
        ->and(SiteZoneList::averageCost([$row('0.10', 0, 0)], 'cps'))->toBeNull()
        ->and(SiteZoneList::averageCost([], 'cpf'))->toBeNull();
});
