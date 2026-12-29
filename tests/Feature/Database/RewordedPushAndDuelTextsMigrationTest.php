<?php

use App\Enums\GameFlowStepType;
use App\Enums\PushKind;
use App\Models\GameFlow;
use App\Models\GameFlowStep;
use App\Models\GameVersion;
use App\Models\ProjectTranslationSource;
use App\Models\PushMessage;
use App\Support\Games\Duel\DuelDefaultTexts;
use Illuminate\Support\Facades\DB;

/*
 * The reworded texts reach the database where they are still as the repository shipped them, or still in the site's
 * own words: a push's row, a Duel step, and the Duel step a published version froze. What the project wrote stays.
 */

function rewordedTextsMigration(): object
{
    return require database_path('migrations/2026_12_29_140000_bring_reworded_push_and_duel_texts_to_their_rows.php');
}

/** A Duel step with these texts, by key: English, and the translations by language. */
function duelStepHolding(array $texts, array $translations): GameFlowStep
{
    return GameFlowStep::factory()->create([
        'flow_id' => GameFlow::factory(),
        'position' => 0,
        'type' => GameFlowStepType::Duel,
        'settings' => GameFlowStepType::Duel->defaultSettings(),
        'texts' => $texts,
        'texts_translations' => $translations,
    ]);
}

/** A version of a draft whose flow ends in a Duel step with these texts, frozen as Publish freezes it. */
function versionFrozenWithDuelTexts(array $texts, array $translations): GameVersion
{
    $draft = publishableGameDraft(2);
    addDuelStep($draft, '')->forceFill(['texts' => $texts, 'texts_translations' => $translations])->save();

    return frozenDuelVersion($draft);
}

/** The texts of the Duel step a version froze, by key, each by language. */
function frozenDuelTexts(GameVersion $version): array
{
    return collect($version->fresh()->snapshot['flow']['steps'])->firstWhere('type', GameFlowStepType::Duel->value)['texts'];
}

/** Every row the migration may write, as stored. */
function rowsTheRewordingReads(): array
{
    return collect(['push_messages', 'game_flows', 'game_flow_steps', 'game_versions', 'project_translation_sources'])
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all()])
        ->all();
}

it('brings each push text to the one config/push_messages.php ships', function () {
    $push = (new ReflectionClass(rewordedTextsMigration()))->getConstant('PUSH');

    foreach ($push as $kind => $fields) {
        foreach ($fields as $field => $byLocale) {
            foreach ($byLocale as $locale => $pairs) {
                foreach ($pairs as $now) {
                    expect($now)->toBe(config("push_messages.{$kind}.{$field}.{$locale}"), "{$kind}.{$field} in {$locale}");
                }
            }
        }
    }
});

it('brings each Duel text to the site\'s own words now', function () {
    $duel = (new ReflectionClass(rewordedTextsMigration()))->getConstant('DUEL');

    foreach ($duel as $key => $byLocale) {
        foreach ($byLocale as $locale => $pairs) {
            foreach ($pairs as $now) {
                expect($now)->toBe(DuelDefaultTexts::in($locale)[$key] ?? null, "games.duel.{$key} in {$locale}");
            }
        }
    }
});

it('brings the reworded texts to a push still as shipped, in English and in each language', function () {
    $message = pushMessage(PushKind::Overtaken);
    $message->forceFill([
        'title' => '{rival} passed you on {board}',
        'title_translations' => ['es' => '{rival} le ha superado en «{board}»', 'it' => '{rival} ora la precede nella classifica «{board}»', 'ru' => '{rival} обгоняет вас в рейтинге «{board}»'],
        'body' => 'You’re #{place} now. Come back and take your place back.',
        'body_translations' => ['de' => 'Sie sind jetzt auf Platz {place}. Holen Sie sich Ihren Platz zurück!'],
    ])->save();
    $lockVersion = $message->lock_version;

    rewordedTextsMigration()->up();
    $message->refresh();

    expect($message->title)->toBe('{rival} passed you on the “{board}” leaderboard')
        ->and($message->title_translations)->toBe([
            'es' => '{rival} le ha superado en la clasificación «{board}»',
            'it' => '{rival} la supera nella classifica «{board}»',
            // Not reworded: the shipped Russian is the same as before.
            'ru' => '{rival} обгоняет вас в рейтинге «{board}»',
        ])
        ->and($message->body)->toBe('You’re #{place} now. Ready to take your place back?')
        ->and($message->body_translations)->toBe(['de' => 'Sie sind jetzt auf Platz {place}. Möchten Sie sich Ihren alten Platz zurückholen?'])
        ->and($message->lock_version)->toBe($lockVersion + 1);
});

