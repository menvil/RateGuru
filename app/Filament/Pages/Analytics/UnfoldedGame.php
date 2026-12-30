<?php

namespace App\Filament\Pages\Analytics;

use App\Filament\Resources\Games\GameResource;
use App\Models\Game;
use App\Models\GameVersion;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelReport;
use App\Support\Analytics\Funnels\PlaysInside;

/**
 * A step of a funnel that starts a game, unfolded on its screen
 * (FunnelScreen): which games and versions its people started, and the way of
 * one of them, mark by mark of its own scale (GameVersion::scale()) — how
 * many of those people got to each, how many are lost there, and where most
 * are. The one looked at is the one chosen, or the one most of them started.
 *
 * @phpstan-type Option array{value: string, label: string}
 * @phpstan-type Row array{key: string, label: string, people: string, width: float, share: string, lost: string|null, most: bool}
 */
final readonly class UnfoldedGame
{
    /**
     * @param  int  $fewest  of how many people a share is told at least
     * @return array{game: string, games: list<Option>, version: string, versions: list<Option>, about: string, rows: list<Row>, href: string|null}|null none of the versions they started is there any more, or nobody started one
     */
    public static function read(PlaysInside $plays, ?int $chosen, AnalyticsPeriod $period, int $fewest): ?array
    {
        $versions = GameVersion::query()->whereKey(array_column($plays->versions(), 'version'))->get(['id', 'game_id', 'number', 'round_count'])->keyBy('id');
        $started = array_values(array_filter($plays->versions(), fn (array $one): bool => $versions->has($one['version'])));

        if ($started === []) {
            return null;
        }

        $one = array_find($started, fn (array $version): bool => $version['version'] === $chosen) ?? $started[0];
        $version = GameVersion::query()->findOrFail($one['version']);
        $names = Game::query()->whereKey(array_column($started, 'game'))->pluck('internal_name', 'id');
        $games = [];

        // Each by the version most of its people started: choosing the game shows that one.
        foreach ($started as ['game' => $game, 'version' => $id]) {
            $games[$game] ??= ['value' => (string) $id, 'label' => (string) $names->get($game)];
        }

        $same = array_values(array_filter($started, fn (array $other): bool => $other['game'] === $one['game']));
        usort($same, fn (array $first, array $second): int => $versions[$second['version']]->number <=> $versions[$first['version']]->number);
        $reached = $plays->reached($one['version'], $version->round_count);

        return [
            'game' => $games[$one['game']]['value'],
            'games' => array_values($games),
            'version' => (string) $one['version'],
            'versions' => array_map(fn (array $other): array => ['value' => (string) $other['version'], 'label' => $versions[$other['version']]->label().' · '.$version->scale()->marks($versions[$other['version']]->round_count)], $same),
            'about' => self::about($reached['started'], $plays->people()),
            'rows' => self::rows($version, $reached, $fewest),
            'href' => GameResource::canAccess() ? GameResource::getUrl('analytics', ['record' => $one['game'], 'version' => $one['version'], ...($period->isCustom() ? ['from' => $period->fromDay, 'to' => $period->toDay] : ['period' => $period->preset])]) : null,
        ];
    }

    private static function about(int $started, int $people): string
    {
        return 'The same people, followed through this version’s own rounds: '.match (true) {
            $started === $people && $people === 1 => 'the one person at this step.',
            $started === $people => 'all '.number_format($people).' at this step.',
            default => number_format($started).' of the '.number_format($people).' at this step; the rest count in another version or game, the one they got furthest in.',
        };
    }

    /**
     * @param  array{started: int, marks: array<int, int>, result: int}  $reached
     * @return list<Row>
     */
    private static function rows(GameVersion $version, array $reached, int $fewest): array
    {
        $way = ['started' => ['Started', $reached['started']]];

        foreach ($reached['marks'] as $mark => $people) {
            $way['mark-'.$mark] = [$version->scale()->mark($mark), $people];
        }

        $way['result'] = ['Got to the result', $reached['result']];
        $lost = [];
        $before = $reached['started'];

        foreach ($way as $key => [, $people]) {
            // More can have got to a round than to the one before it, going on with a play begun earlier.
            $lost[$key] = max(0, $before - $people);
            $before = $people;
        }

        // The first of as many; of too few people it would be one of them who left.
        $most = $reached['started'] >= $fewest && max($lost) > 0 ? array_search(max($lost), $lost, true) : null;
        $share = fn (int $people): float => $reached['started'] === 0 ? 0.0 : 100 * $people / $reached['started'];

        return array_map(fn (string $key): array => [
            'key' => $key,
            'label' => $way[$key][0],
            'people' => number_format($way[$key][1]),
            'width' => round($share($way[$key][1]), 2),
            'share' => $reached['started'] < max(1, $fewest) ? FunnelReport::NONE : number_format($share($way[$key][1]), 1).'%',
            'lost' => $lost[$key] === 0 ? null : '−'.number_format($lost[$key]),
            'most' => $key === $most,
        ], array_keys($way));
    }
}
