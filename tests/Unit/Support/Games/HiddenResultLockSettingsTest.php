<?php

use App\Enums\GameFlowStepType;
use App\Support\Games\Flow\FlowStepDraft;
use App\Support\Games\Flow\GameFlowStepSettings;

/*
 * What a hidden result's lock shows before sign-up: its own switches, and —
 * for a step saved before they were asked — the score as Show score said, no
 * title, whether the step is read raw from a snapshot or normalized for the
 * editor and the comparison of versions.
 */

it('reads a step saved before the lock had its switches as Show score said, no title', function (array $saved, bool $score) {
    $normalized = GameFlowStepSettings::normalize(GameFlowStepType::FullResult, $saved);
    $raw = new FlowStepDraft('s1', GameFlowStepType::FullResult, settings: $saved);

    expect($normalized['lock_shows_score'])->toBe($score)
        ->and($normalized['lock_shows_profile'])->toBeFalse()
        ->and($raw->lockShowsScore())->toBe($score)
        ->and($raw->lockShowsProfile())->toBeFalse();
})->with([
    'the score off' => [['guest_result' => 'hidden', 'show_score' => false], false],
    'the score on' => [['guest_result' => 'hidden', 'show_score' => true], true],
    'nothing said' => [['guest_result' => 'hidden'], true],
]);

it('keeps the lock’s own switches over Show score once they are set', function () {
    $saved = ['guest_result' => 'hidden', 'show_score' => true, 'lock_shows_score' => false, 'lock_shows_profile' => true];

    expect(GameFlowStepSettings::normalize(GameFlowStepType::FullResult, $saved))->toMatchArray(['lock_shows_score' => false, 'lock_shows_profile' => true])
        ->and((new FlowStepDraft('s1', GameFlowStepType::FullResult, settings: $saved))->lockShowsScore())->toBeFalse();
});
