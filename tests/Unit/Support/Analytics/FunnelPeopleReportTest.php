<?php

use App\Enums\FunnelOrder;
use App\Enums\FunnelStepType;
use App\Enums\FunnelWindow;
use App\Support\Analytics\Funnels\FunnelCrowd;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelNames;
use App\Support\Analytics\Funnels\FunnelPeopleReport;
use App\Support\Analytics\Funnels\FunnelSplit;
use App\Support\Analytics\Funnels\FunnelStep;
use App\Support\Analytics\Funnels\FunnelWords;

/*
 * The people of a step as its drawer says them: how many, and the share of
 * those whose time is over who didn't go on; the same of each value they are
 * told apart by, the most people first and the highest share marked; and
 * nothing said of fewer than a share is shown of.
 */

/**
 * The people of a funnel of three steps, by source: how many got to each
 * step, how many of them have their time over, and how many went no further.
 *
 * @param  array<string|null, array{people: list<int>, settled?: list<int>, stopped: list<int>}>  $sources
 */
function splitBySource(array $sources): FunnelSplit
{
    $rows = [];

    foreach ($sources as $source => $counts) {
        $row = ['source_key' => $source === '' ? null : $source, 'device' => 'mobile', 'country' => null, 'landing_key' => 'feed'];

        foreach (['people', 'settled', 'stopped'] as $figure) {
            foreach ($counts[$figure] ?? $counts['people'] as $step => $count) {
                $row[$figure.'_'.($step + 1)] = $count;
            }
        }

        $rows[] = $row;
    }

    return FunnelSplit::of(3, $rows);
}

/** A share is shown of ten people or more. */
function peopleReport(FunnelSplit $people, int $step, bool $end = false, FunnelOrder $order = FunnelOrder::InOrder): FunnelPeopleReport
{
    $funnel = new FunnelDefinition(array_map(FunnelStep::of(...), [FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::SignedUp]), $order, FunnelWindow::Week);

    return new FunnelPeopleReport($people, $funnel, new FunnelWords(new FunnelNames), $step, $end, 10);
}

it('says how many stopped, the share of those whose time is over who didn’t go on, and who still has time or came back apart', function () {
    // 100 landed, 90 of them a week ago; 40 opened a post, 38 of them then. Three of the 52 who hadn't came back since: one opened a post, two may still, as may three new ones.
    $people = splitBySource(['direct' => ['people' => [98, 39, 10], 'settled' => [90, 38, 10], 'stopped' => [49, 28, 0]]]);
    // Nobody came back.
    $once = splitBySource(['direct' => ['people' => [95, 38, 10], 'settled' => [90, 38, 10], 'stopped' => [52, 28, 0]]]);

    expect(peopleReport($once, 1)->about())->toBe('52 people did “Landed” and didn’t go on to “Opened a post” within 7 days: 57.8% of those whose time is over. 5 more still have time and aren’t counted here.')
        ->and(peopleReport($people, 1)->about())->toBe('49 people did “Landed” and didn’t go on to “Opened a post” within 7 days. 10 more still have time and aren’t counted here. Of those whose time is over, 57.8% didn’t go on, but 3 of them have come back since and aren’t listed.')
        ->and(peopleReport($people, 2)->about())->toBe('28 people did “Opened a post” and didn’t go on to “Signed up” within 7 days: 73.7% of those whose time is over. 1 more still has time and isn’t counted here.')
        ->and(peopleReport($people, 3, end: true)->about())->toBe('10 people did every step within 7 days.')
        ->and(peopleReport($people, 2)->stopped())->toBe(28)
        ->and(peopleReport($people, 2)->finished())->toBe(10);
});

it('says no share of too few, and one person as one', function () {
    $people = splitBySource(['direct' => ['people' => [8, 7, 1], 'stopped' => [1, 6, 0]]]);
    $back = splitBySource(['direct' => ['people' => [20, 9, 1], 'stopped' => [10, 8, 0]]]);
    $waiting = splitBySource(['direct' => ['people' => [9, 7, 1], 'settled' => [8, 7, 1], 'stopped' => [1, 6, 0]]]);

    expect(peopleReport($people, 1)->about())->toBe('1 person did “Landed” and didn’t go on to “Opened a post” within 7 days.')
        ->and(peopleReport($waiting, 1)->about())->toEndWith(' 1 more still has time and isn’t counted here.')
        ->and(peopleReport($back, 1)->about())->toEndWith('55.0% didn’t go on, but 1 of them has come back since and isn’t listed.')
        ->and(peopleReport($people, 3, end: true)->about())->toBe('1 person did every step within 7 days.');
});

