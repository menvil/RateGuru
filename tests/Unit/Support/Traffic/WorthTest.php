<?php

use App\Enums\BuiltInGoal;
use App\Enums\TrafficStepValueMode;
use App\Enums\TrafficValueBasis;
use App\Models\Funnel;
use App\Models\TrafficVisit;
use App\Support\Traffic\Worth\ChanceCalculator;
use App\Support\Traffic\Worth\ChanceTable;
use App\Support\Traffic\Worth\ConfirmationCurve;
use App\Support\Traffic\Worth\GoalWorth;
use App\Support\Traffic\Worth\PricedGoal;
use App\Support\Traffic\Worth\Slice;
use App\Support\Traffic\Worth\VisitValue;
use App\Support\Traffic\Worth\WorthPrices;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

const WORTH_GROUPS = [
    ['key' => 't1', 'name' => 'Tier 1', 'percent' => 100, 'countries' => ['US', 'GB']],
    ['key' => 'rest', 'name' => 'Rest', 'percent' => 50, 'countries' => []],
];

/** The three goals every set gives a price: an account, its first post and its return. @return list<PricedGoal> */
function accountGoals(): array
{
    return array_map(fn (BuiltInGoal $goal, int $id): PricedGoal => new PricedGoal((new Funnel)->forceFill(['id' => $id, 'built_in' => $goal]), '0'), [BuiltInGoal::Account, BuiltInGoal::Published, BuiltInGoal::ReturnedWeek], [1, 2, 3]);
}

/** A tenth of those who start confirm an account, and half of those post, as half come back. @return array<int, ChanceTable> by goal */
function halfOfAccountsGoOn(): array
{
    $table = fn (string $started, string $account): ChanceTable => new ChanceTable(['*' => ['started' => ['chance' => $started, 'thin' => false], 'account' => ['chance' => $account, 'thin' => false]]]);

    return [1 => $table('0.1', '1'), 2 => $table('0.05', '0.5'), 3 => $table('0.05', '0.5')];
}

/** What a visit that started a game is worth at the prices. @return array{real: string, expected: string} */
function valueOfVisit(WorthPrices $prices, array $visit, CarbonImmutable $now, bool $signedIn = false): array
{
    $visit = (new TrafficVisit)->setDateFormat('Y-m-d H:i:s')->forceFill(['known' => false, 'worth_percent' => 100, ...$visit]);
    $own = $prices->forSource($visit->source_id);
    $started = GoalWorth::step(new Slice, 'started', accountGoals(), $own, (int) $visit->worth_percent, false, null, halfOfAccountsGoOn());

    return VisitValue::of($visit, new Slice, accountGoals(), $own, [], $signedIn, ['started' => $started], halfOfAccountsGoOn(), ConfirmationCurve::none(), $now);
}

/** One sample cell: visits of a game, source, device and country, with the steps they reached. */
function worthCell(array $cell): array
{
    return [...['game_id' => 1, 'source_id' => 3, 'channel' => 'network', 'device' => 'mobile', 'country' => 'US', 'rounds_answered' => 0, 'visits' => 0, 'accounts' => 0], ...$cell];
}

it('keys slices, leans each on the one above, and counts a visit in 16 of them', function () {
    $slice = new Slice(12, 3, null, 'mobile', 't1');

    expect($slice->key())->toBe('g12|s3|d:mobile|k:t1')
        ->and(array_map(fn (Slice $s) => $s->key(), $slice->chain()))->toBe(['g12|s3|d:mobile|k:t1', 'g12|s3|d:mobile', 'g12|s3', 'g12', '*'])
        ->and((new Slice(null, null, 'direct', null, 't1'))->parent()->key())->toBe('c:direct')
        ->and(count($slice->subsets()))->toBe(16)
        ->and(count((new Slice(null, 3, null, 'mobile', 't1'))->subsets()))->toBe(8);
});

