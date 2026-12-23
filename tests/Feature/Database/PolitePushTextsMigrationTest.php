<?php

use App\Enums\PushKind;
use App\Models\ProjectTranslationSource;
use App\Models\PushMessage;

/*
 * The pushes' stored texts follow the repository's polite ones while nobody changed them: a project's own words stay,
 * a language it removed stays removed, and no translation is called out of date for an English that says the same.
 */

function politePushTextsMigration(): object
{
    return require database_path('migrations/2026_12_23_150000_address_people_politely_in_the_pushes.php');
}

function pushTextsOf(PushKind $kind): PushMessage
{
    return PushMessage::query()->where('kind', $kind->value)->sole();
}

it('turns each text still as shipped into the polite one, and leaves the project\'s own', function () {
    $message = pushTextsOf(PushKind::VotesWaiting);
    $message->forceFill([
        'body' => 'Sign in and they count right away.',
        'title_translations' => ['ru' => 'Твои голоса ещё ждут', 'de' => 'Unser eigener Titel'],
        'body_translations' => ['ru' => 'Войди в аккаунт — и они сразу засчитаются.', 'pl' => 'Nasz własny tekst.'],
    ])->save();

    politePushTextsMigration()->up();
    $message->refresh();

    expect($message->body)->toBe(config('push_messages.votes_waiting.body.en'))
        ->and($message->title_translations)->toBe(['ru' => config('push_messages.votes_waiting.title.ru'), 'de' => 'Unser eigener Titel'])
        ->and($message->body_translations)->toBe(['ru' => config('push_messages.votes_waiting.body.ru'), 'pl' => 'Nasz własny tekst.'])
        ->and($message->lock_version)->toBe(2)
        ->and($message->title_translations['ru'])->not->toBe('Твои голоса ещё ждут');
});

it('leaves English the project wrote, and still makes its shipped translations polite', function () {
    $message = pushTextsOf(PushKind::VotesWaiting);
    $message->forceFill(['body' => 'Come and count them.', 'body_translations' => ['ru' => 'Войди в аккаунт — и они сразу засчитаются.']])->save();

    politePushTextsMigration()->up();
    $message->refresh();

    expect($message->body)->toBe('Come and count them.')
        ->and($message->lock_version)->toBe(1)
        ->and($message->body_translations)->toBe(['ru' => config('push_messages.votes_waiting.body.ru')]);
});

it('changes nothing in a row as shipped now, or with no translations at all', function () {
    pushTextsOf(PushKind::Rematch)->forceFill(['title_translations' => null, 'body_translations' => null])->save();
    $before = PushMessage::query()->orderBy('id')->get()->toArray();

    politePushTextsMigration()->up();

    expect(PushMessage::query()->orderBy('id')->get()->toArray())->toBe($before);
});

it('forgets which English the translations of a reworded line were made from, and no other line\'s', function () {
    $message = pushTextsOf(PushKind::VotesWaiting);
    $message->forceFill(['body' => 'Sign in and they count right away.'])->save();

    foreach (['title', 'body'] as $field) {
        ProjectTranslationSource::query()->create(['unit_id' => "push_messages:{$message->id}:{$field}", 'locale' => 'ru', 'fingerprint' => str_repeat('a', 64), 'reference' => 'As it was.']);
    }

    politePushTextsMigration()->up();

    expect(ProjectTranslationSource::query()->pluck('unit_id')->all())->toBe(["push_messages:{$message->id}:title"]);
});
