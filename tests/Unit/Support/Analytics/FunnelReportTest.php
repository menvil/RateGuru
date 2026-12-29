<?php

use App\Enums\FunnelOrder;
use App\Enums\FunnelStepType;
use App\Enums\FunnelWindow;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelFigures;
use App\Support\Analytics\Funnels\FunnelNames;
use App\Support\Analytics\Funnels\FunnelReport;
use App\Support\Analytics\Funnels\FunnelStep;
use App\Support\Analytics\Funnels\FunnelWords;

/*
 * A funnel's figures as its screen says them: shares of those whose time is
 * over alone and of no fewer than a share is shown of; bars of everyone who
 * entered; the one step most are lost at; groups told apart only when they
 * differ; what was spent shared out among those who got to a step; and two
 * funnels matched by the place of their steps, however many each has.
 */

/** A report on a funnel of these steps, a share shown of ten people or more. */
function funnelReport(array $steps = [FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::SignedUp], FunnelOrder $order = FunnelOrder::InOrder): FunnelReport
{
    return new FunnelReport(new FunnelDefinition(array_map(fn (FunnelStepType $type): FunnelStep => FunnelStep::of($type), $steps), $order, FunnelWindow::Week), new FunnelWords(new FunnelNames), 10);
}

/** Figures of people by step, all of their time over unless said otherwise. */
function figuresOf(array $people, ?array $settled = null, ?array $waiting = null, array $seconds = []): FunnelFigures
{
    return FunnelFigures::fromArray([
        'people' => $people,
        'settled' => $settled ?? $people,
        'open' => array_last($waiting ?? [0]),
        'waiting' => $waiting ?? array_fill(0, count($people), 0),
        'seconds' => $seconds ?: array_fill(0, count($people), null),
    ]);
}

it('draws the steps as bars of everyone who entered, and names the one most are lost at', function () {
    $rows = funnelReport()->steps(figuresOf([1200, 300, 150], seconds: [null, 90, 7200]));

    expect(array_map(fn (array $row): array => [$row['number'], $row['name'], $row['people'], $row['width'], $row['kept'], $row['reached'], $row['last']], $rows))->toBe([
        [1, 'Landed', '1,200', 100.0, '—', '100%', false],
        [2, 'Opened a post', '300', 25.0, '25.0%', '25.0%', false],
        [3, 'Signed up', '150', 12.5, '50.0%', '12.5%', true],
    ])->and($rows[0]['lost'])->toBe('75.0% didn’t go on to “Opened a post”')
        ->and($rows[1]['lost'])->toBeNull()
        // Everyone went on from everywhere: no step loses the most.
        ->and(array_column(funnelReport()->steps(figuresOf([40, 40, 40])), 'lost'))->toBe([null, null, null])
        ->and(array_column($rows, 'after'))->toBe(['Where everyone starts', 'median 2 min after the step before', 'median 2 h after the step before'])
        ->and(array_column($rows, 'before'))->toBe([null, null, null]);
});

it('keeps who may still go on out of the shares, its bar never past the end', function () {
    $rows = funnelReport()->steps(figuresOf([100, 60, 30], settled: [80, 48, 24], waiting: [0, 8, 18]));

    expect(array_column($rows, 'kept'))->toBe(['—', '60.0%', '50.0%'])
        ->and(array_column($rows, 'waiting'))->toBe([null, '8 still have time', '18 still have time'])
        ->and(array_column($rows, 'waitingWidth'))->toBe([0.0, 8.0, 18.0])
        ->and(funnelReport()->steps(figuresOf([100, 60, 30], settled: [80, 48, 24], waiting: [0, 1, 1]))[1]['waiting'])->toBe('1 still has time')
        // Nobody's time is over: figures, and no share.
        ->and(array_column(funnelReport()->steps(figuresOf([100, 60, 30], settled: [0, 0, 0], waiting: [0, 40, 70])), 'reached'))->toBe(['100%', 'Too early', 'Too early']);
});

