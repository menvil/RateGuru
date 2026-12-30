<?php

use App\Enums\FunnelOrder;
use App\Enums\FunnelStepType;
use App\Enums\FunnelWindow;
use App\Enums\GameFlowGoal;
use App\Enums\GameFlowStepType;
use App\Enums\GameSignupMode;
use App\Support\Analytics\Funnels\FunnelStep;
use App\Support\Games\Flow\FlowGoalRules;
use App\Support\Games\Flow\ListedGoal;

/*
 * A goal of Analytics → Funnels as a flow of one game asks it: from the start
 * of that game, what it needs of the flow itself, and as a version keeps it.
 */

/** The goal of these steps, asked of game 7. */
function askedOfGame(array $steps, FunnelWindow $window = FunnelWindow::Week, FunnelOrder $order = FunnelOrder::InOrder): ListedGoal
{
    return ListedGoal::of(keptFunnel('A goal', attributes: ['is_goal' => true, 'definition' => funnelOf($steps, $window, $order)->toArray()]), 7);
}

it('tells its own word from those of the goals a game counts itself', function (?string $word, ?int $id) {
    expect(ListedGoal::idIn($word))->toBe($id);
})->with([['funnel:12', 12], ['funnel:', null], ['funnel:-1', null], ['funnel:1.5', null], ['funnel:12345678901234567890', null], ['email', null], ['', null], [null, null]]);

it('is asked from the start of the game', function () {
    $goal = askedOfGame([FunnelStepType::Landed, FunnelStepType::Voted]);

    expect($goal->problem)->toBeNull()
        ->and($goal->asks->steps[0]->type)->toBe(FunnelStepType::GameStarted)
        ->and($goal->asks->steps[0]->numberOf('game'))->toBe(7)
        ->and($goal->key())->toBe('funnel:'.$goal->id)
        ->and($goal->milestone())->toBeNull()
        ->and($goal->step())->toBeNull();
});

it('says why it can’t be the goal of a game', function (array $steps, FunnelOrder $order, string $why) {
    $goal = askedOfGame($steps, order: $order);

    expect($goal->asks)->toBeNull()->and($goal->problem)->toContain($why);
})->with([
    'the goal of a game itself' => [[FunnelStepType::Landed, FunnelStepType::GameGoal], FunnelOrder::InOrder, 'It asks for the goal of a game itself.'],
    'steps in any order' => [[FunnelStepType::Voted, FunnelStepType::PostOpened], FunnelOrder::AnyOrder, 'in any order'],
]);

it('is read from a version as it was kept, one that can’t be counted any more too', function () {
    $goal = askedOfGame([FunnelStepType::Landed, FunnelStepType::Voted]);
    $kept = ListedGoal::fromArray(json_decode(json_encode($goal->toArray()), true));

    expect($kept->is($goal))->toBeTrue()
        ->and($kept->label())->toBe('A goal')
        ->and($kept->is(GameFlowGoal::Email))->toBeFalse()
        ->and(GameFlowGoal::Email->is($kept))->toBeFalse()
        ->and($kept->is(askedOfGame([FunnelStepType::Landed, FunnelStepType::Voted])))->toBeFalse();

    $gone = $goal->toArray();
    $gone['asks']['steps'][1]['type'] = 'taken_off_since';
    $gone = ListedGoal::fromArray($gone);

    expect($gone->asks)->toBeNull()
        ->and($gone->label())->toBe('A goal')
        ->and($gone->problem)->not->toBeNull()
        ->and($gone->is($goal))->toBeFalse();
});

