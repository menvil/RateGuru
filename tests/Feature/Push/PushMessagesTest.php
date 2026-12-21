<?php

use App\Actions\Translations\BackfillProjectTranslationsAction;
use App\Enums\PushKind;
use App\Filament\Pages\PushNotificationsPage;
use App\Filament\Support\TranslationSourceEditor;
use App\Models\PushMessage;
use App\Models\User;
use App\Support\Translations\ProjectContentSection;
use App\Support\Translations\ProjectTranslationCatalog;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * The pushes' texts (docs/architecture/push.md, "Texts"): one row a kind in
 * English, its languages lent by the deploy's backfill while the English is
 * still the shipped one, translated in Translation Center beside the rest of
 * the project's content, and its English edited on Growth → Notifications'
 * Messages, where a preview shows it in any language.
 */

function pushMessage(PushKind $kind): PushMessage
{
    return PushMessage::query()->where('kind', $kind->value)->sole();
}

it('starts every kind a person can be sent as shipped, in every language, the top of the day switched off', function () {
    expect(PushMessage::query()->orderBy('id')->pluck('kind')->map(fn (PushKind $kind): string => $kind->value)->all())
        ->toBe(array_map(fn (PushKind $kind): string => $kind->value, PushKind::messages()));

    foreach (PushKind::messages() as $kind) {
        $message = pushMessage($kind);

        expect($message->title)->toBe(config("push_messages.{$kind->value}.title.en"))
            ->and($message->body)->toBe(config("push_messages.{$kind->value}.body.en"))
            ->and($message->enabled)->toBe($kind !== PushKind::TopOfDay)
            ->and($message->title_translations)->toBe(array_diff_key(config("push_messages.{$kind->value}.title"), ['en' => true]))
            ->and($message->body_translations)->toHaveCount(count(config('locales.supported')) - 1);
    }
});

it('lends every installed language on deploy, never over a project\'s own translation or to English the project changed', function () {
    // As languages a later release adds find them: no translation yet, none ever lent.
    PushMessage::query()->update(['title_translations' => null, 'body_translations' => null, 'lent_locales' => null]);
    $rematch = pushMessage(PushKind::Rematch);
    $rematch->forceFill(['title_translations' => ['ru' => 'Наш собственный заголовок']])->save();
    pushMessage(PushKind::ComeBack)->forceFill(['title' => 'We miss you'])->save();

    app(BackfillProjectTranslationsAction::class)->handle();

    $newDuel = pushMessage(PushKind::NewDuel);
    $comeBack = pushMessage(PushKind::ComeBack);

    expect($newDuel->title_translations)->toHaveCount(count(config('locales.supported')) - 1)
        ->and($newDuel->title_translations['de'])->toBe(config('push_messages.new_duel.title.de'))
        ->and($newDuel->body_translations['ar'])->toBe(config('push_messages.new_duel.body.ar'))
        ->and($rematch->refresh()->title_translations['ru'])->toBe('Наш собственный заголовок')
        ->and($rematch->title_translations['de'])->toBe(config('push_messages.rematch.title.de'))
        ->and($comeBack->title_translations)->toBeNull()
        ->and($comeBack->body_translations['fr'])->toBe(config('push_messages.come_back.body.fr'));
});

it('lists the pushes\' texts in Translation Center in the order of their priority, and writes a translation where it lives', function () {
    $catalog = app(ProjectTranslationCatalog::class);
    $units = $catalog->unitsIn(ProjectContentSection::PushMessages);
    $title = collect($units)->firstWhere('key', 'rematch');

    expect(array_map(fn ($unit): string => $unit->key.':'.$unit->field, $units))->toBe(collect(PushKind::messages())->flatMap(fn (PushKind $kind): array => ["{$kind->value}:title", "{$kind->value}:body"])->all())
        ->and($title->reference)->toBe('{rival} is waiting for a rematch')
        ->and($title->maxLength)->toBe(60)
        ->and(TranslationSourceEditor::url($title))->toEndWith('/admin/notifications?tab=messages#push-message-rematch');

    DB::transaction(fn () => $catalog->write($title->id, 'es', '{rival} espera la revancha', fn () => null));

    expect(pushMessage(PushKind::Rematch)->title_translations['es'])->toBe('{rival} espera la revancha')
        ->and(pushMessage(PushKind::Rematch)->title_translations['de'])->toBe(config('push_messages.rematch.title.de'));
});

it('reads a text in a language, and in English where that language has none', function () {
    PushMessage::query()->update(['title_translations' => null, 'body_translations' => null]);
    $message = pushMessage(PushKind::Rematch);
    $message->forceFill(['title_translations' => ['ru' => '{rival} ждёт реванша', 'de' => '  ']])->save();

    expect($message->textIn('title', 'ru'))->toBe('{rival} ждёт реванша')
        ->and($message->textIn('title', 'de'))->toBe('{rival} is waiting for a rematch')
        ->and($message->textIn('body', 'ru'))->toBe($message->body)
        ->and($message->textIn('title', 'en'))->toBe('{rival} is waiting for a rematch');
});

it('saves a push\'s English and its switch, keeping its translations, which Translation Center then marks', function () {
    $message = pushMessage(PushKind::VotesWaiting);
    $message->forceFill(['title_translations' => ['ru' => 'Твои голоса ещё ждут']])->save();

    Livewire::actingAs(User::factory()->admin()->create())->withQueryParams(['tab' => 'messages'])->test(PushNotificationsPage::class)
        ->set('drafts.votes_waiting.title', '  Your votes wait for you  ')
        ->set('drafts.votes_waiting.enabled', false)
        ->call('saveMessage', 'votes_waiting')
        ->assertHasNoErrors()
        ->assertDispatched('rg-admin-toast', message: 'Votes waiting saved');

    expect($message->refresh()->title)->toBe('Your votes wait for you')
        ->and($message->enabled)->toBeFalse()
        ->and($message->title_translations)->toBe(['ru' => 'Твои голоса ещё ждут'])
        ->and($message->lock_version)->toBe(2);
});

