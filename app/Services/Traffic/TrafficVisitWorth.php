<?php

namespace App\Services\Traffic;

use App\Enums\BuiltInGoal;
use App\Enums\TrafficEvent;
use App\Enums\TrafficKnownReason;
use App\Enums\TrafficValueBasis;
use App\Models\Funnel;
use App\Models\GameVersion;
use App\Models\TrafficChanceRun;
use App\Models\TrafficPriceSet;
use App\Models\TrafficVisit;
use App\Models\TrafficVisitGoal;
use App\Queries\Traffic\SliceWorthQuery;
use App\Queries\Traffic\TrafficWorthQuery;
use App\Support\Traffic\Money\TrafficMoney;
use App\Support\Traffic\Worth\GoalVisitValue;
use App\Support\Traffic\Worth\PricedGoal;
use App\Support\Traffic\Worth\Slice;
use App\Support\Traffic\Worth\SliceWorth;
use App\Support\Traffic\Worth\VisitValue;
use App\Support\Traffic\Worth\WorthPrices;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * A visit's worth, worked out for it: what a step it reached is worth now
 * (the value a postback sends), and what the visit is worth so far and may
 * still bring — always at the prices of the visit's own set, its source's
 * own account price when that set gives it one, and counted as that set
 * counts: by the chance of an account, or by the goals with a price
 * (SliceWorthQuery). Reads the last run and each set once per instance, so a
 * nightly pass over thousands of visits asks for them once.
 */
final class TrafficVisitWorth
{
    private bool $runRead = false;

    private ?TrafficChanceRun $run = null;

    private bool $goalRunRead = false;

    private ?TrafficChanceRun $goalRun = null;

    /** @var array<int, TrafficPriceSet> */
    private array $sets = [];

    /** @var array<string, SliceWorth> */
    private array $slices = [];

    /** @var array<int, int> */
    private array $rounds = [];

    public function __construct(private readonly TrafficWorthQuery $worth, private readonly SliceWorthQuery $sliceWorth) {}

    public function sliceOf(TrafficVisit $visit): Slice
    {
        return new Slice(
            $visit->game_id,
            $visit->source_id,
            $visit->source_id === null ? $visit->channel->value : null,
            $visit->device->value,
            $visit->country_group,
        );
    }

    /** @return array{value: BigDecimal, basis: TrafficValueBasis, chance: float} */
    public function step(TrafficVisit $visit, string $step): array
    {
        return $this->worthOf($visit)->step($step, $this->pricesOf($visit), (int) $visit->worth_percent, (bool) $visit->known, $this->worth->manualValues($visit->game_id)[$step] ?? null);
    }

    /**
     * What a goal the visit brought is worth: its price in the visit's own
     * set, times its group's share — nothing of a known visitor's. Null when
     * the set gives it none.
     *
     * @return array{value: BigDecimal, basis: TrafficValueBasis}|null
     */
    public function goal(TrafficVisit $visit, int $goalId): ?array
    {
        $prices = $this->pricesOf($visit);
        $builtIn = Funnel::query()->whereKey($goalId)->value('built_in');
        $price = match ($builtIn instanceof BuiltInGoal ? $builtIn->price() : null) {
            'account_price' => $prices->accountPrice,
            'post_bonus' => $prices->postBonus,
            'returned_bonus' => $prices->returnedBonus,
            default => $this->pricesOfGoals($visit, [$goalId])[$goalId] ?? null,
        };

        return $price === null ? null : [
            'value' => $visit->known ? BigDecimal::zero() : TrafficMoney::of($price)->multipliedBy((int) $visit->worth_percent)->dividedBy(100, TrafficMoney::SCALE, RoundingMode::HalfUp),
            'basis' => TrafficValueBasis::Outcome,
        ];
    }