it('works out the whole site from its own counts, and shrinks a slice towards the one above', function () {
    $rows = ChanceCalculator::calculate([
        worthCell(['visits' => 900, 'accounts' => 18, 'started_n' => 600, 'started_x' => 18]),
        worthCell(['source_id' => 4, 'visits' => 100, 'accounts' => 2, 'started_n' => 50, 'started_x' => 2]),
    ], WORTH_GROUPS);
    $find = fn (string $key, string $step) => collect($rows)->first(fn (array $row) => $row['slice']->key() === $key && $row['step'] === $step);

    $site = $find('*', 'opened');
    $game = $find('g1', 'opened');
    $source = $find('g1|s4', 'opened');

    expect($site['chance'])->toEqualWithDelta(20 / 1000, 1e-9)
        ->and($game['chance'])->toEqualWithDelta((20 + 30) / (1000 + 30 / 0.02), 1e-9)
        ->and($source['chance'])->toEqualWithDelta((2 + 30) / (100 + 30 / $game['chance']), 1e-9)
        ->and($source['thin'])->toBeTrue()
        ->and($source['stands_on'])->toBe('*')
        ->and($find('g1|s3', 'opened')['thin'])->toBeTrue()
        ->and($find('*', 'started')['chance'])->toEqualWithDelta(20 / 650, 1e-9);
});

it('counts a round for every visit that answered it or more', function () {
    $rows = ChanceCalculator::calculate([
        worthCell(['rounds_answered' => 4, 'visits' => 10, 'accounts' => 2]),
        worthCell(['rounds_answered' => 2, 'visits' => 30, 'accounts' => 1]),
    ], WORTH_GROUPS);
    $site = collect($rows)->filter(fn (array $row) => $row['slice']->key() === '*')->keyBy('step');

    expect($site['round_4']['visitors'])->toBe(10)
        ->and($site['round_3']['visitors'])->toBe(10)
        ->and($site['round_2']['visitors'])->toBe(40)
        ->and($site['round_1']['visitors'])->toBe(40)
        ->and($site['round_2']['accounts'])->toBe(3);
});

it('shrinks how often accounts post towards the slice above', function () {
    $rows = ChanceCalculator::calculate([
        worthCell(['visits' => 100, 'accounts' => 40, 'post_n' => 40, 'post_x' => 20]),
        worthCell(['game_id' => 2, 'visits' => 100, 'accounts' => 10, 'post_n' => 10, 'post_x' => 0]),
    ], WORTH_GROUPS);
    $find = fn (string $key) => collect($rows)->first(fn (array $row) => $row['slice']->key() === $key && $row['step'] === 'post_bonus');

    expect($find('*')['chance'])->toEqualWithDelta(20 / 50, 1e-9)
        ->and($find('g2')['chance'])->toEqualWithDelta((0 + 30 * 0.4) / (10 + 30), 1e-9);
});

it('reads a chance from the slice or the nearest one above, thin when it is not its own', function () {
    $table = new ChanceTable(['g1' => ['started' => ['chance' => '0.03', 'thin' => false]], '*' => ['started' => ['chance' => '0.02', 'thin' => false]]]);

    expect($table->of(new Slice(1, 3, null, 'mobile', 't1'), 'started'))->toBe(['chance' => 0.03, 'thin' => true])
        ->and($table->of(new Slice(1), 'started'))->toBe(['chance' => 0.03, 'thin' => false])
        ->and($table->of(new Slice(2), 'opened'))->toBe(['chance' => 0.0, 'thin' => true]);
});

