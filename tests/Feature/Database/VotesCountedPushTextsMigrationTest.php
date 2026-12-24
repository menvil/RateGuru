<?php

use App\Enums\PushKind;
use App\Models\ProjectTranslationSource;
use App\Models\PushMessage;
use App\Support\Translations\Generation\ProjectTranslationSourceFingerprint;

/*
 * The push about votes not counted yet, kept in the database, says what gets them counted once it is still as shipped:
 * a project's own words stay.
 */

function votesCountedPushTextsMigration(): object
{
    return require database_path('migrations/2026_12_24_120000_say_in_the_pushes_what_gets_votes_counted.php');
}

it('no longer promises that logging in counts the votes, and leaves what the project wrote', function () {
    $message = PushMessage::query()->where('kind', PushKind::VotesWaiting->value)->sole();
    $message->forceFill([
        'title' => 'Your votes are still waiting',
        'title_translations' => ['ru' => 'Ваши голоса ещё ждут', 'de' => 'Unser eigener Titel'],
        'body' => 'Log in and they count right away.',
        'body_translations' => ['ru' => 'Войдите в аккаунт — и они сразу засчитаются.', 'pl' => 'Nasz własny tekst.'],
    ])->save();

    votesCountedPushTextsMigration()->up();
    $message->refresh();

    expect($message->title)->toBe('Your votes are not counted yet')
        ->and($message->title_translations)->toBe(['ru' => 'Ваши голоса ещё не засчитаны', 'de' => 'Unser eigener Titel'])
        ->and($message->body)->toBe('Log in or confirm your email so we can count them.')
        ->and($message->body_translations)->toBe(['ru' => 'Войдите или подтвердите почту, чтобы мы их засчитали.', 'pl' => 'Nasz własny tekst.']);
});

it('leaves out of date the translation a project wrote from the English that promised too much', function () {
    $message = PushMessage::query()->where('kind', PushKind::VotesWaiting->value)->sole();
    $old = 'Log in and they count right away.';
    $message->forceFill(['body' => $old, 'body_translations' => ['ru' => 'Войдите в аккаунт — и они сразу засчитаются.', 'pl' => 'Nasz własny tekst.']])->save();

    $madeFromOld = fn (string $locale) => ProjectTranslationSource::query()->create([
        'unit_id' => "push_messages:{$message->id}:body", 'locale' => $locale, 'reference' => $old,
        'fingerprint' => ProjectTranslationSourceFingerprint::for("push_messages:{$message->id}:body", $old),
    ]);
    $madeFromOld('ru');
    $madeFromOld('pl');

    votesCountedPushTextsMigration()->up();

    expect(ProjectTranslationSource::query()->pluck('locale')->all())->toBe(['pl']);
});

it('changes nothing in the pushes as they are shipped now', function () {
    $before = PushMessage::query()->orderBy('id')->get()->toArray();

    votesCountedPushTextsMigration()->up();

    expect(PushMessage::query()->orderBy('id')->get()->toArray())->toBe($before);
});