it('leaves a push\'s texts the project wrote, a language it removed included, and still rewords its shipped translations', function () {
    $message = pushMessage(PushKind::Overtaken);
    $message->forceFill([
        'title' => 'Someone got past you on {board}',
        'title_translations' => ['es' => 'Nuestro propio título', 'it' => '{rival} ora la precede nella classifica «{board}»'],
        // German removed: the repository lent it once, and never lends it again.
        'body_translations' => ['es' => 'Ahora está en el puesto {place}. Vuelva y recupere su lugar.'],
    ])->save();
    $lockVersion = $message->lock_version;
    $lent = $message->lent_locales;

    rewordedTextsMigration()->up();
    $message->refresh();

    expect($message->title)->toBe('Someone got past you on {board}')
        ->and($message->lock_version)->toBe($lockVersion)
        ->and($message->title_translations)->toBe(['es' => 'Nuestro propio título', 'it' => '{rival} la supera nella classifica «{board}»'])
        ->and($message->body_translations)->toBe(['es' => 'Ahora usted está en el puesto {place}. ¿Se anima a recuperar su lugar?'])
        ->and($message->lent_locales)->toBe($lent)
        ->and($lent)->toContain('body:de');
});

it('records a reworded language as lent should the row not have it so', function () {
    $message = pushMessage(PushKind::Overtaken);
    $message->forceFill([
        'title_translations' => ['es' => '{rival} le ha superado en «{board}»'],
        'lent_locales' => ['body:de'],
    ])->save();

    rewordedTextsMigration()->up();

    expect(pushMessage(PushKind::Overtaken)->lent_locales)->toBe(['body:de', 'title:es']);
});

it('calls no translation out of date for the reworded English, and leaves out of date the one that was', function () {
    $message = pushMessage(PushKind::Overtaken);
    $message->forceFill([
        'title' => '{rival} passed you on {board}',
        'title_translations' => ['es' => '{rival} le ha superado en «{board}»', 'ru' => '{rival} обгоняет вас в рейтинге «{board}»', 'de' => 'Unser eigener Titel'],
    ])->save();
    $unit = "push_messages:{$message->id}:title";
    // The shipped Russian, made from the old English; Spanish, reworded here; and German, made from English the project had before.
    recordTranslationMadeFrom($unit, 'ru', '{rival} passed you on {board}');
    recordTranslationMadeFrom($unit, 'es', 'Another line altogether');
    recordTranslationMadeFrom($unit, 'de', 'Our own title before');

    rewordedTextsMigration()->up();

    expect(ProjectTranslationSource::query()->where('unit_id', $unit)->pluck('locale')->all())->toBe(['de']);
});

it('changes nothing in the pushes as they are shipped now', function () {
    $before = PushMessage::query()->orderBy('id')->get()->toArray();

    rewordedTextsMigration()->up();

    expect(PushMessage::query()->orderBy('id')->get()->toArray())->toBe($before);
});

it('brings the site\'s new words to a Duel step still in its old ones, a plural line in its form for three', function () {
    $step = duelStepHolding(
        ['gate_title' => 'Save your run before {rival}', 'rematch_button' => 'Rematch on a new set', 'lose_title' => 'Almost!'],
        [
            'gate_title' => ['fr' => 'Sauvegardez votre parcours avant d’affronter {rival}', 'ru' => 'Сохраните прогресс перед боем с {rival}'],
            'challenge_text' => [
                'uk' => 'Новий набір пар. Оберіть як більшість щонайменше {target} рази: нічия на вашу користь.',
                'de' => 'Neue Paare. Treffen Sie mindestens {target}-mal die Wahl der Community: Ein Unentschieden zählt für Sie.',
            ],
            'next_button' => ['it' => 'Prossimo: {rival}'],
        ],
    );
    $lockVersion = GameFlow::query()->findOrFail($step->flow_id)->lock_version;

    rewordedTextsMigration()->up();
    $step->refresh();

    expect($step->texts)->toBe(['gate_title' => 'Save your progress before you face {rival}', 'rematch_button' => 'Rematch with new pairs', 'lose_title' => 'Almost!'])
        ->and($step->texts_translations)->toBe([
            'gate_title' => ['fr' => 'Sauvegardez votre progression avant d’affronter {rival}', 'ru' => 'Сохраните прогресс перед боем с {rival}'],
            'challenge_text' => [
                // Ukrainian gives three its second form: "рази".
                'uk' => 'Новий набір пар. Оберіть те саме, що й більшість, щонайменше {target} рази. Нічия — на вашу користь.',
                'de' => 'Neue Paare. Wählen Sie mindestens {target}-mal dasselbe wie die Mehrheit. Ein Unentschieden zählt für Sie.',
            ],
            'next_button' => ['it' => 'Avanti: {rival}'],
        ])
        // A Flow tab left open with the old English is told that it changed.
        ->and(GameFlow::query()->findOrFail($step->flow_id)->lock_version)->toBe($lockVersion + 1);
});

it('brings a Duel text reworded twice to its last words, from the first and from the one between', function () {
    // Hindi: the line before the review, and the one the review gave it before the way it addresses the reader was fixed.
    $first = duelStepHolding([], ['rematch_button' => ['hi' => 'नए सेट पर रीमैच', 'ar' => 'أعد النزال بمواجهات جديدة']]);
    $between = duelStepHolding([], ['rematch_button' => ['hi' => 'नई तस्वीरों के साथ रीमैच']]);

    rewordedTextsMigration()->up();

    $hindi = DuelDefaultTexts::in('hi')['rematch_button'];

    expect($first->fresh()->texts_translations)->toBe(['rematch_button' => ['hi' => $hindi, 'ar' => DuelDefaultTexts::in('ar')['rematch_button']]])
        ->and($between->fresh()->texts_translations)->toBe(['rematch_button' => ['hi' => $hindi]]);
});

