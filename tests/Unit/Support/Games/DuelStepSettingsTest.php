<?php

use App\Enums\GameDuelGate;
use App\Enums\GameDuelGateMode;
use App\Enums\GameFlowStepType;
use App\Support\Games\Flow\DuelStepSettings;
use App\Support\Games\Flow\GameFlowStepSettings;

it('reads a ladder kept as persona and set pairs, dropping what is not one', function () {
    expect(DuelStepSettings::rungs('12:5, 14:6,bad,0:3,7:,19:7'))->toBe([
        ['persona' => 12, 'set' => 5],
        ['persona' => 14, 'set' => 6],
        ['persona' => 19, 'set' => 7],
    ])->and(DuelStepSettings::writeRungs([['persona' => 12, 'set' => 5], ['persona' => 14, 'set' => 6]]))->toBe('12:5,14:6')
        ->and(DuelStepSettings::rungs(null))->toBe([]);
});

it('keeps a ladder of at most ten rivals', function () {
    $pairs = implode(',', array_map(fn (int $n): string => $n.':'.($n + 100), range(1, 12)));

    expect(DuelStepSettings::rungs($pairs))->toHaveCount(DuelStepSettings::MOST_RUNGS);
});

it('normalises a Duel step to its settings and their bounds', function () {
    $settings = GameFlowStepSettings::normalize(GameFlowStepType::Duel, [
        'mode' => 'endless',
        'rungs' => '3:9,4:10,junk',
        'rematches' => 7,
        'rematch_sets' => '11,11,x,12',
        'gate' => 'sometimes',
        'gate_mode' => 'account_only',
        'save_screens' => 'lose,result,nowhere',
        'share_buttons' => 'email,x',
        'nonsense' => true,
    ]);

    expect($settings)->toBe([
        'mode' => 'ladder',
        'rungs' => '3:9,4:10',
        'rematches' => 2,
        'rematch_sets' => '11,12',
        'gate' => 'before_boss',
        'gate_mode' => 'account_only',
        'save_screens' => 'result,lose',
        'share_buttons' => 'x,email',
    ]);
});

it('stands the gate before the boss, before the second rival, or nowhere — never on a ladder of one', function () {
    $ladder = ['rungs' => '1:10,2:11,3:12'];

    expect(DuelStepSettings::of([...$ladder, 'gate' => GameDuelGate::BeforeBoss->value])->gateAt())->toBe(2)
        ->and(DuelStepSettings::of([...$ladder, 'gate' => GameDuelGate::BeforeSecond->value])->gateAt())->toBe(1)
        ->and(DuelStepSettings::of([...$ladder, 'gate' => GameDuelGate::Never->value])->gateAt())->toBeNull()
        ->and(DuelStepSettings::of(['rungs' => '1:10', 'gate' => GameDuelGate::BeforeBoss->value])->gateAt())->toBeNull()
        ->and(DuelStepSettings::of([])->gateMode)->toBe(GameDuelGateMode::PlayUnsaved)
        ->and(DuelStepSettings::of([])->rematches)->toBe(1)
        ->and(DuelStepSettings::of([])->saveScreens)->toBe(DuelStepSettings::SAVE_SCREENS);
});
