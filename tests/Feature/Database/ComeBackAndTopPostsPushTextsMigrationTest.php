<?php

use App\Enums\PushKind;
use App\Models\ProjectTranslationSource;
use App\Models\PushMessage;

/*
 * The come-back push stops promising new duels and posts nothing checks are there, and the top push a day's top five
 * the page it opens does not show. The new words reach a row still holding the old ones as shipped, in English and in
 * every language; what the project wrote stays, and a translation of the old English the new words did not reach is
 * left out of date for the translators to see.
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

it('brings the new words to the pushes still as shipped, in English and in each language', function () {
    $comeBack = pushHolding(PushKind::ComeBack, [
        'title' => 'New posts are waiting for you',
        'title_translations' => ['ru' => 'Вас ждут новые посты', 'uk' => 'На вас чекають нові дописи', 'de' => 'Neue Beiträge warten auf Sie'],
        'body' => 'Fresh duels and posts since your last visit. Come and vote.',
        'body_translations' => ['ru' => 'С вашего прошлого визита появились новые дуэли и посты. Заходите голосовать.', 'es' => 'Desde su última visita hay nuevos duelos y publicaciones. Venga a votar.'],
    ]);
    $top = pushHolding(PushKind::TopOfDay, [
        'title' => 'Top 5 of the day',
        'title_translations' => ['ru' => 'Топ-5 за день', 'uk' => 'Топ-5 за день', 'de' => 'Top 5 des Tages'],
        'body' => 'The posts people voted on most today.',
        'body_translations' => ['uk' => 'Дописи, за які сьогодні голосували найчастіше.', 'es' => 'Las publicaciones que más votos recibieron hoy.'],
    ]);

    comeBackAndTopPostsMigration()->up();

    expect($comeBack->fresh())
        ->title->toBe('Come back and vote')
        ->title_translations->toBe(['ru' => 'Заходите голосовать', 'uk' => 'Заходьте голосувати', 'de' => 'Schauen Sie wieder vorbei und stimmen Sie ab'])
        ->body->toBe('Browse the feed and vote for the posts you like.')
        ->body_translations->toBe(['ru' => 'Посмотрите ленту и проголосуйте за понравившиеся посты.', 'es' => 'Eche un vistazo a las publicaciones y vote por las que le gusten.'])
        ->lock_version->toBe($comeBack->lock_version + 1)
        ->and($top->fresh())
        ->title->toBe('Top posts')
        ->title_translations->toBe(['ru' => 'Лучшие посты', 'uk' => 'Найкращі дописи', 'de' => 'Top-Beiträge'])
        ->body->toBe('See the top-rated posts on the site.')
        ->body_translations->toBe(['uk' => 'Перегляньте дописи з найвищим рейтингом.', 'es' => 'Vea las publicaciones mejor valoradas del sitio.']);
});

it('brings every language the old words were shipped in, and ships the words it brings', function () {
    $push = (new ReflectionClass(comeBackAndTopPostsMigration()))->getConstant('PUSH');

    foreach (['come_back', 'top_of_day'] as $kind) {
        foreach (['title', 'body'] as $field) {
            expect(array_keys($push[$kind][$field]))->toEqualCanonicalizing(array_keys(config('locales.supported')));

            foreach ($push[$kind][$field] as $locale => $pair) {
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

it('records a reworded language as lent should the row not have it so, and keeps every language it lent', function () {
    $message = pushHolding(PushKind::TopOfDay, [
        'title' => 'Top 5 of the day',
        'title_translations' => ['de' => 'Top 5 des Tages', 'fr' => 'Notre propre titre'],
        'lent_locales' => ['title:fr', 'body:it'],
    ]);

    comeBackAndTopPostsMigration()->up();

    expect($message->fresh()->lent_locales)->toBe(['title:fr', 'body:it', 'title:de']);
});

it('leaves out of date every translation of the old English it did not reword, and no other', function () {
    $message = pushHolding(PushKind::ComeBack, [
        'title' => 'New posts are waiting for you',
        'title_translations' => ['ru' => 'Вас ждут новые посты', 'de' => 'Neue Beiträge warten auf Sie', 'it' => 'Un titolo tutto nostro', 'fr' => 'Notre propre titre'],
    ]);
    $unit = "push_messages:{$message->id}:title";
    // Russian and German as shipped, Italian a project's own translation of the same English, French of another.
    recordTranslationMadeFrom($unit, 'ru', 'New posts are waiting for you');
    recordTranslationMadeFrom($unit, 'de', 'New posts are waiting for you');
    recordTranslationMadeFrom($unit, 'it', 'New posts are waiting for you');
    recordTranslationMadeFrom($unit, 'fr', 'Our own title before');

    comeBackAndTopPostsMigration()->up();

    expect(ProjectTranslationSource::query()->where('unit_id', $unit)->orderBy('locale')->pluck('reference', 'locale')->all())
        ->toBe(['fr' => 'Our own title before', 'it' => 'New posts are waiting for you']);
});

it('counts a reworded language as made from the new English an administrator had already put in its words', function () {
    $message = pushHolding(PushKind::ComeBack, [
        'title' => 'Come back and vote',
        'title_translations' => ['ru' => 'Вас ждут новые посты', 'it' => 'Un titolo tutto nostro'],
    ]);
    $unit = "push_messages:{$message->id}:title";
    recordTranslationMadeFrom($unit, 'ru', 'New posts are waiting for you');
    recordTranslationMadeFrom($unit, 'it', 'New posts are waiting for you');

    comeBackAndTopPostsMigration()->up();

    expect($message->fresh()->title_translations)->toBe(['ru' => 'Заходите голосовать', 'it' => 'Un titolo tutto nostro'])
        ->and(ProjectTranslationSource::query()->where('unit_id', $unit)->pluck('reference', 'locale')->all())
        ->toBe(['it' => 'New posts are waiting for you']);
});

it('changes nothing in the pushes as they are shipped now, however often it runs', function () {
    pushHolding(PushKind::TopOfDay, ['title' => 'Top 5 of the day']);
    comeBackAndTopPostsMigration()->up();
    $once = PushMessage::query()->orderBy('id')->get()->toArray();

    comeBackAndTopPostsMigration()->up();

    expect(PushMessage::query()->orderBy('id')->get()->toArray())->toBe($once)
        ->and(pushMessage(PushKind::TopOfDay)->title)->toBe('Top posts');
});
