<?php

namespace App\Filament\Pages\Analytics;

use App\Enums\AnalyticsDimension;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Queries\Analytics\FunnelGamesQuery;
use App\Queries\Analytics\FunnelPeopleQuery;
use App\Queries\Analytics\FunnelQuery;
use App\Queries\Analytics\FunnelSpendQuery;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelAudience;
use App\Support\Analytics\Funnels\FunnelCrowd;
use App\Support\Analytics\Funnels\FunnelCrowdList;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelFigures;
use App\Support\Analytics\Funnels\FunnelSplit;
use App\Support\Analytics\Funnels\PlaysInside;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The figures of a funnel in a period, in the one before it and split by who
 * entered, what those people cost, how far they got in the game a step
 * starts, and who the people of each step are, each kept for a few minutes
 * once read (AnalyticsReadCache): by what the funnel counts and the days, not
 * by the funnel, so an editor's preview and the list, or two funnels that count the
 * same, read them once. Counting takes seconds on a busy site: whoever shows
 * many asks what is kept first (find()) and reads the rest one at a time
 * (read()).
 *
 * @phpstan-import-type Kept from FunnelFigures
 * @phpstan-import-type Counts from FunnelSplit
 * @phpstan-import-type Kept from PlaysInside as Plays
 *
 * @phpstan-type Sources array{sources: array<string, Kept>, rest: Kept, all: Kept}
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

    private const string SOURCES = 'funnel-sources';

    private const string SPEND = 'funnel-spend';

    private const string INSIDE = 'funnel-inside';

    private const string PEOPLE = 'funnel-people';

    private const string CROWD = 'funnel-crowd';

    /** The last time the figures were asked for afresh, by a name of its own: who the people are is kept by it, so it is counted anew as well. */
    private const string REFRESHED = 'funnel-refreshed';

    public function __construct(private FunnelQuery $funnels, private FunnelSpendQuery $spend, private FunnelPeopleQuery $people, private FunnelGamesQuery $games, private AnalyticsRollupGate $gate, private AnalyticsReadCache $cache, private int $most = self::MOST_VALUES) {}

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
        $read = $of === null ? null : $this->remember(self::FIGURES, self::state($funnel, $of), $since, function () use ($funnel, $of, $since): array {
            if ($since !== null) {
                $this->cache->remember(self::REFRESHED, self::state($funnel, $of), true, fn (): array => ['name' => (string) Str::ulid()]);
            }

            return ($this->funnels->figures($funnel, $of) ?? throw self::stopped())->toArray();
        });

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

    /**
     * The figures of each source named — by `of ` and its key —, of the
     * others together, and of all.
     *
     * @param  list<string>  $sources  as AnalyticsSource names them, an empty one for no source recorded
     * @param  bool  $count  counted now unless they are kept; false asks for what is kept alone
     * @return array{figures: Sources, readAt: CarbonImmutable}|null
     */
    public function sources(FunnelDefinition $funnel, AnalyticsPeriod $period, array $sources, bool $count, ?CarbonImmutable $since = null): ?array
    {
        sort($sources);
        $state = [...self::state($funnel, $period), 'sources' => $sources];
        $read = $count ? $this->remember(self::SOURCES, $state, $since, fn (): array => $this->countSources($funnel, $period, $sources)) : $this->kept(self::SOURCES, $state, $since);

        if ($read === null) {
            return null;
        }

        /** @var Sources $figures */
        $figures = $read['data'];

        return ['figures' => $figures, 'readAt' => $read['readAt']];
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

    /** @return array{plays: PlaysInside, readAt: CarbonImmutable}|null what is kept of how far the people of a step got in the game it starts (inside()) */
    public function findInside(FunnelDefinition $funnel, AnalyticsPeriod $period, int $step, ?CarbonImmutable $since = null): ?array
    {
        $kept = $this->kept(self::INSIDE, self::insideState($funnel, $period, $step), $since);

        return $kept === null ? null : self::insideReading($kept);
    }

    /** @return array{plays: PlaysInside, readAt: CarbonImmutable}|null how far the people of a step that starts a game got in it, of every version at once (FunnelGamesQuery) */
    public function inside(FunnelDefinition $funnel, AnalyticsPeriod $period, int $step, ?CarbonImmutable $since = null): ?array
    {
        $read = $this->remember(self::INSIDE, self::insideState($funnel, $period, $step), $since, fn (): array => ($this->games->inside($funnel, $period, $step) ?? throw self::stopped())->toArray());

        return $read === null ? null : self::insideReading($read);
    }

    /**
     * The last time the figures were asked for afresh, as who the people are
     * is kept by it: nobody counted before then is listed beside them. Asked
     * once by whoever shows several of the readings below, so all of them
     * are of the same time.
     */
    public function refreshed(FunnelDefinition $funnel, AnalyticsPeriod $period): string
    {
        return (string) ($this->cache->find(self::REFRESHED, self::state($funnel, $period))['data']['name'] ?? '');
    }

    /**
     * @param  string  $since  refreshed()
     * @return array{people: FunnelSplit, readAt: CarbonImmutable}|null who the people of each step are, as it is kept (people())
     */
    public function findPeople(FunnelDefinition $funnel, AnalyticsPeriod $period, string $since): ?array
    {
        $kept = $this->kept(self::PEOPLE, [...self::state($funnel, $period), 'since' => $since], null);

        return $kept === null ? null : self::peopleReading($kept);
    }

    /** @return array{people: FunnelSplit, readAt: CarbonImmutable}|null who the people of each step are, of every step at once */
    public function people(FunnelDefinition $funnel, AnalyticsPeriod $period, string $since): ?array
    {
        $read = $this->remember(self::PEOPLE, [...self::state($funnel, $period), 'since' => $since], null, fn (): array => ($this->people->split($funnel, $period) ?? throw self::stopped())->toArray());

        return $read === null ? null : self::peopleReading($read);
    }

    /** @return array{crowd: FunnelCrowdList, readAt: CarbonImmutable}|null the list of some of them, as it is kept (crowd()) */
    public function findCrowd(FunnelDefinition $funnel, AnalyticsPeriod $period, FunnelCrowd $crowd, string $since): ?array
    {
        $kept = $this->kept(self::CROWD, [...self::state($funnel, $period), 'since' => $since, 'crowd' => (array) $crowd], null);

        return $kept === null ? null : self::crowdReading($kept);
    }

    /** @return array{crowd: FunnelCrowdList, readAt: CarbonImmutable}|null the list of some of them, whole: any page of it is opened without counting again */
    public function crowd(FunnelDefinition $funnel, AnalyticsPeriod $period, FunnelCrowd $crowd, string $since): ?array
    {
        $read = $this->remember(self::CROWD, [...self::state($funnel, $period), 'since' => $since, 'crowd' => (array) $crowd], null, fn (): array => ($this->people->crowd($funnel, $period, $crowd) ?? throw self::stopped())->toArray());

        return $read === null ? null : self::crowdReading($read);
    }

    private static function stopped(): RuntimeException
    {
        return new RuntimeException('The steps of the visits stopped being read while a funnel was counted.');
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
            $all = $this->funnels->figures($funnel, $period) ?? throw self::stopped();
            $rest = $all->less(self::together(array_column(array_slice($rows, 0, self::VALUES), 'figures'), $funnel));
        }

        return [
            'rows' => array_map(fn (array $row): array => ['value' => $row['value'], 'figures' => $row['figures']->toArray()], array_slice($rows, 0, self::VALUES)),
            'rest' => $rest?->toArray(),
            'others' => count($others),
            'more' => $more,
        ];
    }

    /**
     * @param  list<string>  $sources
     * @return Sources
     */
    private function countSources(FunnelDefinition $funnel, AnalyticsPeriod $period, array $sources): array
    {
        $values = $this->funnels->by($funnel, $period, AnalyticsDimension::Source, $this->most);
        // More sources than are read: all who entered are counted by themselves.
        $all = count($values) < $this->most ? self::together(array_column($values, 'figures'), $funnel) : $this->funnels->figures($funnel, $period) ?? throw self::stopped();
        $named = array_fill_keys(array_map(fn (string $source): string => 'of '.$source, $sources), FunnelFigures::none(count($funnel->steps)));
        $read = [];

        foreach ($values as ['values' => $value, 'figures' => $figures]) {
            $source = 'of '.$value['source_key'];

            if (isset($named[$source])) {
                [$named[$source], $read[$source]] = [$figures, true];
            }
        }

        // Those listed that are too small to be among the ones read: by themselves, everyone still where they were counted.
        $small = count($values) < $this->most ? [] : array_values(array_filter($sources, fn (string $source): bool => ! isset($read['of '.$source])));

        foreach ($small === [] ? [] : $this->funnels->bySources($funnel, $period, array_map(fn (string $source): ?string => $source === '' ? null : $source, $small)) as ['values' => $value, 'figures' => $figures]) {
            $named['of '.$value['source_key']] = $figures;
        }

        return [
            'sources' => array_map(fn (FunnelFigures $figures): array => $figures->toArray(), $named),
            'rest' => $all->less(self::together(array_values($named), $funnel))->toArray(),
            'all' => $all->toArray(),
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
     * @param  array{data: array<array-key, mixed>, readAt: CarbonImmutable}  $kept
     * @return array{plays: PlaysInside, readAt: CarbonImmutable}
     */
    private static function insideReading(array $kept): array
    {
        /** @var Plays $plays */
        $plays = $kept['data'];

        return ['plays' => PlaysInside::fromArray($plays), 'readAt' => $kept['readAt']];
    }

    /**
     * @param  array{data: array<array-key, mixed>, readAt: CarbonImmutable}  $kept
     * @return array{people: FunnelSplit, readAt: CarbonImmutable}
     */
    private static function peopleReading(array $kept): array
    {
        /** @var array{all: Counts, by: array<string, array<string, Counts>>} $people */
        $people = $kept['data'];

        return ['people' => FunnelSplit::fromArray($people), 'readAt' => $kept['readAt']];
    }

    /**
     * @param  array{data: array<array-key, mixed>, readAt: CarbonImmutable}  $kept
     * @return array{crowd: FunnelCrowdList, readAt: CarbonImmutable}
     */
    private static function crowdReading(array $kept): array
    {
        /** @var array{people: string, more: bool} $crowd */
        $crowd = $kept['data'];

        return ['crowd' => FunnelCrowdList::fromArray($crowd), 'readAt' => $kept['readAt']];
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

    /** @return array<string, mixed> the steps after it change nothing of it */
    private static function insideState(FunnelDefinition $funnel, AnalyticsPeriod $period, int $step): array
    {
        return [...self::state($funnel->upTo(max(FunnelDefinition::FEWEST_STEPS, $step)), $period), 'step' => $step];
    }

    /** @return array<string, mixed> */
    private static function spendState(FunnelAudience $audience, AnalyticsPeriod $period): array
    {
        return ['who' => $audience->toArray(), 'days' => [$period->fromDay, $period->toDay]];
    }
}
