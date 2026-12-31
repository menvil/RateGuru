<?php

use App\Enums\GameFlowStepType;
use App\Models\GameFlow;
use App\Models\GameVersion;
use App\Models\ProjectTranslationSource;
use App\Support\Games\Duel\DuelDefaultTexts;
use Illuminate\Support\Facades\DB;

/*
 * The Duel champion's line is reworded in Turkish and Hungarian. The new words reach a Duel step, and the Duel step a
 * published version froze, where the line is still in the site's old words; what the project wrote stays, and so does
 * every other text.
 */

function rewordedChampionLineMigration(): object
{
    return require database_path('migrations/2026_12_31_100000_reword_the_turkish_and_hungarian_champion_line_in_the_duel_steps.php');
}

const OLD_TURKISH_CHAMPION_LINE = 'Art arda yendiğiniz rakipler: {count} / {count}.';
const OLD_HUNGARIAN_CHAMPION_LINE = 'Legyőzött {count} ellenfelet egymás után – az összeset.';

/** The champion's line in the site's words, in a language, as a step stores it. */
function championLine(string $locale): string
{
    return DuelDefaultTexts::in($locale)['champion_text'];
}

it('brings the words the site ships now, in the form a step stores them', function () {
    $reworded = (new ReflectionClass(rewordedChampionLineMigration()))->getConstant('DUEL')['champion_text'];

    expect($reworded)->toBe([
        'tr' => [OLD_TURKISH_CHAMPION_LINE => championLine('tr')],
        'hu' => [OLD_HUNGARIAN_CHAMPION_LINE => championLine('hu')],
    ])
        ->and((new ReflectionClass(rewordedChampionLineMigration()))->getConstant('ENGLISH'))->toBe(['champion_text' => championLine('en')]);
});

it('brings the new champion line to a Duel step still holding the old one, and leaves every other text', function () {
    $texts = ['champion_text' => championLine('en'), 'lose_title' => 'Almost!'];
    $step = duelStepHolding($texts, [
        'champion_text' => ['tr' => OLD_TURKISH_CHAMPION_LINE, 'hu' => OLD_HUNGARIAN_CHAMPION_LINE, 'ru' => championLine('ru')],
        'lose_title' => ['tr' => 'Çok yaklaştınız!'],
    ]);
    $lockVersion = GameFlow::query()->findOrFail($step->flow_id)->lock_version;

    rewordedChampionLineMigration()->up();
    $step->refresh();

    expect($step->texts)->toBe($texts)
        ->and($step->texts_translations)->toBe([
            'champion_text' => ['tr' => 'Tüm rakiplerinizi yendiniz: art arda {count} galibiyet.', 'hu' => 'Legyőzte az összes ellenfelét: {count} győzelem egymás után.', 'ru' => championLine('ru')],
            'lose_title' => ['tr' => 'Çok yaklaştınız!'],
        ])
        // Only translations changed: a Flow tab left open holds the English as it is.
        ->and(GameFlow::query()->findOrFail($step->flow_id)->lock_version)->toBe($lockVersion);
});

it('leaves a champion line the administrator wrote, in English and in each language', function () {
    $texts = ['champion_text' => 'You are the champion of all {count}'];
    $translations = ['champion_text' => ['tr' => 'Hepsini yendiniz!', 'hu' => 'Ön a bajnok!']];
    $step = duelStepHolding($texts, $translations);
    $lockVersion = GameFlow::query()->findOrFail($step->flow_id)->lock_version;

    rewordedChampionLineMigration()->up();
    $step->refresh();

    expect($step->texts)->toBe($texts)
        ->and($step->texts_translations)->toBe($translations)
        ->and(GameFlow::query()->findOrFail($step->flow_id)->lock_version)->toBe($lockVersion);
});

