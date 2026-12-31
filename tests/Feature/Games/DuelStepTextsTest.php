<?php

use App\Actions\Games\SaveGameFlowAction;
use App\Data\Games\GameFlowDraft;
use App\Enums\GameFlowStepType;
use App\Enums\GameStepAudience;
use App\Models\GameFlowStep;
use App\Models\ProjectSettings;
use App\Models\ProjectTranslationSource;
use App\Support\Games\Duel\DuelDefaultTexts;
use App\Support\Games\Duel\DuelTexts;
use App\Support\Games\Flow\FlowStepDraft;
use App\Support\Games\Snapshot\LocalizedText;
use App\Support\Games\Snapshot\SnapshotStep;

/*
 * A Duel step's texts start in the site's own words, in English and in every
 * other language, and are read in the site's own line — its plural forms
 * right — until the administrator changes them.
 */

beforeEach(function () {
    ProjectSettings::factory()->create();
});

/** A Duel step as published, with these texts by key, each by language. */
function duelStepWith(array $texts): SnapshotStep
{
    return new SnapshotStep('duel', GameFlowStepType::Duel, GameStepAudience::All, [], array_map(fn (array $values): LocalizedText => LocalizedText::of($values), $texts));
}

it('starts a Duel step with the site\'s own English words', function () {
    expect(GameFlowStepType::Duel->defaultTexts())->toBe(DuelDefaultTexts::in('en'))
        ->and(array_keys(GameFlowStepType::Duel->defaultTexts()))->toBe(array_keys(GameFlowStepType::Duel->texts()));
});

it('writes a line with plural forms in the form the language gives three, Montenegrin\'s too', function () {
    expect(DuelDefaultTexts::in('cnr')['challenge_text'])->toContain('{target} puta')
        ->and(DuelDefaultTexts::in('en')['challenge_text'])->toContain('{target} times');
});

it('saves a new Duel step with the site\'s translations of its texts, each recorded as made from its English', function () {
    $draft = publishableGameDraft(1);
    $flow = $draft['flow']->fresh('steps');
    $data = GameFlowDraft::of($flow);
    $duel = GameFlowDraft::newStep(GameFlowStepType::Duel, 'duel', array_map(fn (array $step): FlowStepDraft => new FlowStepDraft((string) $step['key'], GameFlowStepType::from((string) $step['type'])), $data->steps));
    // One text changed before the first save: it has no translations to come with it.
    $duel['texts']['win_title'] = 'Nailed it';

    app(SaveGameFlowAction::class)->handle($draft['admin'], $flow, new GameFlowDraft([...$data->steps, $duel], $data->goal), (int) $flow->lock_version);

    $step = GameFlowStep::query()->where('flow_id', $flow->id)->where('type', GameFlowStepType::Duel)->sole();

    expect($step->text('lose_title'))->toBe('Almost!')
        ->and($step->textTranslations('lose_title')['ru'] ?? null)->toBe(trans('games.duel.lose_title', [], 'ru'))
        ->and($step->textTranslations('next_button')['de'] ?? null)->toBe(strtr(trans('games.duel.next_button', [], 'de'), [':rival' => '{rival}']))
        ->and($step->textTranslations('win_title'))->toBeNull()
        ->and(ProjectTranslationSource::query()->where('unit_id', "game_flow_steps:{$step->id}:lose_title")->where('locale', 'ru')->value('reference'))->toBe('Almost!')
        ->and(ProjectTranslationSource::query()->where('unit_id', "game_flow_steps:{$step->id}:win_title")->exists())->toBeFalse();
});

it('says a text still in the site\'s words in the site\'s own line, its plural form right, in the player\'s language', function () {
    app()->setLocale('ru');
    $step = duelStepWith(['ladder_title' => ['en' => DuelDefaultTexts::in('en')['ladder_title'], 'ru' => DuelDefaultTexts::in('ru')['ladder_title']]]);

    expect((new DuelTexts($step, 'ru', 1, 0))->text('ladder_title')->toHtml())->toBe(e(trans_choice('games.duel.ladder_title', 1, ['count' => 1], 'ru')))
        ->and((new DuelTexts($step, 'ru', 5, 0))->text('ladder_title')->toHtml())->toBe(e(trans_choice('games.duel.ladder_title', 5, ['count' => 5], 'ru')));
});

it('says how many rivals the champion beat, never a row of one, and 21 as many as there were', function (string $locale, array $said) {
    app()->setLocale($locale);
    $step = duelStepWith(['champion_text' => ['en' => DuelDefaultTexts::in('en')['champion_text'], $locale => DuelDefaultTexts::in($locale)['champion_text']]]);

    expect(array_map(fn (int $count): string => (new DuelTexts($step, $locale, $count, $count))->text('champion_text')->toHtml(), [1, 3, 21]))->toBe($said);
})->with([
    'English' => ['en', ['You beat your rival.', 'You beat all 3 rivals in a row.', 'You beat all 21 rivals in a row.']],
    'Russian' => ['ru', ['Вы победили 1 соперника.', 'Вы победили всех 3 соперников подряд.', 'Вы победили 21 соперника.']],
    'Ukrainian' => ['uk', ['Ви перемогли 1 суперника.', 'Ви перемогли всіх 3 суперників поспіль.', 'Ви перемогли 21 суперника.']],
    // One plural form, so the line names its own ranges.
    'Turkish' => ['tr', ['Rakibinizi yendiniz.', 'Tüm rakiplerinizi yendiniz: art arda 3 galibiyet.', 'Tüm rakiplerinizi yendiniz: art arda 21 galibiyet.']],
    'Hungarian' => ['hu', ['Legyőzte az ellenfelét.', 'Legyőzte az összes ellenfelét: 3 győzelem egymás után.', 'Legyőzte az összes ellenfelét: 21 győzelem egymás után.']],
]);

it('says a text in the site\'s English words in the player\'s language, where it has no translation there', function () {
    app()->setLocale('ru');
    $step = duelStepWith(['lose_title' => ['en' => 'Almost!']]);

    expect((new DuelTexts($step, 'ru', 3, 0))->text('lose_title')->toHtml())->toBe(e(trans('games.duel.lose_title', [], 'ru')));
});

it('says a text the administrator changed as written', function () {
    app()->setLocale('en');
    $step = duelStepWith(['ladder_title' => ['en' => 'Take on all {count}']]);

    expect((new DuelTexts($step, 'en', 3, 0))->text('ladder_title')->toHtml())->toBe('Take on all 3');
});