it('says so where the steps count in any order', function () {
    $people = splitBySource(['direct' => ['people' => [90, 40, 10], 'stopped' => [50, 30, 0]]]);

    expect(peopleReport($people, 1, order: FunnelOrder::AnyOrder)->about())->toStartWith('50 people did “Landed” and didn’t')
        ->and(peopleReport($people, 2, order: FunnelOrder::AnyOrder)->about())->toStartWith('30 people did the first 2 steps, in any order, and didn’t go on to “Signed up”')
        ->and(peopleReport($people, 3, true, FunnelOrder::AnyOrder)->about())->toBe('10 people did every step within 7 days, in any order.');
});

it('tells them apart, the most people first, the highest share marked', function () {
    $people = splitBySource([
        'google:organic' => ['people' => [20, 10, 5], 'stopped' => [10, 5, 0]],
        'paid:3' => ['people' => [100, 50, 5], 'settled' => [80, 50, 5], 'stopped' => [30, 45, 0]],
        '' => ['people' => [6, 1, 1], 'stopped' => [5, 0, 0]],
        'direct' => ['people' => [4, 4, 0], 'stopped' => [0, 4, 0]],
    ]);
    $report = peopleReport($people, 1);
    ['rows' => $rows, 'others' => $others] = $report->groups('source', ['paid:3' => 'PopAds', 'google:organic' => 'Google', FunnelCrowd::UNKNOWN => 'Not recorded']);

    // Nobody of those who came straight stopped here.
    expect($report->values('source'))->toBe(['paid:3', 'google:organic', FunnelCrowd::UNKNOWN])
        ->and(array_map(fn (array $row): array => array_values($row), $rows))->toBe([
            ['paid:3', 'PopAds', '30', '66.7%', 100.0, '37.5%', false],
            ['google:organic', 'Google', '10', '22.2%', 33.33, '50.0%', true],
            [FunnelCrowd::UNKNOWN, 'Not recorded', '5', '11.1%', 16.67, '—', false],
        ])->and($others)->toBeNull();

    // Who got to the end, of those who entered from there.
    expect(array_column(peopleReport($people, 3, true)->groups('source', [])['rows'], 'rate', 'value'))->toBe(['google:organic' => '25.0%', 'paid:3' => '6.3%', FunnelCrowd::UNKNOWN => '—']);
});

it('marks none where all of them are alike, or one alone has a share', function () {
    $alike = splitBySource(['a' => ['people' => [20, 10, 0], 'stopped' => [10, 10, 0]], 'b' => ['people' => [40, 20, 0], 'stopped' => [20, 20, 0]]]);
    $one = splitBySource(['a' => ['people' => [20, 10, 0], 'stopped' => [10, 10, 0]], 'b' => ['people' => [4, 2, 0], 'stopped' => [2, 2, 0]]]);

    expect(array_column(peopleReport($alike, 1)->groups('source', [])['rows'], 'most'))->toBe([false, false])
        ->and(array_column(peopleReport($one, 1)->groups('source', [])['rows'], 'most'))->toBe([false, false]);
});

it('says the values past the first ten together, each still there to choose', function () {
    $people = splitBySource(array_combine(array_map(fn (int $n): string => 'tag:s'.$n, range(1, 13)), array_map(fn (int $n): array => ['people' => [40 - $n, 0, 0], 'stopped' => [40 - $n, 0, 0]], range(1, 13))));
    $report = peopleReport($people, 1);

    expect($report->values('source'))->toHaveCount(13)
        ->and($report->groups('source', [])['rows'])->toHaveCount(10)
        ->and($report->groups('source', [])['others'])->toBe('3 more, 84 people together');

    // The highest share is an eleventh's: of those shown, the highest of theirs is marked.
    $people = splitBySource([...array_combine(array_map(fn (int $n): string => 'tag:s'.$n, range(1, 10)), array_map(fn (int $n): array => ['people' => [100, 70 - $n, 0], 'stopped' => [30 + $n, 70 - $n, 0]], range(1, 10))), 'tag:last' => ['people' => [20, 0, 0], 'stopped' => [20, 0, 0]]]);
    expect(array_column(peopleReport($people, 1)->groups('source', [])['rows'], 'most', 'value'))->toHaveCount(10)->toMatchArray(['tag:s10' => true, 'tag:s9' => false]);
});
