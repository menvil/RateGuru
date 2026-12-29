<?php

namespace App\Filament\Pages\TrafficSources;

use App\Enums\TrafficDimension;
use App\Filament\Pages\Analytics\AnalyticsReadCache;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Queries\Analytics\FunnelQuery;
use App\Queries\Traffic\TrafficReportQuery;
use App\Queries\Traffic\TrafficSpendQuery;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelFigures;
use App\Support\Traffic\Money\TrafficMoney;
use App\Support\Traffic\Reports\TrafficReportFilter;
use Carbon\CarbonImmutable;
use Closure;
use RuntimeException;

/**
 * What Campaigns by goal reads: the visits and the spend of each campaign and
 * of each banner or link, as the tab's other tables count them, and how many
 * of the people each brought entered a goal and reached it. Each is kept for
 * a few minutes once read (AnalyticsReadCache), by what it depends on — a
 * goal by what it counts, so two that count the same are counted once.
 *
 * Every row goes by one name: `c{id}` for a campaign, `s{id}` for a source
 * bought with no campaigns.
 *
 * @phpstan-type Clicks array{visits: int, spend: string}
 * @phpstan-type Reached array{entered: int, reached: int, enteredOver: int, reachedOver: int, open: int}
 */
final readonly class CampaignGoalReadings
{
    private const string CLICKS = 'campaign-clicks';

    private const string GOAL = 'campaign-goal';

    public function __construct(
        private TrafficReportQuery $reports,
        private TrafficSpendQuery $spend,
        private FunnelQuery $funnels,
        private AnalyticsRollupGate $gate,
        private AnalyticsReadCache $cache,
    ) {}

    /**
     * The visits and the spend of every row.
     *
     * @param  bool  $count  read now unless they are kept; false asks for what is kept alone
     * @param  CarbonImmutable|null  $since  those kept count only if they were read then or later
     * @return array{rows: array<string, Clicks>, at: string}|null
     */
    public function clicks(TrafficReportFilter $filter, bool $count, ?CarbonImmutable $since = null): ?array
    {
        /** @var array{rows: array<string, Clicks>, at: string}|null */
        return $this->reading(self::CLICKS, ['days' => [$filter->fromDay, $filter->toDay], 'where' => $filter->where], $count, $since, fn (): array => $this->countClicks($filter));
    }

    /**
     * How many entered a goal by a visit of each row, and reached it. Not
     * read while the steps of the visits can't be.
     *
     * @param  bool  $count  counted now unless they are kept; false asks for what is kept alone
     * @param  CarbonImmutable|null  $since  those kept count only if they were read then or later
     * @return array{rows: array<string, Reached>, at: string}|null
     */
    public function goal(FunnelDefinition $goal, AnalyticsPeriod $period, bool $count, ?CarbonImmutable $since = null): ?array
    {
        /** @var array{rows: array<string, Reached>, at: string}|null */
        return $this->reading(self::GOAL, ['counts' => $goal->toArray(), 'days' => [$period->fromDay, $period->toDay]], $count && $this->gate->readsMoments(), $since, function () use ($goal, $period): array {
            $rows = [];

            foreach ($this->funnels->byPaidCampaign($goal, $period) ?? throw new RuntimeException('The steps of the visits stopped being read while a goal was counted.') as $paid) {
                $row = self::row($paid['source'], $paid['campaign']);
                $reached = self::reached($paid['figures']);
                // A banner's visits may be of several campaigns of its own link; nobody is counted in two of them.
                $rows[$row] = isset($rows[$row]) ? self::added($rows[$row], $reached) : $reached;
            }

            return $rows;
        });
    }

    /** What a campaign, or a source bought with none, goes by. */
    public static function row(int $sourceId, ?int $campaignId): string
    {
        return $campaignId === null ? 's'.$sourceId : 'c'.$campaignId;
    }

    /** @return array<string, Clicks> */
    private function countClicks(TrafficReportFilter $filter): array
    {
        $rows = $unshared = [];

        foreach ($this->reports->byCampaign($filter) as $campaignId => $figures) {
            $rows['c'.$campaignId] = ['visits' => $figures->visits, 'spend' => TrafficMoney::stored($figures->spend)];
        }

        // A price agreed up front is paid on days nobody came too.
        foreach ($this->spend->unallocated($filter->fromDay, $filter->toDay) as $day) {
            $unshared[$day['source_id']] = ($unshared[$day['source_id']] ?? TrafficMoney::of(null))->plus(TrafficMoney::of($day['amount']));
        }

        foreach ($this->reports->level($filter, TrafficDimension::Source) as ['keys' => $keys, 'figures' => $figures]) {
            if ($keys['source_id'] !== null) {
                $source = (int) $keys['source_id'];
                $rows['s'.$source] = ['visits' => $figures->visits, 'spend' => TrafficMoney::stored(TrafficMoney::of($figures->spend)->plus($unshared[$source] ?? TrafficMoney::of(null)))];
                unset($unshared[$source]);
            }
        }

        foreach ($unshared as $source => $spend) {
            $rows['s'.$source] = ['visits' => 0, 'spend' => TrafficMoney::stored($spend)];
        }

        return $rows;
    }

    /**
     * @param  Reached  $these
     * @param  Reached  $those
     * @return Reached
     */
    private static function added(array $these, array $those): array
    {
        return [
            'entered' => $these['entered'] + $those['entered'],
            'reached' => $these['reached'] + $those['reached'],
            'enteredOver' => $these['enteredOver'] + $those['enteredOver'],
            'reachedOver' => $these['reachedOver'] + $those['reachedOver'],
            'open' => $these['open'] + $those['open'],
        ];
    }

    /** @return Reached */
    private static function reached(FunnelFigures $figures): array
    {
        $last = count($figures->people) - 1;

        return ['entered' => $figures->people[0], 'reached' => $figures->people[$last], 'enteredOver' => $figures->settled[0], 'reachedOver' => $figures->settled[$last], 'open' => $figures->open];
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  Closure(): array<array-key, mixed>  $read
     * @return array{rows: array<array-key, mixed>, at: string}|null
     */
    private function reading(string $name, array $state, bool $count, ?CarbonImmutable $since, Closure $read): ?array
    {
        $kept = $this->cache->find($name, $state);

        if ($kept === null || ($since !== null && $kept['readAt']->lessThan($since))) {
            $kept = $count ? $this->cache->remember($name, $state, $since !== null, $read) : null;
        }

        return $kept === null ? null : ['rows' => $kept['data'], 'at' => $kept['readAt']->toIso8601String()];
    }
}
