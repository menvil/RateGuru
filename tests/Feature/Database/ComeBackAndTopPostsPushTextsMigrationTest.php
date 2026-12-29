<?php

use App\Enums\PushKind;
use App\Models\ProjectTranslationSource;
use App\Models\PushMessage;

/*
 * The come-back push stops promising new duels and posts nothing checks are there, and the top push a day's top five
 * the page it opens does not show. The new words reach a row still holding the old ones as shipped, in English and in
 * each language reworded; what the project wrote stays, and every translation made from the old English is left
 * out of date for the translators to see.
 */

function comeBackAndTopPostsMigration(): object
{
    return require database_path('migrations/2026_12_29_200000_reword_the_come_back_and_top_posts_pushes_in_their_rows.php');
}

/** The push's row holding these texts, as an older release left them. */
function pushHolding(PushKind $kind, array $texts): PushMessage
{
    $message = pushMessage($kind);
    $message->forceFill($texts)->save();

    return $message->fresh();
}

it('brings the new words to the pushes still as shipped, in English, Russian and Ukrainian', function () {
    $comeBack = pushHolding(PushKind::ComeBack, [
        'title' => 'New posts are waiting for you',
        'title_translations' => ['ru' => 'Вас ждут новые посты', 'uk' => 'На вас чекають нові дописи', 'de' => 'Neue Beiträge warten auf Sie'],
        'body' => 'Fresh duels and posts since your last visit. Come and vote.',
        'body_translations' => ['ru' => 'С вашего прошлого визита появились новые дуэли и посты. Заходите голосовать.'],
    ]);
    $top = pushHolding(PushKind::TopOfDay, [
        'title' => 'Top 5 of the day',
        'title_translations' => ['ru' => 'Топ-5 за день', 'uk' => 'Топ-5 за день'],
        'body' => 'The posts people voted on most today.',
        'body_translations' => ['uk' => 'Дописи, за які сьогодні голосували найчастіше.'],
    ]);

    comeBackAndTopPostsMigration()->up();

    expect($comeBack->fresh())
        ->title->toBe('Come back and vote')
        // German is left for its translators: it still says what the old English did.
        ->title_translations->toBe(['ru' => 'Заходите голосовать', 'uk' => 'Заходьте голосувати', 'de' => 'Neue Beiträge warten auf Sie'])
        ->body->toBe('Browse the feed and vote for the posts you like.')
        ->body_translations->toBe(['ru' => 'Посмотрите ленту и проголосуйте за понравившиеся посты.'])
        ->lock_version->toBe($comeBack->lock_version + 1)
        ->and($top->fresh())
        ->title->toBe('Top posts')
        ->title_translations->toBe(['ru' => 'Лучшие посты', 'uk' => 'Найкращі дописи'])
        ->body->toBe('See the top-rated posts on the site.')
        ->body_translations->toBe(['uk' => 'Перегляньте дописи з найвищим рейтингом.']);
});

it('ships the words it brings', function () {
    foreach (['come_back', 'top_of_day'] as $kind) {
        foreach ((new ReflectionClass(comeBackAndTopPostsMigration()))->getConstant('PUSH')[$kind] as $field => $languages) {
            foreach ($languages as $locale => $pair) {
                expect(config("push_messages.{$kind}.{$field}.{$locale}"))->toBe(array_values($pair)[0]);
            }
        }
    }
});

it('leaves the texts the project wrote, and adds no language', function () {
    $message = pushHolding(PushKind::ComeBack, [
        'title' => 'We miss you',
        'title_translations' => ['ru' => 'Мы скучаем'],
        'body_translations' => ['ru' => 'С вашего прошлого визита появились новые дуэли и посты. Заходите голосовать.', 'pl' => 'Nasz własny tekst.'],
    ]);
    $lockVersion = $message->lock_version;

    comeBackAndTopPostsMigration()->up();

    expect($message->fresh())
        ->title->toBe('We miss you')
        ->title_translations->toBe(['ru' => 'Мы скучаем'])
        ->body_translations->toBe(['ru' => 'Посмотрите ленту и проголосуйте за понравившиеся посты.', 'pl' => 'Nasz własny tekst.'])
        ->lock_version->toBe($lockVersion);
});

it('leaves every translation of the old English out of date but the ones it rewords', function () {
    $message = pushHolding(PushKind::ComeBack, [
        'title' => 'New posts are waiting for you',
        'title_translations' => ['ru' => 'Вас ждут новые посты', 'de' => 'Neue Beiträge warten auf Sie', 'fr' => 'Notre propre titre'],
    ]);
    $unit = "push_messages:{$message->id}:title";
    recordTranslationMadeFrom($unit, 'ru', 'New posts are waiting for you');
    recordTranslationMadeFrom($unit, 'de', 'New posts are waiting for you');
    recordTranslationMadeFrom($unit, 'fr', 'Our own title before');

    comeBackAndTopPostsMigration()->up();

    expect(ProjectTranslationSource::query()->where('unit_id', $unit)->orderBy('locale')->pluck('reference', 'locale')->all())
        ->toBe(['de' => 'New posts are waiting for you', 'fr' => 'Our own title before']);
});

it('changes nothing in the pushes as they are shipped now, however often it runs', function () {
    pushHolding(PushKind::TopOfDay, ['title' => 'Top 5 of the day']);
    comeBackAndTopPostsMigration()->up();
    $once = PushMessage::query()->orderBy('id')->get()->toArray();

    comeBackAndTopPostsMigration()->up();

    expect(PushMessage::query()->orderBy('id')->get()->toArray())->toBe($once)
        ->and(pushMessage(PushKind::TopOfDay)->title)->toBe('Top posts');
});
