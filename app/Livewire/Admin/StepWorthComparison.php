<?php

namespace App\Livewire\Admin;

use App\Actions\Traffic\WorkOutGoalChancesAction;
use App\Enums\TrafficChannel;
use App\Enums\TrafficDevice;
use App\Enums\TrafficSourceType;
use App\Exceptions\Analytics\InvalidFunnelException;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Filament\Pages\TrafficSourcesPage;
use App\Filament\Resources\Games\Pages\GameValue;
use App\Models\Funnel;
use App\Models\Game;
use App\Models\TrafficChanceRun;
use App\Models\TrafficPriceSet;
use App\Models\TrafficSource;
use App\Queries\Traffic\GameWorthQuery;
use App\Queries\Traffic\GoalWorthQuery;
use App\Queries\Traffic\TrafficGoalSampleQuery;
use App\Support\Traffic\Money\TrafficMoney;
use App\Support\Traffic\Worth\PricedGoal;
use App\Support\Traffic\Worth\Slice;
use App\Support\Traffic\Worth\StepLabels;
use App\Support\Traffic\Worth\WorthPrices;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Traffic sources → Value: what each step is worth by the goals with a price,
 * beside what it is worth by accounts, for a game or for all of them, a
 * source, a device and a country group — goal by goal, so where the two
 * differ is seen (GoalWorthQuery), and which of them is in force. Reading
 * alone: the page around it changes that.
 *
 * @phpstan-import-type Step from GoalWorthQuery
 */
final class StepWorthComparison extends Component
{
    /** The set of prices the page shows: another draws the table anew. */
    #[Locked]
    public int $prices = 0;

    /** A game's ID; all of them while it is empty. */
    public mixed $of = '';

    /** “s12”, a paid source; “c:search”, an unpaid channel; every one while it is empty. */
    public mixed $source = '';

    public mixed $device = '';

    /** A country group's key; every one while it is empty. */
    public mixed $group = '';

    public function boot(): void
    {
        abort_unless(TrafficSourcesPage::canAccess() && config('analytics.funnels.enabled'), 403);
    }

    /** A step was set by hand beside it, or taken off: the table says so of its row. */
    #[On('step-value-set')]
    public function redraw(): void {}

    public function render(GoalWorthQuery $worth, GameWorthQuery $games): View
    {
        $options = $this->options();

        foreach ($options as $filter => $offered) {
            $this->{$filter} = in_array($this->{$filter}, array_column($offered, 'value'), true) ? $this->{$filter} : '';
        }

        $game = $this->of === '' ? null : Game::query()->findOrFail((int) $this->of);
        $slice = new Slice(
            $game?->id,
            str_starts_with($this->source, 's') ? (int) substr($this->source, 1) : null,
            str_starts_with($this->source, 'c:') ? substr($this->source, 2) : null,
            $this->device === '' ? null : $this->device,
            $this->group === '' ? null : $this->group,
        );
        $rounds = $game === null ? 1 : $games->rounds($game);
        $read = $worth->compare($slice, $rounds);
        $shown = array_filter($read['steps'], fn (array $step): bool => ! $step['byAccounts']->isZero() || ! $step['byGoals']->isZero() || $step['byHand'] !== null);

        return view('livewire.admin.step-worth-comparison', [
            'filters' => $options,
            'goals' => array_map(fn (PricedGoal $priced): array => [
                'id' => $priced->goal->id,
                'name' => $priced->goal->name,
                'price' => self::price($priced, $read['prices']),
                'visits' => isset($read['counted'][$priced->goal->id]) ? number_format($read['counted'][$priced->goal->id]) : null,
                'href' => GrowthAnalyticsPage::getUrl(['tab' => 'funnels', 'funnel' => (string) $priced->goal->id]),
            ], $read['goals']),
            'rows' => array_map(fn (string $step, array $row): array => $this->row($step, $row, $game === null && $step === 'completed' ? 'Game finished' : StepLabels::name($step, $rounds), $read['counted']), array_keys($shown), $shown),
            'left' => count($read['steps']) - count($shown),
            'read' => $read['run'] === null ? null : ['at' => $read['run']->goals_counted_at?->format('j M H:i'), 'visits' => number_format($read['visitors'])],
            'percent' => $read['percent'],
            'inForce' => $read['inForce'],
            'notes' => $this->notes($read, $game === null && $slice->key() === '*'),
        ]);
    }

    /** What a goal is worth to the slice: an account, what the source chosen pays for one, or of every source at once their average. */
    private static function price(PricedGoal $priced, WorthPrices $prices): string
    {
        $price = $priced->priceAt($prices);
        $isAverage = $priced->goal->built_in?->price() === 'account_price' && $prices->isAverage;

        return $isAverage ? TrafficMoney::fine($price).' on average' : TrafficMoney::exact($price);
    }

    /** @return array{of: list<array{value: string, label: string}>, source: list<array{value: string, label: string}>, device: list<array{value: string, label: string}>, group: list<array{value: string, label: string}>} */
    private function options(): array
    {
        $option = fn (string $value, string $label): array => ['value' => $value, 'label' => $label];
        $sources = TrafficSource::query()->whereIn('type', [TrafficSourceType::Network, TrafficSourceType::Placement])->orderBy('name')->orderBy('id')->get(['id', 'name']);
        $unpaid = array_filter(TrafficChannel::cases(), fn (TrafficChannel $channel): bool => ! $channel->isPaid());

        return [
            'of' => [$option('', 'All games'), ...Game::query()->orderBy('title')->orderBy('id')->get(['id', 'title'])->map(fn (Game $game): array => $option((string) $game->id, $game->title))->all()],
            'source' => [
                $option('', 'Any'),
                ...$sources->map(fn (TrafficSource $source): array => $option('s'.$source->id, $source->name))->all(),
                ...array_map(fn (TrafficChannel $channel): array => $option('c:'.$channel->value, 'Unpaid · '.$channel->label()), array_values($unpaid)),
            ],
            'device' => [$option('', 'Any'), ...array_map(fn (TrafficDevice $device): array => $option($device->value, $device->label()), TrafficDevice::cases())],
            'group' => [$option('', 'Any'), ...array_map(fn (array $group): array => $option($group['key'], $group['name']), TrafficPriceSet::current()->country_groups)],
        ];
    }