it('works out what a step is worth, in order: sign-in, known, account, a value by hand, the chances of the goals', function () {
    $prices = new WorthPrices('0.5', '1', '0.2', '0.3');
    $tables = halfOfAccountsGoOn();
    $step = fn (string $step, Slice $slice = new Slice, int $percent = 100, bool $known = false, ?array $manual = null, ?WorthPrices $at = null): array => GoalWorth::step($slice, $step, accountGoals(), $at ?? $prices, $percent, $known, $manual, $tables);
    $byHand = fn (TrafficStepValueMode $mode): array => ['value' => '0.07', 'mode' => $mode];

    expect($step('started', known: true)['basis'])->toBe(TrafficValueBasis::None)
        // A sign-in is its own price times the group's share, whatever the chances or a value by hand; no new account leads on from it.
        ->and($step('login', percent: 60, manual: $byHand(TrafficStepValueMode::Always)))->toEqual(['value' => BigDecimal::of('0.18000000'), 'basis' => TrafficValueBasis::Outcome, 'chance' => 0.0])
        ->and((string) $step('login', known: true)['value'])->toBe('0.30000000')
        ->and((string) $step('login', at: new WorthPrices('0.5', '1', '0.2', '0'))['value'])->toBe('0.00000000')
        // Every other step of a known visitor is worth nothing, the account too.
        ->and((string) $step('account', known: true)['value'])->toBe('0')
        // $0.50 + ½ × $1 + ½ × $0.20, at half the price.
        ->and((string) $step('account', percent: 50)['value'])->toBe('0.55000000')
        // 10% × $0.50 + 5% × $1 + 5% × $0.20.
        ->and($step('started'))->toEqual(['value' => BigDecimal::of('0.11000000'), 'basis' => TrafficValueBasis::Measured, 'chance' => 0.1])
        ->and((string) $step('started', manual: $byHand(TrafficStepValueMode::Always))['value'])->toBe('0.07000000')
        ->and($step('started', manual: $byHand(TrafficStepValueMode::Thin))['basis'])->toBe(TrafficValueBasis::Measured)
        ->and($step('started', new Slice(9), manual: $byHand(TrafficStepValueMode::Thin))['basis'])->toBe(TrafficValueBasis::Manual);
});

it('works out what a visit brought and may still bring', function () {
    $now = CarbonImmutable::parse('2026-11-17 12:00:00');
    $arrived = $now->subDay();
    $value = fn (bool $signedIn = false, ?CarbonImmutable $at = null, mixed ...$marks): array => valueOfVisit(new WorthPrices('0.5', '1', '0.2', '0.3'), ['arrived_at' => $arrived, 'holds_until' => $arrived->addDays(7), ...$marks], $at ?? $now, $signedIn);

    // 10% × $0.50 + 5% × $1 + 5% × $0.20.
    expect($value())->toBe(['real' => '0.00000000', 'expected' => '0.11000000'])
        ->and($value(known: true))->toBe(['real' => '0.00000000', 'expected' => '0.00000000'])
        // A visitor who signed in after arriving brought the sign-in's price at the group's share, and is expected to bring nothing more.
        ->and($value(signedIn: true, known: true, worth_percent: 50))->toBe(['real' => '0.15000000', 'expected' => '0.00000000'])
        ->and($value(signedIn: true, at: $now->addDays(37), known: true))->toBe(['real' => '0.30000000', 'expected' => '0.00000000'])
        // A week after the click holds the visitor no longer, nothing more is expected.
        ->and($value(at: $arrived->addDays(14)))->toBe(['real' => '0.00000000', 'expected' => '0.00000000'])
        // An account that posted: half of them come back.
        ->and($value(account_at: $now, signup_at: $now, post_published_at: $now, worth_percent: 50))->toBe(['real' => '0.75000000', 'expected' => '0.05000000']);
});

