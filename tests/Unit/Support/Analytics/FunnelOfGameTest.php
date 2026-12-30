<?php

use App\Enums\GameScale;
use App\Support\Analytics\Funnels\FunnelOfGame;
use App\Support\Analytics\Funnels\FunnelStep;

/*
 * The funnel a game's own page begins: from its start to a sign-up, by way of
 * a round early on and the result.
 */

it('goes by way of the third round, or the middle one of a game too short for it', function (?GameScale $scale, int $rounds, ?int $at) {
    $steps = array_map(fn (FunnelStep $step): array => $step->toArray(), FunnelOfGame::toSignUp(5, $scale, $rounds)->steps);

    expect($steps)->toBe([
        ['type' => 'game_started', 'game' => 5],
        ...$at === null ? [] : [['type' => 'round_reached', 'at' => $at, 'game' => 5]],
        ['type' => 'result_seen', 'game' => 5],
        ['type' => 'signed_up'],
    ]);
})->with([
    'a long game' => [GameScale::Rounds, 10, 3],
    'one of five rounds' => [GameScale::Rounds, 5, 3],
    'one of four' => [GameScale::Rounds, 4, 2],
    'one of a single round' => [GameScale::Rounds, 1, 1],
    'one with no rounds yet' => [GameScale::Rounds, 0, null],
    'one without a version' => [null, 0, null],
]);

it('is named after the game, cut where that is long', function () {
    expect(FunnelOfGame::name('Lakes of Norway'))->toBe('Lakes of Norway → sign-up')
        ->and(FunnelOfGame::name(str_repeat('L', 120)))->toBe(str_repeat('L', 99).'… → sign-up');
});