    /**
     * @param  Step  $row
     * @param  array<int, int>  $counted
     * @return array<string, mixed>
     */
    private function row(string $step, array $row, string $name, array $counted): array
    {
        $difference = $row['byGoals']->minus($row['byAccounts']);

        return [
            'step' => $step,
            'name' => $name,
            'goals' => array_map(fn (array $part): array => ! isset($counted[$part['goal']->goal->id]) ? ['chance' => null, 'value' => null, 'byAccounts' => null] : [
                'chance' => GameValue::percent($part['chance']),
                'value' => self::money($part['value']),
                'byAccounts' => $part['byAccounts'] === null ? null : GameValue::percent($part['byAccounts']['chance']),
            ], $row['parts']),
            'byGoals' => self::money($row['byGoals']),
            'byAccounts' => self::money($row['byAccounts']),
            'byHand' => $row['byHand'] === null ? null : TrafficMoney::fine($row['byHand']),
            'difference' => self::signed($difference),
            'percent' => $row['byAccounts']->isZero() ? null : self::share($difference, $row['byAccounts']),
        ];
    }

    /**
     * What can't be read from the table alone: goals not counted yet, or with
     * nothing to count them from, and those this slice brought too few of.
     * What the newest run lacks is said of it, though the table is still of
     * the one before.
     *
     * @param  array{run: TrafficChanceRun|null, latest: TrafficChanceRun|null, goals: list<PricedGoal>, counted: array<int, int>, steps: array<string, Step>, ...}  $read
     * @return list<array{tone: string, text: string}>
     */
    private function notes(array $read, bool $everything): array
    {
        $waiting = $failed = $never = $empty = $thin = [];
        $isFromBefore = true;

        foreach ($read['goals'] as $at => $priced) {
            if ($read['latest'] === null || ! $read['latest']->hasCounted($priced->goal)) {
                if (($read['latest']?->timesFailed($priced->goal) ?? 0) >= WorkOutGoalChancesAction::TRIES) {
                    $failed[] = $priced->goal->name;
                    $isFromBefore = $isFromBefore && isset($read['counted'][$priced->goal->id]);
                } else {
                    $waiting[] = $priced->goal->name;
                }
            } elseif (! isset($read['counted'][$priced->goal->id])) {
                if (self::isOutOfReach($priced->goal)) {
                    $never[] = $priced->goal->name;
                } else {
                    $empty[] = $priced->goal->name;
                }
            } elseif ($read['steps']['opened']['parts'][$at]['thin'] ?? true) {
                $thin[] = $priced->goal->name;
            }
        }

        return array_values(array_filter([
            // With nothing counted at all, the table says so itself.
            $waiting === [] || $read['run'] === null ? null : ['tone' => 'info', 'text' => self::named($waiting).' '.(count($waiting) === 1 ? 'is' : 'are').' being counted: it takes a few minutes after a change, and what is shown of '.(count($waiting) === 1 ? 'it' : 'them').' until then is from before.'],
            $failed === [] ? null : ['tone' => 'warning', 'text' => self::named($failed).' couldn’t be counted. Another try is made tonight'.($isFromBefore ? ', and what is shown of '.(count($failed) === 1 ? 'it' : 'them').' until then is from before.' : '.')],
            $never === [] ? null : ['tone' => 'warning', 'text' => self::named($never).' can’t be counted: by the time a visit had all the time '.(count($never) === 1 ? 'it gives' : 'they give').', what tells it was reached isn’t kept any more. A shorter time limit in Analytics → Funnels solves it.'],
            $empty === [] ? null : ['tone' => 'info', 'text' => 'Nothing to count '.self::named($empty).' from yet: that takes visits two weeks old or more, from days when every step of it was recorded, with all the time it gives behind them.'],
            $thin === [] ? null : ['tone' => 'warning', 'text' => 'Fewer than 30 visits '.($everything ? 'brought ' : 'of this slice brought ').self::named($thin).($everything ? ': those chances can still move a lot.' : ': those chances lean on the level above, the source, then the game, then the whole site.')],
        ]));
    }

    private static function isOutOfReach(Funnel $goal): bool
    {
        try {
            return TrafficGoalSampleQuery::isOutOfReach($goal->counts());
        } catch (InvalidFunnelException) {
            return false;
        }
    }

    /** @param  non-empty-list<string>  $names */
    private static function named(array $names): string
    {
        $names = array_map(fn (string $name): string => '“'.$name.'”', $names);
        $last = array_pop($names);

        return $names === [] ? $last : implode(', ', $names).' and '.$last;
    }

    private static function money(BigDecimal $amount): string
    {
        return $amount->isZero() ? '$0' : TrafficMoney::fine($amount);
    }

    private static function signed(BigDecimal $amount): string
    {
        return $amount->isZero() ? 'none' : ($amount->isNegative() ? '−' : '+').TrafficMoney::fine($amount->abs());
    }

    private static function share(BigDecimal $difference, BigDecimal $of): string
    {
        $percent = $difference->multipliedBy(100)->dividedBy($of, 1, RoundingMode::HalfUp);

        return $percent->isZero() ? '0%' : ($percent->isNegative() ? '−' : '+').rtrim(rtrim((string) $percent->abs(), '0'), '.').'%';
    }
}
