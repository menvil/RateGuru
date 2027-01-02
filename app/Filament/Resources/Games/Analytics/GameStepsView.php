<?php

namespace App\Filament\Resources\Games\Analytics;

use App\Enums\AfterResult;
use App\Models\GameVersion;
use App\Queries\Games\GameMetricsQuery;
use App\Support\Analytics\Funnels\FunnelReport;
use App\Support\Games\Analytics\GameFunnel;
use App\Support\Games\Analytics\GameMetricsScope;
use App\Support\Traffic\Reports\TwoProportionTest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * How far the plays of a game's versions got, beside each other, and what
 * each did first after its result — for its analytics (GameAnalyticsView), of
 * the same window, audience, device and country: of the version chosen, or of
 * those with the most plays. Each version is asked for its own scale
 * (GameVersion::scale()), so versions of 5 and of 7 rounds are compared by the
 * share of the way, or round by round.
 *
 * @phpstan-type Cell array{share: string, count: string, bar: float, change: array{text: string, tone: string}|null}
 * @phpstan-type Row array{key: string, label: string, sub: string|null, cells: list<Cell|null>}
 * @phpstan-type Shown list<array{label: string, sub: string}>
 */
final class GameStepsView
{
    /** How many versions are beside each other at most. */
    public const int VERSIONS = 3;

    public function __construct(private readonly GameMetricsQuery $metrics) {}

    /**
     * @param  Collection<int, GameVersion>  $versions  the game's, by id
     * @param  array<int|string, GameFunnel>  $byVersion  their funnels in the scope
     * @return array{seen: array<int, int>, kept: string, compared: array{versions: Shown, way: list<Row>|null, marks: list<Row>, each: string, note: string}|null, after: array{versions: Shown, rows: list<Row>, note: string}|null}
     */
    public function read(GameMetricsScope $scope, Collection $versions, array $byVersion): array
    {
        $started = collect($byVersion)->map(fn (GameFunnel $funnel): int => $funnel->started)
            ->filter(fn (int $plays, int|string $id): bool => $plays > 0 && $versions->has((int) $id))
            // Of as many plays the latest, as the version Rounds reached is of (GameAnalyticsView::busiest()).
            ->sortByDesc(fn (int $plays, int|string $id): array => [$plays, (int) $versions->get((int) $id)?->number]);
        // The earliest first: what the others are compared with.
        $shown = array_values($versions->only($started->keys()->take(self::VERSIONS)->map(fn (int|string $id): int => (int) $id)->all())->sortBy('number')->all());

        if ($shown === []) {
            return ['seen' => [], 'kept' => self::kept($scope), 'compared' => null, 'after' => null];
        }

        $ids = array_map(fn (GameVersion $version): int => (int) $version->id, $shown);
        $plays = array_map(fn (int $id): int => $started[$id], $ids);
        $seen = $this->metrics->resultsSeen($scope, $ids);
        $left = $started->count() - count($shown);

        return [
            'seen' => $seen,
            'kept' => self::kept($scope),
            'compared' => count($shown) < 2 ? null : $this->compared($shown, $plays, $this->metrics->reachOf($scope, $ids), $seen, self::left($left).self::kept($scope)),
            'after' => $seen === [] ? null : $this->after($shown, $this->metrics->afterResult($scope, $ids, CarbonImmutable::now()), $scope, self::left($left).self::kept($scope)),
        ];
    }

    /**
     * @param  non-empty-list<GameVersion>  $shown
     * @param  list<int>  $plays
     * @param  array<int, array<int, int>>  $reach  by version, by the mark's place from 0
     * @param  array<int, int>  $seen
     * @return array{versions: Shown, way: list<Row>|null, marks: list<Row>, each: string, note: string}
     */
    private function compared(array $shown, array $plays, array $reach, array $seen, string $besides): array
    {
        $marks = array_map(fn (GameVersion $version): int => $version->round_count, $shown);
        // Of as long ones the first: its scale names the marks of all.
        $longest = array_reduce($shown, fn (GameVersion $longest, GameVersion $version): GameVersion => $version->round_count > $longest->round_count ? $version : $longest, $shown[0]);
        $halfway = array_map(fn (GameVersion $version): ?int => $version->scale()->halfway($version->round_count), $shown);
        $at = fn (int $index, int $mark): int => $reach[$shown[$index]->id][$mark - 1] ?? 0;
        $named = fn (array $at): string => implode(' · ', array_map(fn (GameVersion $version, int $mark): string => $version->scale()->mark($mark), $shown, $at));
        $row = fn (string $key, string $label, ?string $sub, callable $got): array => [
            'key' => $key, 'label' => $label, 'sub' => $sub,
            'cells' => self::cells(array_map(fn (int $index): ?int => $got($index), array_keys($shown)), $plays),
        ];
        $first = $row('started', 'Started', null, fn (int $index): int => $plays[$index]);
        $last = $row('result', 'Got to the result', null, fn (int $index): int => $seen[$shown[$index]->id] ?? 0);

        return [
            'versions' => array_map(fn (GameVersion $version, int $played): array => [
                'label' => $version->label(),
                'sub' => $version->scale()->marks($version->round_count).' · '.number_format($played).' started',
            ], $shown, $plays),
            // Without a halfway there is no share of the way: such are compared mark by mark alone.
            'way' => in_array(null, $halfway, true) ? null : [
                $first,
                $row('halfway', 'Halfway', $named($halfway), fn (int $index): int => $at($index, (int) $halfway[$index])),
                $row('last', 'To the end', $named($marks), fn (int $index): int => $at($index, $marks[$index])),
                $last,
            ],
            'marks' => [
                $first,
                ...array_map(fn (int $mark): array => $row('mark-'.$mark, $longest->scale()->mark($mark), null, fn (int $index): ?int => $mark > $marks[$index] ? null : $at($index, $mark)), range(1, max(1, ...$marks))),
                $last,
            ],
            'each' => $shown[0]->scale()->each(),
            'note' => 'Of the plays each version began in this period, how many got so far. '.self::difference($shown[0], 'coloured').$besides,
        ];
    }

