<?php

use App\Support\Games\Snapshot\GameVersionSnapshot;
use App\Support\Games\Snapshot\SnapshotDuel;

/** A schema 3 snapshot: one main round, two Personas' answers, and a Duel of two sets — each round its own posts, one Duel option uploaded. */
function duelSnapshotData(): array
{
    $option = fn (int $position, int $post): array => ['position' => $position, 'source' => 'post', 'post_id' => $post, 'asset_id' => $post + 100, 'label' => [], 'upvotes' => 90, 'downvotes' => 10];
    $upload = fn (int $position, int $asset): array => ['position' => $position, 'source' => 'upload', 'post_id' => null, 'asset_id' => $asset, 'label' => ['en' => 'Mine'], 'upvotes' => 0, 'downvotes' => 0];
    $pair = fn (int $post): array => [$option(0, $post), $option(1, $post + 1)];
    $round = fn (string $key, ?int $answer, array $options, bool $scored = true): array => ['key' => $key, 'question' => ['en' => 'Which?'], 'mode' => 'crowd', 'scored' => $scored, 'show_crowd' => true, 'answer' => $answer, 'options' => $options];
    $profile = fn (string $key, int $min, int $max, ?int $share = null): array => ['key' => $key, 'name' => ['en' => ucfirst($key)], 'min' => $min, 'max' => $max, 'icon' => 'award', 'share_asset_id' => $share];

    return [
        'schema' => 3,
        'game' => ['id' => 1, 'slug' => 'taste', 'mechanic' => 'versus', 'title' => ['en' => 'Taste'], 'description' => [], 'cover_asset_id' => null],
        'scoring' => ['points_per_round' => 1, 'crowd_min_votes' => 10, 'crowd_min_gap' => 0],
        'rounds' => [$round('r1', 0, $pair(40))],
        'profiles' => [$profile('all', 0, 1)],
        'flow' => ['id' => 1, 'name' => 'Result First + Duel', 'steps' => [], 'goal' => 'account'],
        'locales' => ['en'],
        'personas' => [['user_id' => 7, 'picks' => ['r1' => 0]], ['user_id' => 8, 'picks' => ['r1' => 1]]],
        'duel' => [
            'sets' => [
                ['key' => 'c5', 'name' => 'Duel A', 'scoring' => ['points_per_round' => 1, 'crowd_min_votes' => 10, 'crowd_min_gap' => 0],
                    'rounds' => [$round('r50', 0, $pair(50)), $round('r51', 1, $pair(52)), $round('r52', null, [$upload(0, 77), $option(1, 54)], false)],
                    'profiles' => [$profile('wild', 0, 1), $profile('sharp', 2, 2, 99)],
                    'personas' => [['user_id' => 7, 'picks' => ['r50' => 0, 'r51' => 1, 'r52' => 0]], ['user_id' => 8, 'picks' => ['r50' => 1, 'r51' => 1, 'r52' => 1]]]],
                ['key' => 'c6', 'name' => 'Rematch', 'scoring' => [], 'rounds' => [$round('r60', 1, $pair(62))], 'profiles' => [$profile('any', 0, 1)], 'personas' => [['user_id' => 7, 'picks' => ['r60' => 1]]]],
            ],
            'rungs' => [['persona' => 8, 'name' => 'mike', 'set' => 'c5', 'target' => 1]],
            'rematch_sets' => ['c6'],
        ],
    ];
}

it('reads and writes a schema 3 snapshot whole: Personas\' answers and a Duel', function () {
    $snapshot = GameVersionSnapshot::fromArray(duelSnapshotData());

    expect($snapshot->toArray())->toEqual(GameVersionSnapshot::fromArray($snapshot->toArray())->toArray())
        ->and($snapshot->personas)->toHaveCount(2)
        ->and($snapshot->personas[0]->matches($snapshot->rounds))->toBe(1)
        ->and($snapshot->personas[1]->matches($snapshot->rounds))->toBe(0)
        ->and($snapshot->duel)->toBeInstanceOf(SnapshotDuel::class)
        ->and($snapshot->duel->rungs)->toBe([['persona' => 8, 'name' => 'mike', 'set' => 'c5', 'target' => 1]])
        ->and($snapshot->duel->set('c5')->matchesOf(7))->toBe(2)
        ->and($snapshot->duel->set('c5')->matchesOf(8))->toBe(1)
        ->and($snapshot->duel->set('c5')->matchesOf(9))->toBeNull()
        ->and($snapshot->duel->set('c5')->profileFor(2)->key)->toBe('sharp')
        ->and($snapshot->duel->rematchSets)->toBe(['c6']);
});

it('counts a Duel\'s sets in the posts and pictures a version keeps', function () {
    $snapshot = GameVersionSnapshot::fromArray(duelSnapshotData());

    // The posts' own pictures (140 and up) are the posts', never the version's to keep.
    expect($snapshot->postIds())->toBe([40, 41, 50, 51, 52, 53, 54, 62, 63])
        ->and($snapshot->uploadedAssetIds())->toBe([77, 99]);
});

it('reads an earlier snapshot as having no Personas\' answers and no Duel', function () {
    $data = duelSnapshotData();
    $data['schema'] = 2;
    unset($data['personas'], $data['duel']);
    $snapshot = GameVersionSnapshot::fromArray($data);

    expect($snapshot->personas)->toBe([])
        ->and($snapshot->duel)->toBeNull()
        ->and($snapshot->toArray())->not->toHaveKey('duel');
});