it('prices an account at its paid source’s own price, the site’s for every other source and for unpaid traffic', function () {
    $prices = new WorthPrices('0.5', '1', '0.2', '0.3', [7 => '0.8000']);
    $account = fn (Slice $slice, string $step = 'account', int $percent = 50): array => GoalWorth::step($slice, $step, accountGoals(), $prices, $percent, false, null, halfOfAccountsGoOn());

    expect($prices->accountPriceOf(7))->toBe('0.8000')
        ->and($prices->accountPriceOf(8))->toBe('0.5')
        ->and($prices->accountPriceOf(null))->toBe('0.5')
        ->and($prices->hasOwnAccountPrice(7))->toBeTrue()
        ->and($prices->hasOwnAccountPrice(8))->toBeFalse()
        // Resolved prices name no source prices any more, so resolving them again keeps them.
        ->and($prices->forSource(7)->sourceAccountPrices)->toBe([])
        ->and($prices->forSource(7)->forSource(null)->accountPrice)->toBe('0.8000')
        // The bonuses and the group's share come on top of the source's own price: (0.8 + ½ × 1 + ½ × 0.2) × 50 %.
        ->and((string) $account(new Slice(1, 7))['value'])->toBe('0.70000000')
        ->and((string) $account(new Slice(1, 8))['value'])->toBe('0.55000000')
        ->and((string) $account(new Slice(1, null, 'search'))['value'])->toBe('0.55000000')
        // A step is the chance of an account times what one from that source brings; the chance itself never moves.
        ->and($account(new Slice(1, 7), 'started', 100))->toEqual(['value' => BigDecimal::of('0.14000000'), 'basis' => TrafficValueBasis::Leaning, 'chance' => 0.1])
        ->and((string) $account(new Slice(1, 8), 'started', 100)['value'])->toBe('0.11000000')
        // A sign-in keeps its own price, whatever the source.
        ->and((string) $account(new Slice(1, 7), 'login', 100)['value'])->toBe('0.30000000');
});

it('values what a paid visit brought and may still bring at its source’s own account price', function () {
    $now = CarbonImmutable::parse('2026-11-17 12:00:00');
    $came = ['arrived_at' => $now->subDay(), 'holds_until' => $now->addDays(6)];
    $account = [...$came, 'account_at' => $now, 'signup_at' => $now, 'post_published_at' => $now, 'worth_percent' => 50];
    $value = fn (?int $sourceId, array $visit): array => valueOfVisit(new WorthPrices('0.5', '1', '0.2', '0.3', [7 => '0.8000']), ['source_id' => $sourceId, ...$visit], $now);

    // (0.8 + 1) × 50 % brought; half the return bonus still to come.
    expect($value(7, $account))->toBe(['real' => '0.90000000', 'expected' => '0.05000000'])
        ->and($value(8, $account))->toBe(['real' => '0.75000000', 'expected' => '0.05000000'])
        ->and($value(null, $account))->toBe(['real' => '0.75000000', 'expected' => '0.05000000'])
        // Before an account, what it may still bring is the chance of one at the source's own price, and of what comes with it.
        ->and($value(7, $came))->toBe(['real' => '0.00000000', 'expected' => '0.14000000'])
        ->and($value(8, $came))->toBe(['real' => '0.00000000', 'expected' => '0.11000000']);
});

it('mixes the sources’ own account prices in as the accounts came from them', function () {
    $prices = new WorthPrices('0.5', '1', '0.2', '0.3', [7 => '0.8000', 9 => '0.2000']);

    // 10 of 40 accounts at $0.80, 10 at $0.20, the other 20 at the site's $0.50.
    expect($prices->mixed([7 => 10, 9 => 10], 40)->accountPrice)->toBe('0.50000000')
        ->and($prices->mixed([7 => 10], 40)->accountPrice)->toBe('0.57500000')
        ->and($prices->mixed([7 => 10], 40)->sourceAccountPrices)->toBe([])
        // With no account to weigh, the site price.
        ->and($prices->mixed([7 => 0], 0)->accountPrice)->toBe('0.5')
        ->and((new WorthPrices('0.5', '1', '0.2', '0.3'))->mixed([], 40)->accountPrice)->toBe('0.5');
});

it('reads how soon accounts are confirmed, trusting it only with 30 accounts or more', function () {
    $curve = new ConfirmationCurve([20, 40, 60, 80, 90, 95, 100, 100, 100], 100);

    expect($curve->share(600))->toEqualWithDelta(0.2, 1e-9)
        ->and($curve->share(300))->toEqualWithDelta(0.1, 1e-9)
        ->and($curve->spent(3600, 604800))->toEqualWithDelta(0.4, 1e-9)
        ->and((new ConfirmationCurve([1, 2, 3, 4, 5, 6, 7, 8, 9], 9))->spent(3600, 604800))->toBe(0.0);
});
