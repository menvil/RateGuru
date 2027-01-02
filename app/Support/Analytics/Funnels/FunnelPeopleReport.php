<?php

namespace App\Support\Analytics\Funnels;

use App\Enums\FunnelOrder;

/**
 * Who some of the people of a funnel are (FunnelSplit), as the drawer over
 * its screen says it: how many stopped after the step or got to the end, and
 * how many of each source, device, country and landing page. A share is the
 * screen's own: of those whose time is over alone, and only of as many as a
 * share is shown of. Pure: names are given.
 */
final readonly class FunnelPeopleReport
{
    /** How many values are drawn apart; the rest are said together, each still there to narrow the list to. */
    public const int MOST = 10;

    /**
     * @param  int  $step  its place, the first one 1
     * @param  bool  $end  those who got to the last step; else those who stopped after this one
     * @param  int  $fewest  the fewest people a share is shown of
     */
    public function __construct(
        private FunnelSplit $people,
        private FunnelDefinition $funnel,
        private FunnelWords $words,
        private int $step,
        private bool $end,
        private int $fewest,
    ) {}

    /** How many stopped after the step. */
    public function stopped(): int
    {
        return $this->people->count($this->step, true);
    }

    /** How many got to the last step. */
    public function finished(): int
    {
        return $this->people->count(count($this->funnel->steps), false);
    }

    public function count(): int
    {
        return $this->end ? $this->finished() : $this->stopped();
    }

    /** Who they are, in a sentence or two. */
    public function about(): string
    {
        $count = $this->count();
        $who = number_format($count).' '.($count === 1 ? 'person' : 'people');
        $within = lcfirst($this->funnel->window->label());
        $anyOrder = $this->funnel->order === FunnelOrder::AnyOrder;

        if ($this->end) {
            return $who.' did every step '.$within.($anyOrder ? ', in any order' : '').'.';
        }

        $did = $anyOrder && $this->step > 1 ? 'the first '.$this->step.' steps, in any order,' : '“'.$this->line($this->step).'”';
        ['over' => $over, 'of' => $of] = $this->people->share($this->step, true);
        $share = self::share($over, $of, $this->fewest);
        $still = $this->people->stillHaveTime($this->step);
        // Whose time was over once, and who came back: they went on then, or still may.
        $back = $over - $count;

        return $who.' did '.$did.' and didn’t go on to “'.$this->line($this->step + 1).'” '.$within
            .($share === null || $back > 0 ? '' : ': '.self::percent($share).' of those whose time is over').'.'
            .($still === 0 ? '' : ' '.number_format($still).' more still '.($still === 1 ? 'has' : 'have').' time and '.($still === 1 ? 'isn’t' : 'aren’t').' counted here.')
            .($share === null || $back <= 0 ? '' : ' Of those whose time is over, '.self::percent($share).' didn’t go on, but '.number_format($back).' of them '.($back === 1 ? 'has' : 'have').' come back since and '.($back === 1 ? 'isn’t' : 'aren’t').' listed.');
    }

    /** What the last column of the groups says. */
    public function rates(): string
    {
        return ($this->end ? 'Got to the end' : 'Didn’t go on').', of all from there';
    }

    /** @return list<string> the values of a dimension the people have, the most people first */
    public function values(string $by): array
    {
        return array_map(strval(...), array_keys($this->rowsOf($by)));
    }

    /**
     * The people value by value, the most first: how many, of all of them,
     * and the share of everyone of the value who didn't go on, or got to the
     * end — the highest of those shown marked, once there are two to tell
     * apart.
     *
     * @param  array<string, string>  $called  what each value is called
     * @return array{rows: list<array{value: string, label: string, people: string, share: string, width: float, rate: string, most: bool}>, others: string|null}
     */
    public function groups(string $by, array $called): array
    {
        $all = max(1, $this->count());
        $groups = $this->rowsOf($by);
        $shown = array_slice($groups, 0, self::MOST, true);
        $rates = array_map(fn (array $group): ?float => self::share($group['over'], $group['of'], $this->fewest), $shown);
        $told = array_filter($rates, is_float(...));
        $distinct = array_unique($told);
        $most = count($distinct) < 2 ? null : (string) array_search(max($distinct), $told, true);
        $widest = max(1, ...array_column($groups, 'count'));
        $rows = [];

        foreach ($shown as $value => $group) {
            $value = (string) $value;
            $rows[] = [
                'value' => $value,
                'label' => $called[$value] ?? $value,
                'people' => number_format($group['count']),
                'share' => self::percent($group['count'] / $all),
                'width' => round(100 * $group['count'] / $widest, 2),
                'rate' => $rates[$value] === null ? FunnelReport::NONE : self::percent($rates[$value]),
                'most' => $value === $most,
            ];
        }

        $rest = array_slice($groups, self::MOST, null, true);
        $people = array_sum(array_column($rest, 'count'));

        return ['rows' => $rows, 'others' => $rest === [] ? null : number_format(count($rest)).' more, '.number_format($people).' '.($people === 1 ? 'person' : 'people').' together'];
    }

    /** @return array<array-key, array{count: int, over: int, of: int}> */
    private function rowsOf(string $by): array
    {
        return $this->people->by($by, $this->end ? count($this->funnel->steps) : $this->step, ! $this->end);
    }

    private function line(int $step): string
    {
        return $this->words->line($this->funnel->steps[$step - 1]);
    }

    private static function share(int $over, int $of, int $fewest): ?float
    {
        return $of < max(1, $fewest) ? null : $over / $of;
    }

    private static function percent(float $share): string
    {
        return number_format(100 * $share, 1).'%';
    }
}
