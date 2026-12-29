<?php

use App\Enums\FunnelStepType;
use App\Enums\FunnelTemplate;
use App\Support\Analytics\Funnels\FunnelStep;
use App\Support\Analytics\Funnels\FunnelStepDraft;

/*
 * A step as the funnel editor holds it: opened and saved unchanged whatever
 * it is narrowed to, another type keeping only what both can be narrowed to,
 * the form's own choices of a vote and of a return read as what they mean,
 * and nothing a browser sends getting past it.
 */

it('gives back every step as it was, opened in the editor and saved', function (FunnelStepType $type, array $refinement) {
    $step = FunnelStep::of($type, $refinement);

    expect(FunnelStep::fromArray(FunnelStepDraft::saved(FunnelStepDraft::of($step)))->toArray())->toBe($step->toArray());
})->with([
    'nothing' => [FunnelStepType::Landed, []],
    'any later day' => [FunnelStepType::CameBack, []],
    'the next day' => [FunnelStepType::CameBack, ['from_day' => 1, 'to_day' => 1]],
    'within a week' => [FunnelStepType::CameBack, ['to_day' => 7]],
    'on day 7' => [FunnelStepType::CameBack, ['from_day' => 7, 'to_day' => 7]],
    'day 7 or later' => [FunnelStepType::CameBack, ['from_day' => 7]],
    'day 2 to 9' => [FunnelStepType::CameBack, ['from_day' => 2, 'to_day' => 9]],
    'a post' => [FunnelStepType::PostOpened, ['post' => 7]],
    'an answer on a post' => [FunnelStepType::Voted, ['post' => 7, 'rating' => true]],
    'several posts' => [FunnelStepType::Voted, ['times' => 5]],
    'what opened it' => [FunnelStepType::AuthOpened, ['trigger' => 'vote']],
    'a level' => [FunnelStepType::MedalEarned, ['medal' => 3, 'level' => 2]],
    'a streak' => [FunnelStepType::StreakKept, ['days' => 7]],
    'after a result' => [FunnelStepType::AfterResult, ['did' => 'share', 'game' => 4]],
    'a round' => [FunnelStepType::RoundReached, ['at' => 8, 'game' => 4, 'version' => 9]],
    'a duel won' => [FunnelStepType::DuelReached, ['at' => 3, 'won' => true]],
    'a step of a flow' => [FunnelStepType::FlowStep, ['key' => 'k1', 'game' => 4]],
]);

it('keeps of another type’s narrowing what both can have', function () {
    $draft = FunnelStepDraft::of(FunnelStep::of(FunnelStepType::DuelReached, ['at' => 9, 'won' => true, 'game' => 4, 'version' => 9]));

    // A round isn't a duel: which one is asked again, the game stays.
    expect(FunnelStepDraft::retyped($draft, FunnelStepType::RoundReached))->toMatchArray(['type' => 'round_reached', 'game' => '4', 'version' => '9', 'at' => '1', 'won' => ''])
        ->and(FunnelStepDraft::retyped($draft, FunnelStepType::SignedUp))->toBe(FunnelStepDraft::blank(FunnelStepType::SignedUp));
});

it('saves nothing a type can’t be narrowed to, whatever the form still holds', function () {
    $draft = [...FunnelStepDraft::blank(FunnelStepType::PostOpened), 'game' => '4', 'days' => '9', 'post' => '7', 'kind' => 'rating'];

    expect(FunnelStepDraft::saved($draft))->toBe(['type' => 'post_opened', 'post' => '7'])
        ->and(FunnelStepDraft::saved([...$draft, 'type' => 'no_such_step']))->toBe(['type' => '']);
});

it('holds only text and only what a control can show', function (mixed $sent) {
    $tidy = FunnelStepDraft::tidy($sent);

    expect(array_keys($tidy))->toBe(array_keys(FunnelStepDraft::blank(FunnelStepType::Landed)))
        ->and(array_filter($tidy, fn (mixed $value): bool => ! is_string($value) || mb_strlen($value) > 40))->toBe([])
        ->and(FunnelStepType::tryFrom($tidy['type']))->not->toBeNull()
        ->and($tidy['kind'])->toBe('')
        ->and($tidy['when'])->toBe('');
})->with([
    'nothing' => [null],
    'no list' => ['landed'],
    'arrays for text' => [['type' => ['landed'], 'post' => ['1'], 'kind' => ['x'], 'when' => false]],
    'unknown choices' => [['type' => 'no_such_step', 'kind' => 'twice', 'when' => 'someday', 'key' => str_repeat('k', 500)]],
]);

it('offers templates that can each be counted, whether or not the site has the medal', function (FunnelTemplate $template) {
    foreach ([null, 12] as $medal) {
        $counts = $template->definition($medal);

        expect($counts->steps)->not->toBeEmpty()
            ->and(array_map(fn (FunnelStep $step): array => FunnelStep::fromArray(FunnelStepDraft::saved(FunnelStepDraft::of($step)))->toArray(), $counts->steps))
            ->toBe(array_map(fn (FunnelStep $step): array => $step->toArray(), $counts->steps));
    }

    expect($template->label())->not->toBe('')->and($template->about())->not->toBe('');
})->with(FunnelTemplate::cases());