    /** @return array{real: string, expected: string} */
    public function values(TrafficVisit $visit, CarbonImmutable $now): array
    {
        $worth = $this->worthOf($visit);
        $prices = $this->pricesOf($visit);
        $manual = $this->worth->manualValues($visit->game_id);
        $reached = [];

        foreach ($this->reachedSteps($visit) as $step) {
            $reached[$step] = $worth->step($step, $prices, (int) $visit->worth_percent, false, $manual[$step] ?? null);
        }

        $curve = $this->worth->curve($worth->run);

        if ($worth->goals !== null) {
            return GoalVisitValue::of($visit, $worth->slice, $worth->goals, $prices, $this->pricesOfGoals($visit, $this->broughtBy($visit)), self::signedIn($visit), $reached, $worth->tables, $curve, $now);
        }

        return VisitValue::of(
            (bool) $visit->known,
            self::signedIn($visit),
            $visit->arrived_at,
            $visit->holds_until,
            $visit->account_at,
            $visit->signup_at,
            $visit->post_published_at !== null,
            $visit->returned_at !== null,
            array_values($reached),
            $prices,
            $visit->source_id,
            (int) $visit->worth_percent,
            $worth->table->of($worth->slice, 'post_bonus')['chance'],
            $worth->table->of($worth->slice, 'returned_bonus')['chance'],
            $curve,
            $now,
        );
    }

    /** The best a step the visit reached is worth — the account's worth, once it has one; a sign-in's, once it signed in: what {value_total} says. */
    public function best(TrafficVisit $visit): BigDecimal
    {
        return $this->settled($visit)['value'];
    }

    /**
     * The step the visit reached that is worth the most, and its worth: the
     * account, once it has one; the sign-in, once the visitor signed in to an
     * account they already had — a known visitor's, never told to a network,
     * but worth what its `value_real` says. A goal the visit brought already
     * counts in full, and never less than all it brought. What a settled
     * visit tells its network.
     *
     * @return array{value: BigDecimal, basis: TrafficValueBasis, step: string|null}
     */
    public function settled(TrafficVisit $visit): array
    {
        // A visit that signed in after it arrived stays a sign-in, even if an account lands on it later:
        // VisitValue values it so, and what it tells its network must agree.
        $outcome = match (true) {
            self::signedIn($visit) => 'login',
            $visit->account_at !== null => 'account',
            default => null,
        };
        $slice = $this->worthOf($visit);
        $prices = $this->pricesOf($visit);
        $brought = $slice->goals === null ? [] : [...$this->broughtBy($visit), ...self::markedOn($visit, $slice->goals)];

        if ($outcome !== null) {
            $worth = $slice->step($outcome, $prices, (int) $visit->worth_percent, (bool) $visit->known, brought: $brought);

            return $this->atLeastBrought($visit, ['value' => $worth['value'], 'basis' => $worth['basis'], 'step' => $outcome], $brought);
        }

        $best = ['value' => BigDecimal::zero(), 'basis' => TrafficValueBasis::None, 'step' => null];
        // Read once for every step compared, and only for this settling: a later one sees a value set by hand since.
        $manual = $this->worth->manualValues($visit->game_id);

        foreach ($this->reachedSteps($visit) as $step) {
            $worth = $slice->step($step, $prices, (int) $visit->worth_percent, (bool) $visit->known, $manual[$step] ?? null, $brought);

            if ($worth['value']->isGreaterThan($best['value'])) {
                $best = ['value' => $worth['value'], 'basis' => $worth['basis'], 'step' => $step];
            }
        }

        return $this->atLeastBrought($visit, $best, $brought);
    }

    /**
     * A step's worth, or what the visit brought where that is more: by a value
     * set by hand below it, or a goal deleted since.
     *
     * @param  array{value: BigDecimal, basis: TrafficValueBasis, step: string|null}  $worth
     * @param  list<int>  $brought
     * @return array{value: BigDecimal, basis: TrafficValueBasis, step: string|null}
     */
    private function atLeastBrought(TrafficVisit $visit, array $worth, array $brought): array
    {
        if ($brought === [] || $visit->known) {
            return $worth;
        }

        $earned = GoalVisitValue::earned($visit, $this->pricesOf($visit), $this->pricesOfGoals($visit, $brought));

        return $earned->isGreaterThan($worth['value']) ? [...$worth, 'value' => $earned, 'basis' => TrafficValueBasis::Outcome] : $worth;
    }

