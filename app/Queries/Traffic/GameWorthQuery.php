<?php

namespace App\Queries\Traffic;

use App\Enums\TrafficStepValueMode;
use App\Enums\TrafficValueBasis;
use App\Models\Game;
use App\Models\GameContentSet;
use App\Models\TrafficPriceSet;
use App\Models\TrafficStepChance;
use App\Support\Traffic\Worth\GoalWorth;
use App\Support\Traffic\Worth\Slice;
use App\Support\Traffic\Worth\TrafficStep;
use App\Support\Traffic\Worth\WorthPrices;
use Brick\Math\BigDecimal;

/**
 * What each step of a game is worth in a slice of its traffic — a source or
 * a channel, a device, a country group, each of them or none — as the flow
 * editor and the game's Value tab show it: the worth in force, the worth the
 * traffic works out, the chance of an account, how many reached the step,
 * whether the slice stands on its own accounts or leans on the one above,
 * and the value set by hand; with what an account brings there — at a paid
 * source's own account price when it has one, at the site's for an unpaid
 * channel, and for every source at once at the sources' prices mixed as the
 * slice's accounts came from them. Counted by accounts or by the goals with
 * a price, as the prices in force are (SliceWorthQuery).
 *
 * @phpstan-import-type Part from GoalWorth
 */
final class GameWorthQuery
{
    public function __construct(private readonly TrafficWorthQuery $worth, private readonly SliceWorthQuery $slices) {}

    /** How many rounds a game's steps are laid out for: its longest version, else its first content set. */
    public function rounds(Game $game): int
    {
        return $this->roundsOf([(int) $game->id])[(int) $game->id];
    }

    /**
     * The same of several games, all of them read at once.
     *
     * @param  list<int>  $gameIds
     * @return array<int, int> by game, each of those given
     */
    public function roundsOf(array $gameIds): array
    {
        if ($gameIds === []) {
            return [];
        }

        $rounds = Game::query()->whereKey($gameIds)->withMax('versions', 'round_count')->get('id')
            ->mapWithKeys(fn (Game $game): array => [(int) $game->id => (int) $game->getAttribute('versions_max_round_count')])->filter();
        $unpublished = array_values(array_diff($gameIds, $rounds->keys()->all()));
        $sets = $unpublished === [] ? [] : GameContentSet::query()->whereIn('game_id', $unpublished)->whereNull('archived_at')
            ->withCount('rounds')->orderBy('position')->orderBy('id')->get()
            ->unique('game_id')->mapWithKeys(fn (GameContentSet $set): array => [(int) $set->game_id => (int) $set->getAttribute('rounds_count')])->all();

        return array_map(fn (int $count): int => max(1, $count), $rounds->all() + $sets + array_fill_keys($gameIds, 0));
    }

    /** What a new visitor who opens the game is worth, every source, device and country; null before any working-out. */
    public function visitor(Game $game): ?BigDecimal
    {
        $slice = new Slice((int) $game->id);
        $set = TrafficPriceSet::current();
        $worth = $this->slices->of($set, $slice);

        if ($worth->run === null) {
            return null;
        }

        $prices = $this->worth->pricesFor($set->worth(), $worth->run, $slice);

        // At the country groups' shares as the game's visitors spread over them, as the tab's own steps count it.
        return $worth->step('opened', $prices, $this->worth->percent($worth->run, $slice, $set), manual: $this->worth->manualValues((int) $game->id)['opened'] ?? null)['value'];
    }

    /**
     * @return array{
     *     steps: array<string, array{value: BigDecimal, worked: BigDecimal, basis: TrafficValueBasis, chance: float, thin: bool, reached: float|null, manual: array{value: string, mode: TrafficStepValueMode}|null}>,
     *     accounts: int,
     *     visitors: int,
     *     thin: bool,
     *     stands: string|null,
     *     worked: bool,
     *     percent: int,
     *     account: BigDecimal,
     *     postRate: float,
     *     returnRate: float,
     *     prices: WorthPrices,
     *     priced: 'site'|'own'|'mix',
     *     goals: list<Part>|null,
     * }
     */
    public function slice(Game $game, int $rounds, ?int $sourceId = null, ?string $channel = null, ?string $device = null, ?string $group = null): array
    {
        $slice = new Slice((int) $game->id, $sourceId, $sourceId === null ? $channel : null, $device, $group);
        $set = TrafficPriceSet::current();
        $worth = $this->slices->of($set, $slice);
        $run = $worth->run;
        $prices = $this->worth->pricesFor($set->worth(), $run, $slice);
        $percent = $this->worth->percent($run, $slice, $set);
        $manual = $this->worth->manualValues((int) $game->id);
        $own = $run === null ? collect() : TrafficStepChance::query()->where('run_id', $run->id)->where('slice_key', $slice->key())->get(['step', 'visitors', 'slice_accounts', 'stands_on'])->keyBy('step');
        $opened = (int) ($own['opened']->visitors ?? 0);
        $steps = [];

        foreach (TrafficStep::all($rounds) as $step) {
            $now = $worth->step($step, $prices, $percent, manual: $manual[$step] ?? null);
            $worked = isset($manual[$step]) ? $worth->step($step, $prices, $percent)['value'] : $now['value'];
            $steps[$step] = [
                'value' => $now['value'],
                'worked' => $worked,
                'basis' => $now['basis'],
                'chance' => $now['chance'],
                'thin' => $worth->isThin($step),
                'reached' => $opened > 0 && isset($own[$step]) ? min(1.0, (int) $own[$step]->visitors / $opened) : null,
                'manual' => in_array($step, ['account', 'login'], true) ? null : $manual[$step] ?? null,
            ];
        }

        // How often accounts post and come back: no part of the worth by goals, each of which has a chance of its own.
        $postRate = $worth->table->of($slice, 'post_bonus')['chance'];
        $returnRate = $worth->table->of($slice, 'returned_bonus')['chance'];
        $accounts = (int) ($own['opened']->slice_accounts ?? 0);
        $stands = (string) ($own['opened']->stands_on ?? '');

        return [
            'steps' => $steps,
            'accounts' => $accounts,
            'visitors' => $opened,
            'thin' => $accounts < 30,
            'stands' => $stands === '' || $stands === $slice->key() ? null : $stands,
            'worked' => ! $worth->isEmpty(),
            'percent' => $percent,
            'account' => $worth->account($prices, $percent),
            'postRate' => $postRate,
            'returnRate' => $returnRate,
            'prices' => $prices,
            // Whose account price it is: the site's, the source's own, or the sources' mixed.
            'priced' => match (true) {
                $set->worth()->hasOwnAccountPrice($sourceId) => 'own',
                // Mixed when a source with its own price brought accounts here, whatever the mix averages out to.
                $sourceId === null && $slice->channel === null && array_sum($this->worth->ownPriceAccounts($set->worth(), $run, $slice)[0]) > 0 => 'mix',
                default => 'site',
            },
            // What each goal adds to an account, where the worth counts by goals.
            'goals' => $worth->accountParts($prices, $percent),
        ];
    }
}
