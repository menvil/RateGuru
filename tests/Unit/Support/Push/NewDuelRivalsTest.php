<?php

use App\Support\Games\Snapshot\SnapshotDuel;
use App\Support\Push\NewDuelRivals;

/*
 * What a version's Duel brings that an earlier one didn't
 * (docs/architecture/push.md, "Duel pushes"): a rival on the ladder for the
 * first time, or on rounds of pictures they weren't fought on before. A round
 * counts by its pictures, not by its row.
 */

/** @param  array<string, list<list<int>>>  $sets  each set's rounds, each round its posts */
function duelOf(array $sets, array $rungs): SnapshotDuel
{
    return SnapshotDuel::fromArray([
        'sets' => array_map(fn (string $key, array $rounds): array => [
            'key' => $key,
            'rounds' => array_map(fn (array $posts, int $index): array => [
                'key' => 'r'.(100 + $index),
                'mode' => 'crowd',
                'scored' => true,
                'options' => array_map(fn (int $post, int $position): array => ['position' => $position, 'source' => 'post', 'post_id' => $post], $posts, array_keys($posts)),
            ], $rounds, array_keys($rounds)),
        ], array_keys($sets), $sets),
        'rungs' => array_map(fn (array $rung): array => [...$rung, 'target' => 1], $rungs),
    ]);
}

it('names a rival fought on a round whose post was swapped, and not one on the same pictures renumbered', function () {
    $alex = ['persona' => 7, 'name' => 'alex', 'set' => 'A'];
    $before = duelOf(['A' => [[1, 2], [3, 4]]], [$alex]);

    expect(NewDuelRivals::of($before, duelOf(['A' => [[1, 2], [3, 5]]], [$alex])))->toBe([['persona' => 7, 'handle' => '@alex', 'set' => 'A']])
        ->and(NewDuelRivals::of($before, duelOf(['A' => [[4, 3], [2, 1]]], [$alex])))->toBe([])
        ->and(NewDuelRivals::of(null, $before))->toBe([['persona' => 7, 'handle' => '@alex', 'set' => 'A']]);
});
