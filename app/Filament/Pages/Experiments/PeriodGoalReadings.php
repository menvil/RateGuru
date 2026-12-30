<?php

namespace App\Filament\Pages\Experiments;

use App\Filament\Pages\Analytics\AnalyticsReadCache;
use App\Models\GameTrafficPeriod;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Queries\Analytics\PeriodGoalQuery;
use App\Support\Analytics\Funnels\FunnelDefinition;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * How many of a traffic period's visitors reached a goal, by version, kept for
 * a few minutes once counted (AnalyticsReadCache) — by what the goal counts,
 * so one changed is counted anew.
 *
 * @phpstan-type Reached array{versions: array<int, int>, at: string}
 */
final readonly class PeriodGoalReadings
{
    private const string GOAL = 'period-goal';

    public function __construct(private PeriodGoalQuery $goals, private AnalyticsRollupGate $gate, private AnalyticsReadCache $cache) {}

    /**
     * @param  bool  $count  counted now unless it is kept; false asks for what is kept alone
     * @param  CarbonImmutable|null  $since  what is kept counts only if it was read then or later
     * @return Reached|null null of what isn't kept, or while the steps of the visits can't be read
     */
    public function reached(GameTrafficPeriod $period, FunnelDefinition $goal, bool $count, ?CarbonImmutable $since = null): ?array
    {
        $now = CarbonImmutable::now('UTC');
        $state = ['period' => $period->id, 'counts' => $goal->toArray(), 'to' => ($period->ended_at ?? $now)->utc()->toDateString()];
        $kept = $this->cache->find(self::GOAL, $state);

        if ($kept === null || ($since !== null && $kept['readAt']->lessThan($since))) {
            $kept = $count && $this->gate->readsMoments()
                ? $this->cache->remember(self::GOAL, $state, $since !== null, fn (): array => ['versions' => $this->goals->reached($period, $goal, $now) ?? throw new RuntimeException('The steps of the visits stopped being read while a goal was counted.')])
                : null;
        }

        if ($kept === null) {
            return null;
        }

        /** @var array<int, int> $versions */
        $versions = $kept['data']['versions'];

        return ['versions' => $versions, 'at' => $kept['readAt']->toIso8601String()];
    }
}
