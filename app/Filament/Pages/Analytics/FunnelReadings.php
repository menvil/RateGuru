<?php

namespace App\Filament\Pages\Analytics;

use App\Queries\Analytics\AnalyticsRollupGate;
use App\Queries\Analytics\FunnelQuery;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelFigures;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * The figures of a funnel in a period, and in the one before it, each kept
 * for a few minutes once read (AnalyticsReadCache): by what the funnel counts
 * and the days, not by the funnel, so an editor's preview and the list, or
 * two funnels that count the same, read them once. Counting takes seconds on
 * a busy site: whoever shows many asks what is kept first (find()) and reads
 * the rest one at a time (read()).
 */
final readonly class FunnelReadings
{
    private const string NAME = 'funnel';

    public function __construct(private FunnelQuery $funnels, private AnalyticsRollupGate $gate, private AnalyticsReadCache $cache) {}

    /**
     * The figures as they are kept.
     *
     * @param  bool  $before  those of the period before
     * @param  CarbonImmutable|null  $since  those kept count only if they were read then or later
     * @return array{figures: FunnelFigures, readAt: CarbonImmutable}|null
     */
    public function find(FunnelDefinition $funnel, AnalyticsPeriod $period, bool $before = false, ?CarbonImmutable $since = null): ?array
    {
        $of = $before ? $period->previous() : $period;
        $kept = $of === null ? null : $this->cache->find(self::NAME, self::state($funnel, $of));

        return $kept === null || ($since !== null && $kept['readAt']->lessThan($since)) ? null : self::reading($kept);
    }

    /**
     * The figures, counted now unless they are kept; null while the steps of
     * the visits can't be read, and of a period with none before it.
     *
     * @return array{figures: FunnelFigures, readAt: CarbonImmutable}|null
     */
    public function read(FunnelDefinition $funnel, AnalyticsPeriod $period, bool $before = false, ?CarbonImmutable $since = null): ?array
    {
        $kept = $this->find($funnel, $period, $before, $since);
        $of = $before ? $period->previous() : $period;

        // Nothing to count from is no figure to keep for the next one who asks.
        if ($kept !== null || $of === null || ! $this->gate->readsMoments()) {
            return $kept;
        }

        return self::reading($this->cache->remember(
            self::NAME,
            self::state($funnel, $of),
            $since !== null,
            fn (): array => ($this->funnels->figures($funnel, $of) ?? throw new RuntimeException('The steps of the visits stopped being read while a funnel was counted.'))->toArray(),
        ));
    }

    /**
     * @param  array{data: array<array-key, mixed>, readAt: CarbonImmutable}  $kept
     * @return array{figures: FunnelFigures, readAt: CarbonImmutable}
     */
    private static function reading(array $kept): array
    {
        /** @var array{people: non-empty-list<int>, settled: non-empty-list<int>, open: int, seconds: list<int|null>} $figures */
        $figures = $kept['data'];

        return ['figures' => FunnelFigures::fromArray($figures), 'readAt' => $kept['readAt']];
    }

    /**
     * What the figures depend on: the days counted themselves, as the same
     * days are compared with other ones by each period that has them — and
     * whether the last of them counts only as far as today has gone.
     *
     * @return array<string, mixed>
     */
    private static function state(FunnelDefinition $funnel, AnalyticsPeriod $of): array
    {
        return ['counts' => $funnel->toArray(), 'days' => [$of->fromDay, $of->toDay], 'soFar' => $of->arrivedBefore !== null];
    }
}