    /** Whether the visitor turned out to have an account and signed in to it after arriving, rather than being known as they came. */
    private static function signedIn(TrafficVisit $visit): bool
    {
        return $visit->known_reason === TrafficKnownReason::Login && $visit->login_at !== null;
    }

    /** @return list<string> the steps before an account the visit reached */
    private function reachedSteps(TrafficVisit $visit): array
    {
        $steps = [];

        foreach ([TrafficEvent::Opened, TrafficEvent::Started, TrafficEvent::Completed, TrafficEvent::Email, TrafficEvent::Shared, TrafficEvent::Replayed,
            TrafficEvent::NextGame, TrafficEvent::Page, TrafficEvent::Feed, TrafficEvent::PostOpened, TrafficEvent::PostVoted, TrafficEvent::PostRated,
            TrafficEvent::FeedVoted, TrafficEvent::Signup] as $event) {
            if ($visit->getAttribute($event->column()) !== null) {
                $steps[] = $event->value;
            }
        }

        $rounds = $this->roundsOf($visit->version_id);

        // Every round answered on the way, not the last alone: an earlier one may be worth more, by hand or by its chance.
        // The last round of the game is its finish, reached as completed.
        for ($round = 1; $round <= min((int) $visit->rounds_answered, $rounds - 1); $round++) {
            $steps[] = 'round_'.$round;
        }

        return $steps;
    }

    private function roundsOf(?int $versionId): int
    {
        if ($versionId === null) {
            return 0;
        }

        return $this->rounds[$versionId] ??= (int) GameVersion::query()->whereKey($versionId)->value('round_count');
    }

    /** @return list<int> the goals recorded of the visit */
    private function broughtBy(TrafficVisit $visit): array
    {
        return TrafficVisitGoal::query()->where('visit_id', $visit->id)->pluck('goal_id')->all();
    }

    /**
     * The goals the visit's own marks tell it brought besides an account: the
     * account's first post, and its return.
     *
     * @param  list<PricedGoal>  $goals
     * @return list<int>
     */
    private static function markedOn(TrafficVisit $visit, array $goals): array
    {
        $marked = array_filter($goals, fn (PricedGoal $goal): bool => $visit->account_at !== null && match ($goal->goal->built_in?->price()) {
            'post_bonus' => $visit->post_published_at !== null,
            'returned_bonus' => $visit->returned_at !== null,
            default => false,
        });

        return array_values(array_map(fn (PricedGoal $goal): int => $goal->goal->id, $marked));
    }

    /**
     * @param  list<int>  $goals
     * @return array<int, string> the price of each in the visit's own set
     */
    private function pricesOfGoals(TrafficVisit $visit, array $goals): array
    {
        return array_intersect_key($this->setOf($visit)->goalPrices(), array_flip($goals));
    }

    private function setOf(TrafficVisit $visit): TrafficPriceSet
    {
        return $this->sets[(int) $visit->price_set_id] ??= $this->worth->set((int) $visit->price_set_id);
    }

    private function pricesOf(TrafficVisit $visit): WorthPrices
    {
        return $this->setOf($visit)->worth()->forSource($visit->source_id);
    }

    private function worthOf(TrafficVisit $visit): SliceWorth
    {
        $set = $this->setOf($visit);
        $slice = $this->sliceOf($visit);

        // The goals are a set's own; the chances of an account, every set's.
        return $this->slices[($set->countsByGoals() ? $set->id : '').'@'.$slice->key()] ??= $this->sliceWorth->ofRuns($set, $slice, $set->countsByGoals() ? $this->goalRun() : null, $this->run(...));
    }

    private function run(): ?TrafficChanceRun
    {
        if (! $this->runRead) {
            $this->run = $this->worth->lastRun();
            $this->runRead = true;
        }

        return $this->run;
    }

    private function goalRun(): ?TrafficChanceRun
    {
        if (! $this->goalRunRead) {
            $this->goalRun = $this->sliceWorth->lastGoalRun();
            $this->goalRunRead = true;
        }

        return $this->goalRun;
    }
}
