<?php

namespace App\Filament\Pages\Analytics;

use App\Enums\AnalyticsDimension;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Queries\Analytics\FunnelQuery;
use App\Queries\Analytics\FunnelSpendQuery;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelAudience;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelFigures;
use Carbon\CarbonImmutable;
use Closure;
use RuntimeException;

/**
 * The figures of a funnel in a period, in the one before it and split by who
 * entered, and what those people cost, each kept for a few minutes once read
 * (AnalyticsReadCache): by what the funnel counts and the days, not by the
 * funnel, so an editor's preview and the list, or two funnels that count the
 * same, read them once. Counting takes seconds on a busy site: whoever shows
 * many asks what is kept first (find()) and reads the rest one at a time
 * (read()).
 *
 * @phpstan-import-type Kept from FunnelFigures
 *
 * @phpstan-type Split array{rows: list<array{value: string|null, figures: Kept}>, rest: Kept|null, others: int, more: bool}
 */
final readonly class FunnelReadings
{
    /** How many values of a split are kept apart, those most people entered with; the others are counted together. */
    public const int VALUES = 20;

    /** How many values are read at most: a split by campaign tags can have any number. */
    private const int MOST_VALUES = 2000;

    private const string FIGURES = 'funnel-figures';

    private const string SPLIT = 'funnel-split';

    private const string SPEND = 'funnel-spend';

    public function __construct(private FunnelQuery $funnels, private FunnelSpendQuery $spend, private AnalyticsRollupGate $gate, private AnalyticsReadCache $cache, private int $most = self::MOST_VALUES) {}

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
        $kept = $of === null ? null : $this->kept(self::FIGURES, self::state($funnel, $of), $since);

        return $kept === null ? null : self::reading($kept);
    }

    /**
     * The figures, counted now unless they are kept; null while the steps of
     * the visits can't be read, and of a period with none before it.
     *
     * @return array{figures: FunnelFigures, readAt: CarbonImmutable}|null
     */
    public function read(FunnelDefinition $funnel, AnalyticsPeriod $period, bool $before = false, ?CarbonImmutable $since = null): ?array
    {
        $of = $before ? $period->previous() : $period;
        $read = $of === null ? null : $this->remember(
            self::FIGURES,
            self::state($funnel, $of),
            $since,
            fn (): array => ($this->funnels->figures($funnel, $of) ?? throw new RuntimeException('The steps of the visits stopped being read while a funnel was counted.'))->toArray(),
        );

        return $read === null ? null : self::reading($read);
    }

    /** @return array{split: Split, readAt: CarbonImmutable}|null the split as it is kept (split()) */
    public function findSplit(FunnelDefinition $funnel, AnalyticsPeriod $period, AnalyticsDimension $by, ?CarbonImmutable $since = null): ?array
    {
        $kept = $this->kept(self::SPLIT, [...self::state($funnel, $period), 'by' => $by->value], $since);

        return $kept === null ? null : self::splitReading($kept);
    }

    /**
     * The figures of each value of a dimension, the most people first, those
     * after the first VALUES counted together: what the visit a person
     * entered on was — of a landing, its kind of page (FunnelAudience::LANDINGS).
     *
     * @return array{split: Split, readAt: CarbonImmutable}|null
     */
    public function split(FunnelDefinition $funnel, AnalyticsPeriod $period, AnalyticsDimension $by, ?CarbonImmutable $since = null): ?array
    {
        $read = $this->remember(self::SPLIT, [...self::state($funnel, $period), 'by' => $by->value], $since, fn (): array => $this->countSplit($funnel, $period, $by));

        return $read === null ? null : self::splitReading($read);
    }

    /** @return array{spend: string|null, estimated: string|null, readAt: CarbonImmutable}|null what is kept of what they cost (spend()) */
    public function findSpend(FunnelAudience $audience, AnalyticsPeriod $period, ?CarbonImmutable $since = null): ?array
    {
        $kept = $this->kept(self::SPEND, self::spendState($audience, $period), $since);

        return $kept === null ? null : self::spendReading($kept);
    }

    /** @return array{spend: string|null, estimated: string|null, readAt: CarbonImmutable}|null what everyone who enters cost; none unless all of them were paid for */
    public function spend(FunnelAudience $audience, AnalyticsPeriod $period, ?CarbonImmutable $since = null): ?array
    {
        $read = $this->remember(self::SPEND, self::spendState($audience, $period), $since, fn (): array => $this->spend->of($audience, $period) ?? []);

        return $read === null ? null : self::spendReading($read);
    }

    /** @return Split */
    private function countSplit(FunnelDefinition $funnel, AnalyticsPeriod $period, AnalyticsDimension $by): array
    {
        $rows = [];
        // Kinds of page are made of the pages themselves, a game's each: all of them are read, as many as the site has.
        $most = $by === AnalyticsDimension::Landing ? PHP_INT_MAX : $this->most;
        $values = $this->funnels->by($funnel, $period, $by, $most);
        $more = count($values) === $most;

        foreach ($values as ['values' => $values, 'figures' => $figures]) {
            $value = array_values($values)[0] ?? null;
            $value = $by === AnalyticsDimension::Landing ? FunnelAudience::landingOf($value === null ? null : (string) $value) : $value;
            $key = $value === null ? '' : 'of '.$value;
            $rows[$key] = ['value' => $value === null ? null : (string) $value, 'figures' => isset($rows[$key]) ? $rows[$key]['figures']->plus($figures) : $figures];
        }

        // Kinds of page are made of several values each: the most people first again.
        usort($rows, fn (array $one, array $other): int => $other['figures']->people[0] <=> $one['figures']->people[0]);
        $others = array_slice($rows, self::VALUES);
        $rest = $others === [] ? null : self::together(array_column($others, 'figures'), $funnel);

        // More values than are read: the others are all who entered but those shown — counted now, as the figures kept may be from before some of these came.
        if ($more) {
            $all = $this->funnels->figures($funnel, $period) ?? throw new RuntimeException('The steps of the visits stopped being read while a funnel was split.');
            $rest = $all->less(self::together(array_column(array_slice($rows, 0, self::VALUES), 'figures'), $funnel));
        }

        return [
            'rows' => array_map(fn (array $row): array => ['value' => $row['value'], 'figures' => $row['figures']->toArray()], array_slice($rows, 0, self::VALUES)),
            'rest' => $rest?->toArray(),
            'others' => count($others),
            'more' => $more,
        ];
    }

    /** @param  list<FunnelFigures>  $figures */
    private static function together(array $figures, FunnelDefinition $funnel): FunnelFigures
    {
        return array_reduce($figures, fn (FunnelFigures $all, FunnelFigures $some): FunnelFigures => $all->plus($some), FunnelFigures::none(count($funnel->steps)));
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array{data: array<array-key, mixed>, readAt: CarbonImmutable}|null
     */
    private function kept(string $name, array $state, ?CarbonImmutable $since): ?array
    {
        $kept = $this->cache->find($name, $state);

        return $kept === null || ($since !== null && $kept['readAt']->lessThan($since)) ? null : $kept;
    }

    /**
     * What is kept, or what is read now; null while there is nothing to read
     * from: no figure to keep for the next one who asks.
     *
     * @param  array<string, mixed>  $state
     * @param  Closure(): array<array-key, mixed>  $read
     * @return array{data: array<array-key, mixed>, readAt: CarbonImmutable}|null
     */
    private function remember(string $name, array $state, ?CarbonImmutable $since, Closure $read): ?array
    {
        $kept = $this->kept($name, $state, $since);

        return $kept ?? ($this->gate->readsMoments() ? $this->cache->remember($name, $state, $since !== null, $read) : null);
    }

    /**
     * @param  array{data: array<array-key, mixed>, readAt: CarbonImmutable}  $kept
     * @return array{figures: FunnelFigures, readAt: CarbonImmutable}
     */
    private static function reading(array $kept): array
    {
        /** @var Kept $figures */
        $figures = $kept['data'];

        return ['figures' => FunnelFigures::fromArray($figures), 'readAt' => $kept['readAt']];
    }

    /**
     * @param  array{data: array<array-key, mixed>, readAt: CarbonImmutable}  $kept
     * @return array{split: Split, readAt: CarbonImmutable}
     */
    private static function splitReading(array $kept): array
    {
        /** @var Split $split */
        $split = $kept['data'];

        return ['split' => $split, 'readAt' => $kept['readAt']];
    }

    /**
     * @param  array{data: array<array-key, mixed>, readAt: CarbonImmutable}  $kept
     * @return array{spend: string|null, estimated: string|null, readAt: CarbonImmutable}
     */
    private static function spendReading(array $kept): array
    {
        $text = fn (string $name): ?string => is_string($kept['data'][$name] ?? null) ? $kept['data'][$name] : null;

        return ['spend' => $text('spend'), 'estimated' => $text('estimated'), 'readAt' => $kept['readAt']];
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

    /** @return array<string, mixed> */
    private static function spendState(FunnelAudience $audience, AnalyticsPeriod $period): array
    {
        return ['who' => $audience->toArray(), 'days' => [$period->fromDay, $period->toDay]];
    }
}