it('gives no share of too few, and nothing at all of nobody', function () {
    $few = funnelReport()->steps(figuresOf([9, 5, 1]));
    $nobody = funnelReport()->steps(figuresOf([0, 0, 0]));

    expect(array_column($few, 'reached'))->toBe(['100%', '—', '—'])->and(array_filter(array_column($few, 'lost')))->toBe([])
        ->and(array_column($nobody, 'width'))->toBe([0.0, 0.0, 0.0])->and(array_filter(array_column($nobody, 'lost')))->toBe([]);
});

it('says of steps in any order that each counts with those above it', function () {
    expect(array_column(funnelReport(order: FunnelOrder::AnyOrder)->steps(figuresOf([100, 60, 30])), 'after'))->toBe(['Where everyone starts', 'with every step above it, in any order', 'with every step above it, in any order']);
});

it('sets the period before under each step, up to the first it could not record', function () {
    $before = funnelReport()->steps(figuresOf([100, 60, 30]), figuresOf([50, 20, 0]), blind: 2);

    expect(array_column($before, 'before'))->toBe([
        ['width' => 100.0, 'people' => 'was 50', 'change' => null],
        ['width' => 40.0, 'people' => 'was 20', 'change' => ['text' => '+20.0 pts', 'tone' => 'up']],
        ['width' => 0, 'people' => 'not recorded in full', 'change' => ['text' => '—', 'tone' => '']],
    ]);
});

it('marks the best and the lowest of the groups only when they differ', function () {
    $group = fn (string $label, array $people): array => ['label' => $label, 'meta' => null, 'figures' => figuresOf($people)];
    $marks = fn (array ...$groups): array => array_column(funnelReport()->split($groups, figuresOf([100, 60, 30]))['rows'], 'mark');

    expect($marks($group('a', [50, 30, 5]), $group('b', [40, 30, 20]), $group('few', [5, 5, 5])))->toBe(['lowest', 'best', null])
        ->and($marks($group('a', [50, 30, 5]), $group('b', [100, 30, 10])))->toBe([null, null])
        ->and($marks($group('a', [50, 30, 5])))->toBe([null])
        ->and(funnelReport()->split([], figuresOf([100, 60, 30]))['all'])->toBe(['few' => false, 'entered' => '100', 'waiting' => null, 'steps' => [['people' => '60', 'share' => '60.0%'], ['people' => '30', 'share' => '30.0%']], 'share' => '30.0%']);
});

it('shares what was spent out among those who got to each step', function () {
    expect(array_map(fn (array $row): array => [$row['number'], $row['people'], $row['cost']], funnelReport()->cost(figuresOf([1000, 40, 0]), '100.00')))->toBe([[1, '1,000', '$0.100'], [2, '40', '$2.50'], [3, '0', '—']]);
});

it('matches two funnels by the place of their steps, however many each has', function () {
    $rows = funnelReport()->beside(figuresOf([100, 60, 30]), funnelReport([FunnelStepType::Landed, FunnelStepType::Voted]), figuresOf([200, 100]));

    expect(array_map(fn (array $row): array => [$row['one']['line'] ?? null, $row['other']['line'] ?? null, $row['change']['text']], $rows))->toBe([
        ['Landed', 'Landed', '—'],
        ['Opened a post', 'Voted', '+10.0 pts'],
        ['Signed up', null, '—'],
    ])->and($rows[1]['other'])->toMatchArray(['people' => '100', 'share' => '50.0%', 'width' => 50.0]);
});

it('says a change as the two shares read on screen', function (?float $now, ?float $before, string $text, string $tone) {
    expect(FunnelReport::points($now, $before))->toBe(['text' => $text, 'tone' => $tone]);
})->with([
    [0.5, 0.25, '+25.0 pts', 'up'],
    [0.25, 0.5, '−25.0 pts', 'down'],
    // 10.0% and 10.0% as shown, though not the same to the last digit.
    [0.10004, 0.09996, 'The same', ''],
    [null, 0.5, '—', ''],
    [0.5, null, '—', ''],
]);