it('needs of the flow what it asks of the play itself', function (array $steps, array $types, array $settings, ?string $needs, ?GameFlowStepType $fix, ?int $at) {
    $goal = askedOfGame($steps);
    $flow = flowOf($types, $settings);

    expect(FlowGoalRules::missing($flow, $goal))->toBe($needs === null ? null : ['needs' => $needs, 'fix' => $fix])
        ->and(FlowGoalRules::reaches($flow, $goal))->toBe($needs === null)
        ->and(FlowGoalRules::stepFor($flow, $goal))->toBe($at);
})->with([
    'nothing: it is reached on the site' => [[FunnelStepType::Landed, FunnelStepType::Voted], [GameFlowStepType::Game, GameFlowStepType::FullResult], [], null, null, null],
    'the end of the game' => [[FunnelStepType::Landed, FunnelStepType::GameFinished, FunnelStepType::Voted], [GameFlowStepType::Game, GameFlowStepType::FullResult], [], null, null, 0],
    'an email the flow asks for' => [[FunnelStepType::Landed, FunnelStepType::GameEmail], [GameFlowStepType::Game, GameFlowStepType::EmailCapture, GameFlowStepType::FullResult], [], null, null, 1],
    'an email it doesn’t ask for' => [[FunnelStepType::Landed, FunnelStepType::GameEmail, FunnelStepType::Voted], [GameFlowStepType::Game, GameFlowStepType::FullResult], [], 'an Email Capture step', GameFlowStepType::EmailCapture, null],
    'going on to the feed' => [[FunnelStepType::Landed, FunnelStep::of(FunnelStepType::AfterResult, ['did' => 'feed'])], [GameFlowStepType::Game, GameFlowStepType::FullResult, GameFlowStepType::Feed], [], null, null, 2],
    'anything after the result' => [[FunnelStepType::Landed, FunnelStepType::AfterResult], [GameFlowStepType::Game, GameFlowStepType::FullResult], ['full_result' => ['signup' => GameSignupMode::None->value, 'share_enabled' => false]], null, null, 1],
    'played again, of a flow with no result of its own' => [[FunnelStepType::Landed, FunnelStep::of(FunnelStepType::AfterResult, ['did' => 'replay']), FunnelStepType::Voted], [GameFlowStepType::Game], [], null, null, null],
    'a Duel' => [[FunnelStepType::Landed, FunnelStep::of(FunnelStepType::DuelReached, ['at' => 1, 'game' => 7])], [GameFlowStepType::Game, GameFlowStepType::FullResult], [], 'a Duel step', GameFlowStepType::Duel, null],
    'a Duel of fewer rivals' => [[FunnelStepType::Landed, FunnelStep::of(FunnelStepType::DuelReached, ['at' => 3, 'game' => 7])], [GameFlowStepType::Game, GameFlowStepType::FullResult, GameFlowStepType::Duel], ['duel' => ['rungs' => '1:1,2:2']], 'a Duel with 3 rivals or more', null, 2],
    'a Duel of as many' => [[FunnelStepType::Landed, FunnelStep::of(FunnelStepType::DuelReached, ['at' => 2, 'game' => 7])], [GameFlowStepType::Game, GameFlowStepType::FullResult, GameFlowStepType::Duel], ['duel' => ['rungs' => '1:1,2:2']], null, null, 2],
    'a step of another flow' => [[FunnelStepType::Landed, FunnelStep::of(FunnelStepType::FlowStep, ['key' => 's9', 'game' => 7])], [GameFlowStepType::Game, GameFlowStepType::FullResult], [], 'the step of the flow it asks for, which this flow doesn’t have', null, null],
    'a step by its type alone, as only plays of before have it' => [[FunnelStepType::Landed, FunnelStep::of(FunnelStepType::FlowStep, ['key' => 'type:full_result', 'game' => 7])], [GameFlowStepType::Game, GameFlowStepType::FullResult], [], 'the step of the flow it asks for, which this flow doesn’t have', null, null],
    'a step of this flow' => [[FunnelStepType::Landed, FunnelStep::of(FunnelStepType::FlowStep, ['key' => 's1', 'game' => 7])], [GameFlowStepType::Game, GameFlowStepType::FullResult], [], null, null, 1],
]);