    /**
     * @param  list<GameVersion>  $shown
     * @param  array<int, array<string, int>>  $did
     * @return array{versions: Shown, rows: list<Row>, note: string}|null none of them long enough ago to tell
     */
    private function after(array $shown, array $did, GameMetricsScope $scope, string $besides): ?array
    {
        $seen = array_map(fn (GameVersion $version): int => array_sum($did[$version->id] ?? []), $shown);

        if (array_sum($seen) === 0) {
            return null;
        }

        $byThemselves = array_map(fn (GameVersion $version): string => $version->label(), array_filter($shown, fn (GameVersion $version): bool => $version->opensPostByItself($scope->audience)));
        $notes = [
            AfterResult::Post->value => $byThemselves === [] ? null : implode(', ', $byThemselves).(count($byThemselves) === 1 ? ' opens' : ' open').' it by itself',
            AfterResult::Left->value => 'None of these for half an hour',
        ];
        $rows = [];

        foreach (AfterResult::cases() as $act) {
            $counts = array_map(fn (GameVersion $version): int => $did[$version->id][$act->value] ?? 0, $shown);

            if ($act === AfterResult::Left || array_sum($counts) > 0) {
                $rows[] = ['key' => $act->value, 'label' => $act->label(), 'sub' => $notes[$act->value] ?? null, 'cells' => self::cells($counts, $seen)];
            }
        }

        return [
            'versions' => array_map(fn (GameVersion $version, int $of): array => ['label' => $version->label(), 'sub' => number_format($of).' '.str('play')->plural($of)], $shown, $seen),
            'rows' => $rows,
            'note' => 'The first thing each play did once it got to its result, of those that did over half an hour ago: together they are 100%.'
                .(count($shown) === 1 ? '' : ' '.self::difference($shown[0], 'in bold')).$besides,
        ];
    }

    private static function difference(GameVersion $first, string $marked): string
    {
        return 'The difference is from '.$first->label().', in percentage points, and '.$marked.' once it is unlikely to be chance; versions are a fair comparison only inside one traffic period.';
    }

    /** What a play did is kept for less long than the play. */
    private static function kept(GameMetricsScope $scope): string
    {
        $days = (int) config('games.retention_days.events');

        return $scope->from->greaterThanOrEqualTo(CarbonImmutable::now()->subDays($days)) ? '' : ' Results are kept for '.$days.' days: of plays longer ago only the rounds are known.';
    }

    private static function left(int $versions): string
    {
        return $versions === 0 ? '' : ' These are the '.self::VERSIONS.' versions with the most plays here; choose another above to see it alone.';
    }

    /**
     * @param  list<int|null>  $counts  of each version; null where it has nothing of the kind
     * @param  list<int>  $of
     * @return list<Cell|null>
     */
    private static function cells(array $counts, array $of): array
    {
        $share = fn (int $index): ?float => $counts[$index] === null || $of[$index] === 0 ? null : min(1.0, $counts[$index] / $of[$index]);

        return array_map(function (int $index) use ($counts, $of, $share): ?array {
            if ($counts[$index] === null) {
                return null;
            }

            // Nothing to compare where one of the two has no share, nor where everyone began.
            $none = $index === 0 || $share($index) === null || $share(0) === null || $counts[$index] === $of[$index] && $counts[0] === $of[0];
            $change = $none ? null : FunnelReport::points($share($index), $share(0));
            $sure = $change !== null && TwoProportionTest::differ($of[$index], $counts[$index], $of[0], $counts[0]);

            return [
                'share' => $share($index) === null ? FunnelReport::NONE : number_format(100 * $share($index), 1).'%',
                'count' => number_format($counts[$index]),
                'bar' => round(100 * ($share($index) ?? 0), 2),
                'change' => $change === null ? null : ['text' => $change['text'], 'tone' => $sure ? $change['tone'] : ''],
            ];
        }, array_keys($counts));
    }
}
