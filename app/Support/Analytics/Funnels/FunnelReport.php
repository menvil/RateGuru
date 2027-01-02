<?php

namespace App\Support\Analytics\Funnels;

use App\Enums\FunnelOrder;
use App\Support\Traffic\Money\TrafficMoney;
use Brick\Math\RoundingMode;

/**
 * A funnel's figures as its screen says them: the steps as bars, each with
 * how many got to it, who may still, the shares and how long it took; who
 * entered, group by group; what a person at each step cost; and two funnels
 * side by side. A share is taken of those whose time is over alone, and only
 * of as many as a share is shown of. Pure: figures and names are given.
 *
 * @phpstan-type Points array{text: string, tone: string}
 * @phpstan-type StepName array{name: string, of: string|null, line: string}
 */
final readonly class FunnelReport
{
    public const string TOO_EARLY = 'Too early';

    /** What stands where there is no figure to show. */
    public const string NONE = '—';

    /** @param  int  $fewest  the fewest people a share is shown of */
    public function __construct(
        private FunnelDefinition $funnel,
        private FunnelWords $words,
        private int $fewest,
    ) {}

    /** @return list<StepName> */
    public function names(): array
    {
        return array_map(fn (FunnelStep $step): array => [...$this->words->step($step), 'line' => $this->words->line($step)], $this->funnel->steps);
    }

    /**
     * Each step as a row: a bar of those who got to it, and after it of those
     * who may still, both of everyone who entered; the shares of the step
     * before and of the first; the median time since the step before; and,
     * at the one most people go no further from, how many didn't.
     *
     * @param  FunnelFigures|null  $before  of the period before, to compare with
     * @param  int|null  $blind  the first step not all of the period before is recorded of, the first one 0
     * @return list<array<string, mixed>>
     */
    public function steps(FunnelFigures $now, ?FunnelFigures $before = null, ?int $blind = null): array
    {
        $names = $this->names();
        $last = count($names) - 1;
        $worst = $now->worst($this->fewest);
        $rows = [];

        foreach ($names as $step => $name) {
            $people = $now->people[$step];
            $waiting = $now->waiting[$step] ?? 0;
            $width = self::width($people, $now->people[0]);
            $seen = $before !== null && ($blind === null || $step < $blind);
            $rows[] = [
                ...$name,
                'number' => $step + 1,
                'last' => $step === $last,
                'people' => number_format($people),
                'someone' => $people > 0,
                'width' => $width,
                'waiting' => self::waiting($waiting),
                'waitingWidth' => min(100 - $width, self::width($waiting, $now->people[0])),
                'kept' => $step === 0 ? self::NONE : self::share($now, $now->kept($step, $this->fewest)),
                'reached' => $this->reached($now, $step),
                'after' => $this->after($now, $step),
                'lost' => $worst === $step + 1 ? self::percent(1 - (float) $now->kept($worst, $this->fewest)).' didn’t go on to “'.$names[$worst]['line'].'”' : null,
                'before' => $before === null ? null : [
                    'width' => $seen ? self::width($before->people[$step], $before->people[0]) : 0,
                    'people' => $seen ? 'was '.number_format($before->people[$step]) : 'not recorded in full',
                    'change' => $step === 0 ? null : self::points($now->kept($step, $this->fewest), $seen ? $before->kept($step, $this->fewest) : null),
                ],
            ];
        }

        return $rows;
    }

    /**
     * Who entered, group by group, and everyone together: how many of each
     * got to each step, with the share of those of them who entered.
     *
     * @param  list<array{label: string, meta: string|null, figures: FunnelFigures}>  $groups
     * @return array{rows: list<array<string, mixed>>, all: array<string, mixed>}
     */
    public function split(array $groups, FunnelFigures $all): array
    {
        $shares = array_filter(array_map(fn (array $group): ?float => $group['figures']->conversion($this->fewest), $groups), is_float(...));
        // The best and the lowest are told of groups that differ alone.
        $distinct = array_unique($shares);
        $marks = count($distinct) < 2 ? [] : [array_search(max($distinct), $shares, true) => 'best', array_search(min($distinct), $shares, true) => 'lowest'];
        $rows = [];

        foreach ($groups as $at => $group) {
            $rows[] = ['label' => $group['label'], 'meta' => $group['meta'], 'mark' => $marks[$at] ?? null, ...$this->cells($group['figures'])];
        }

        return ['rows' => $rows, 'all' => $this->cells($all)];
    }

    /** @return array{few: bool, entered: string, waiting: string|null, steps: list<array{people: string, share: string}>, share: string} */
    private function cells(FunnelFigures $figures): array
    {
        $steps = [];

        for ($step = 1; $step < count($figures->people); $step++) {
            $steps[] = ['people' => number_format($figures->people[$step]), 'share' => self::share($figures, $figures->reached($step, $this->fewest))];
        }

        return [
            'few' => $figures->people[0] < $this->fewest,
            'entered' => number_format($figures->people[0]),
            'waiting' => self::waiting($figures->open),
            'steps' => $steps,
            'share' => self::share($figures, $figures->conversion($this->fewest)),
        ];
    }

    /**
     * What was paid for one person who got to each step: all that was spent,
     * by how many got there.
     *
     * @return list<array{number: int, name: string, of: string|null, people: string, cost: string}>
     */
    public function cost(FunnelFigures $now, string $spend): array
    {
        return array_map(fn (int $step, array $name): array => [
            'number' => $step + 1,
            'name' => $name['name'],
            'of' => $name['of'],
            'people' => number_format($now->people[$step]),
            'cost' => self::costOfOne($spend, $now->people[$step]),
        ], array_keys($now->people), $this->names());
    }

    public static function costOfOne(string $spend, int $people): string
    {
        return $people === 0 ? self::NONE : TrafficMoney::fine(TrafficMoney::of($spend)->dividedBy($people, TrafficMoney::SCALE, RoundingMode::HalfUp));
    }

    /**
     * This funnel beside another, step by step by their place, the shares of
     * those who entered each; a step only one has stands alone.
     *
     * @return list<array{number: int, one: array<string, mixed>|null, other: array<string, mixed>|null, change: Points}>
     */
    public function beside(FunnelFigures $these, self $another, FunnelFigures $those): array
    {
        $rows = [];

        for ($step = 0; $step < max(count($these->people), count($those->people)); $step++) {
            $one = $this->side($these, $step);
            $other = $another->side($those, $step);
            $rows[] = [
                'number' => $step + 1,
                'one' => $one,
                'other' => $other,
                'change' => $step === 0 || $one === null || $other === null ? ['text' => self::NONE, 'tone' => ''] : self::points($these->reached($step, $this->fewest), $those->reached($step, $another->fewest)),
            ];
        }

        return $rows;
    }

    /** @return array{name: string, of: string|null, line: string, people: string, share: string, width: float}|null */
    private function side(FunnelFigures $figures, int $step): ?array
    {
        $name = $this->names()[$step] ?? null;

        return $name === null ? null : [
            ...$name,
            'people' => number_format($figures->people[$step]),
            'share' => $this->reached($figures, $step),
            'width' => self::width($figures->people[$step], $figures->people[0]),
        ];
    }

    /** The share of the first step who got to one: all of them to the first, when there is anybody. */
    private function reached(FunnelFigures $figures, int $step): string
    {
        return match (true) {
            $figures->people[0] === 0 => self::NONE,
            $step === 0 => '100%',
            default => self::share($figures, $figures->reached($step, $this->fewest)),
        };
    }

    /** How many may still get further, in words; nothing when nobody may. */
    public static function waiting(int $people): ?string
    {
        return $people === 0 ? null : number_format($people).' still '.($people === 1 ? 'has' : 'have').' time';
    }

    /** The share who got to the end, in words. */
    public function conversion(FunnelFigures $figures): string
    {
        return self::share($figures, $figures->conversion($this->fewest));
    }

    /** A share in words: too early to tell while everyone who entered still has time, none of too few. */
    public static function share(FunnelFigures $figures, ?float $share): string
    {
        return match (true) {
            $figures->isTooEarly() => self::TOO_EARLY,
            $share === null => self::NONE,
            default => self::percent($share),
        };
    }

    private static function percent(float $share): string
    {
        return number_format(100 * $share, 1).'%';
    }

    /**
     * How a share moved, in percentage points as both read on screen.
     *
     * @return Points tone is “up”, “down” or nothing
     */
    public static function points(?float $now, ?float $before): array
    {
        $change = $now === null || $before === null ? null : round(round(100 * $now, 1) - round(100 * $before, 1), 1);

        return match (true) {
            $change === null => ['text' => self::NONE, 'tone' => ''],
            $change == 0.0 => ['text' => 'The same', 'tone' => ''],
            default => ['text' => ($change > 0 ? '+' : '−').number_format(abs($change), 1).' pts', 'tone' => $change > 0 ? 'up' : 'down'],
        };
    }

    private function after(FunnelFigures $now, int $step): ?string
    {
        $seconds = $now->seconds[$step] ?? null;

        return match (true) {
            $step === 0 => 'Where everyone starts',
            $this->funnel->order === FunnelOrder::AnyOrder => 'with every step above it, in any order',
            $seconds === null => null,
            default => 'median '.FunnelWords::duration($seconds).' after the step before',
        };
    }

    private static function width(int $people, int $entered): float
    {
        return $entered === 0 ? 0.0 : round(min(100, 100 * $people / $entered), 2);
    }
}