it('calls no translation of a Duel text out of date for its reworded English', function () {
    $step = duelStepHolding(
        ['gate_title' => 'Save your run before {rival}'],
        ['gate_title' => ['fr' => 'Sauvegardez votre parcours avant d’affronter {rival}', 'ru' => 'Сохраните прогресс перед боем с {rival}', 'de' => 'Unser eigener Titel']],
    );
    $unit = "game_flow_steps:{$step->id}:gate_title";
    recordTranslationMadeFrom($unit, 'fr', 'Save your run before {rival}');
    recordTranslationMadeFrom($unit, 'ru', 'Save your run before {rival}');
    recordTranslationMadeFrom($unit, 'de', 'Before {rival}, save');

    rewordedTextsMigration()->up();

    expect(ProjectTranslationSource::query()->where('unit_id', $unit)->pluck('locale')->all())->toBe(['de']);
});

it('leaves a Duel step\'s texts the administrator wrote, in English and in each language', function () {
    $texts = ['gate_title' => 'Save it all before {rival} gets you', 'rematch_button' => 'Rematch with new pairs'];
    $translations = [
        'gate_title' => ['fr' => 'Notre propre titre', 'ru' => 'Сохраните прогресс перед боем с {rival}'],
        'next_button' => ['it' => 'Avanti: {rival}', 'de' => 'Weiter zu {rival}'],
    ];
    $step = duelStepHolding($texts, $translations);
    $lockVersion = GameFlow::query()->findOrFail($step->flow_id)->lock_version;

    rewordedTextsMigration()->up();
    $step->refresh();

    expect($step->texts)->toBe($texts)
        ->and($step->texts_translations)->toBe($translations)
        ->and(GameFlow::query()->findOrFail($step->flow_id)->lock_version)->toBe($lockVersion);
});

it('brings the new words to the Duel step a version froze in the old ones, and leaves the rest of the version as published', function () {
    $version = versionFrozenWithDuelTexts(
        ['gate_title' => 'Save your run before {rival}', 'rematch_button' => 'Our own rematch', 'next_button' => 'Next: {rival}'],
        [
            'gate_title' => ['fr' => 'Sauvegardez votre parcours avant d’affronter {rival}', 'ru' => 'Сохраните прогресс перед боем с {rival}'],
            'rematch_button' => ['it' => 'Rivincita su una nuova serie'],
            'next_button' => ['it' => 'La nostra sfida con {rival}'],
        ],
    );
    $before = $version->fresh()->snapshot;
    $untouched = GameVersion::factory()->create();
    $untouchedSnapshot = DB::table('game_versions')->where('id', $untouched->id)->value('snapshot');

    rewordedTextsMigration()->up();
    $texts = frozenDuelTexts($version);

    expect($texts['gate_title'])->toBe(['en' => 'Save your progress before you face {rival}', 'fr' => 'Sauvegardez votre progression avant d’affronter {rival}', 'ru' => 'Сохраните прогресс перед боем с {rival}'])
        ->and($texts['rematch_button'])->toBe(['en' => 'Our own rematch', 'it' => 'Rivincita con nuovi confronti'])
        ->and($texts['next_button'])->toBe(['en' => 'Next: {rival}', 'it' => 'La nostra sfida con {rival}']);

    foreach ($before['flow']['steps'] as $index => $step) {
        if ($step['type'] === GameFlowStepType::Duel->value) {
            $before['flow']['steps'][$index]['texts'] = $texts;
        }
    }

    expect($version->fresh()->snapshot)->toBe($before)
        ->and(DB::table('game_versions')->where('id', $untouched->id)->value('snapshot'))->toBe($untouchedSnapshot);
});

it('finds nothing more to do when it runs again', function () {
    pushMessage(PushKind::Overtaken)->forceFill([
        'title' => '{rival} passed you on {board}',
        'title_translations' => ['es' => '{rival} le ha superado en «{board}»'],
    ])->save();
    $step = duelStepHolding(['gate_title' => 'Save your run before {rival}'], ['gate_title' => ['fr' => 'Sauvegardez votre parcours avant d’affronter {rival}']]);
    recordTranslationMadeFrom("game_flow_steps:{$step->id}:gate_title", 'de', 'Before {rival}, save');
    duelStepHolding([], ['rematch_button' => ['hi' => 'नए सेट पर रीमैच']]);
    versionFrozenWithDuelTexts(['gate_title' => 'Save your run before {rival}', 'rematch_button' => 'Rematch with new pairs'], ['rematch_button' => ['hi' => 'नई तस्वीरों के साथ रीमैच']]);

    rewordedTextsMigration()->up();
    $once = rowsTheRewordingReads();
    rewordedTextsMigration()->up();

    expect(rowsTheRewordingReads())->toBe($once)
        ->and(pushMessage(PushKind::Overtaken)->title)->toBe('{rival} passed you on the “{board}” leaderboard');
});