it('brings the new words to the Duel step a version froze in the old ones, and leaves the rest of the version as published', function () {
    $version = versionFrozenWithDuelTexts(
        ['champion_text' => 'Our own champion line', 'gate_title' => 'Save your progress before you face {rival}'],
        [
            // Turkish still in the site's words, though the English is the project's: each language is read on its own.
            'champion_text' => ['tr' => OLD_TURKISH_CHAMPION_LINE, 'hu' => 'Ön a bajnok!'],
            'gate_title' => ['hu' => 'Mentse el a haladását, mielőtt {rival} ellen játszik'],
        ],
    );
    $before = $version->fresh()->snapshot;
    $untouched = GameVersion::factory()->create();
    $untouchedSnapshot = DB::table('game_versions')->where('id', $untouched->id)->value('snapshot');

    rewordedChampionLineMigration()->up();
    $texts = frozenDuelTexts($version);

    expect($texts['champion_text'])->toBe(['en' => 'Our own champion line', 'tr' => 'Tüm rakiplerinizi yendiniz: art arda {count} galibiyet.', 'hu' => 'Ön a bajnok!']);

    foreach ($before['flow']['steps'] as $index => $step) {
        if ($step['type'] === GameFlowStepType::Duel->value) {
            $before['flow']['steps'][$index]['texts']['champion_text'] = $texts['champion_text'];
        }
    }

    expect($version->fresh()->snapshot)->toBe($before)
        ->and(DB::table('game_versions')->where('id', $untouched->id)->value('snapshot'))->toBe($untouchedSnapshot);
});

it('lets a reworded language count as made from the site\'s English, and leaves every other record', function () {
    $step = duelStepHolding(
        ['champion_text' => championLine('en')],
        ['champion_text' => ['tr' => OLD_TURKISH_CHAMPION_LINE, 'hu' => OLD_HUNGARIAN_CHAMPION_LINE, 'ru' => championLine('ru'), 'de' => championLine('de')]],
    );
    $unit = "game_flow_steps:{$step->id}:champion_text";
    // Turkish recorded as made from an older English, Hungarian from the site's; Russian, not reworded, from an older
    // English too, and German from the site's.
    recordTranslationMadeFrom($unit, 'tr', 'You beat {count} rivals in a row.');
    recordTranslationMadeFrom($unit, 'hu', championLine('en'));
    recordTranslationMadeFrom($unit, 'ru', 'You beat {count} rivals in a row.');
    recordTranslationMadeFrom($unit, 'de', championLine('en'));

    rewordedChampionLineMigration()->up();

    expect(ProjectTranslationSource::query()->where('unit_id', $unit)->orderBy('locale')->pluck('reference', 'locale')->all())
        ->toBe(['de' => championLine('en'), 'ru' => 'You beat {count} rivals in a row.']);
});

it('keeps the record of a reworded language where the step\'s English is the administrator\'s', function () {
    $step = duelStepHolding(
        ['champion_text' => 'Our own champion line'],
        ['champion_text' => ['tr' => OLD_TURKISH_CHAMPION_LINE]],
    );
    $unit = "game_flow_steps:{$step->id}:champion_text";
    recordTranslationMadeFrom($unit, 'tr', 'Our own champion line before');

    rewordedChampionLineMigration()->up();

    // The new Turkish translates the site's English, not the project's: it is as out of date as it was.
    expect($step->fresh()->textTranslations('champion_text'))->toBe(['tr' => championLine('tr')])
        ->and(ProjectTranslationSource::query()->where('unit_id', $unit)->pluck('reference', 'locale')->all())
        ->toBe(['tr' => 'Our own champion line before']);
});

it('finds nothing more to do when it runs again', function () {
    $step = duelStepHolding(['champion_text' => championLine('en')], ['champion_text' => ['tr' => OLD_TURKISH_CHAMPION_LINE, 'hu' => OLD_HUNGARIAN_CHAMPION_LINE]]);
    recordTranslationMadeFrom("game_flow_steps:{$step->id}:champion_text", 'tr', 'You beat {count} rivals in a row.');
    recordTranslationMadeFrom("game_flow_steps:{$step->id}:champion_text", 'de', 'You beat {count} rivals in a row.');
    versionFrozenWithDuelTexts(['champion_text' => championLine('en')], ['champion_text' => ['hu' => OLD_HUNGARIAN_CHAMPION_LINE]]);

    rewordedChampionLineMigration()->up();
    $once = rowsTheRewordingReads();
    rewordedChampionLineMigration()->up();

    expect(rowsTheRewordingReads())->toBe($once)
        ->and($step->fresh()->textTranslations('champion_text'))->toBe(['tr' => championLine('tr'), 'hu' => championLine('hu')]);
});