it('refuses a blank text, and a save over someone else\'s', function () {
    $admin = User::factory()->admin()->create();
    $page = Livewire::actingAs($admin)->test(PushNotificationsPage::class);

    $page->set('drafts.rematch.title', '   ')->call('saveMessage', 'rematch')->assertHasErrors(['drafts.rematch.title' => 'required']);

    pushMessage(PushKind::Rematch)->forceFill(['lock_version' => 7])->save();

    $page->set('drafts.rematch.title', 'Mine')->call('saveMessage', 'rematch')
        ->assertDispatched('rg-admin-toast', tone: 'danger');

    expect(pushMessage(PushKind::Rematch)->title)->toBe('{rival} is waiting for a rematch');
});

it('previews every push in the chosen language with example values, and says when it would go in English', function () {
    PushMessage::query()->update(['title_translations' => null, 'body_translations' => null]);
    pushMessage(PushKind::NewDuel)->forceFill([
        'title_translations' => ['ru' => 'Новая дуэль в {game}'],
        'body_translations' => ['ru' => '{rival} ждёт тебя с новыми постами.'],
    ])->save();

    $html = Livewire::actingAs(User::factory()->admin()->create())->withQueryParams(['tab' => 'messages', 'preview' => 'ru'])->test(PushNotificationsPage::class)->html();

    expect($html)->toContain('aria-pressed="true"')
        ->and($html)->toMatch('/<button[^>]*rg-admin-tab[^>]*aria-pressed="true"[^>]*>\s*Messages/')
        ->and($html)->not->toContain('->all()')
        ->and($html)->not->toContain('rg-admin-input--invalid')
        ->and($html)->toContain('Новая дуэль в Trust Your Taste')
        ->and($html)->toContain('@mia ждёт тебя с новыми постами.')
        ->and($html)->toContain('id="push-message-top_of_day"')
        ->and($html)->toContain('Not fully translated into this language: what is missing goes out in English.')
        ->and($html)->toContain('Translated into 0 of 44 languages.');

    expect(Livewire::actingAs(User::factory()->admin()->create())->withQueryParams(['tab' => 'messages', 'preview' => 'xx'])->test(PushNotificationsPage::class)->get('previewLocale'))->toBe('en');
});

it('never lends a language again once the project has removed it, and makes the row of a kind a release adds', function () {
    $rematch = pushMessage(PushKind::Rematch);
    $translations = $rematch->title_translations;
    unset($translations['ja']);
    $rematch->forceFill(['title_translations' => $translations])->save();
    pushMessage(PushKind::TopOfDay)->delete();

    app(BackfillProjectTranslationsAction::class)->handle();

    $topOfDay = pushMessage(PushKind::TopOfDay);

    expect(pushMessage(PushKind::Rematch)->title_translations)->not->toHaveKey('ja')
        ->and($topOfDay->title)->toBe(config('push_messages.top_of_day.title.en'))
        ->and($topOfDay->enabled)->toBeFalse()
        ->and($topOfDay->body_translations['pl'])->toBe(config('push_messages.top_of_day.body.pl'))
        ->and($topOfDay->lent_locales)->toContain('title:ja', 'body:he');

    // A second run lends nothing more.
    $report = app(BackfillProjectTranslationsAction::class)->handle();

    expect(pushMessage(PushKind::Rematch)->title_translations)->not->toHaveKey('ja')
        ->and($report->filled)->toBe(0);
});

it('refuses a save whose switch the browser left out, rather than failing', function () {
    Livewire::actingAs(User::factory()->admin()->create())->test(PushNotificationsPage::class)
        ->set('drafts.new_duel', ['title' => 'A', 'body' => 'B'])
        ->call('saveMessage', 'new_duel')
        ->assertHasErrors(['drafts.new_duel.enabled' => 'required']);

    expect(pushMessage(PushKind::NewDuel)->title)->toBe(config('push_messages.new_duel.title.en'));
});

it('says a push would go in English when either of its texts is not translated into the previewed language', function () {
    $message = pushMessage(PushKind::Rematch);
    $body = $message->body_translations;
    unset($body['de']);
    $message->forceFill(['body_translations' => $body])->save();

    $html = Livewire::actingAs(User::factory()->admin()->create())->withQueryParams(['tab' => 'messages', 'preview' => 'de'])->test(PushNotificationsPage::class)->html();

    expect(substr_count($html, 'Not fully translated into this language: what is missing goes out in English.'))->toBe(1);
});

it('never lends a language the project has written or removed in Translation Center, even one it never lent', function () {
    PushMessage::query()->update(['title_translations' => null, 'body_translations' => null, 'lent_locales' => null]);
    $catalog = app(ProjectTranslationCatalog::class);
    $title = collect($catalog->unitsIn(ProjectContentSection::PushMessages))->firstWhere(fn ($unit): bool => $unit->key === 'rematch' && $unit->field === 'title');

    DB::transaction(fn () => $catalog->write($title->id, 'ja', 'ライバルが待ってる', fn () => null));
    DB::transaction(fn () => $catalog->write($title->id, 'ja', '', fn () => null));

    app(BackfillProjectTranslationsAction::class)->handle();

    expect(pushMessage(PushKind::Rematch)->title_translations)->not->toHaveKey('ja')
        ->and(pushMessage(PushKind::Rematch)->title_translations['ko'] ?? pushMessage(PushKind::Rematch)->title_translations['de'])->not->toBeNull();
});
