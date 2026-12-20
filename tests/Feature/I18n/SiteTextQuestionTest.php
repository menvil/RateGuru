<?php

use App\Actions\Translations\AnswerSiteTextQuestionAction;
use App\Actions\Translations\AskAboutSiteTextAction;
use App\Actions\Translations\BatchSiteTextSuggestionsAction;
use App\Actions\Translations\DecideSiteTextSuggestionAction;
use App\Actions\Translations\SaveSiteTextNoteAction;
use App\Actions\Translations\SuggestSiteTextChangeAction;
use App\Enums\SiteTextSuggestionKind;
use App\Enums\SiteTextSuggestionStatus;
use App\Filament\Pages\SiteTextsPage;
use App\Filament\Pages\SiteTextSuggestionsPage;
use App\Models\ProjectSettings;
use App\Models\SiteTextNote;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Support\Translations\SiteTextBatchFile;
use Livewire\Livewire;

/**
 * Questions about a line of the site's own text, answered by an
 * administrator — the answer kept as the line's note when asked to — and the
 * notes for translators, shown to everyone who translates the line. Neither
 * changes the site, nor goes into lang/ or a batch file.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
});

it('records a question about a line, waiting to be answered, replacing the asker\'s earlier one', function () {
    $translator = User::factory()->translator()->create();
    $first = askAbout($translator, 'ui.nav.hot', 'bg', 'Is it about temperature?');
    $second = askAbout($translator, 'ui.nav.hot', 'bg', "  Is \"hot\" about popularity\r\nor time?  ");

    expect($second->only(['locale', 'key', 'proposed', 'why', 'current']))->toBe(['locale' => 'bg', 'key' => 'ui.nav.hot', 'proposed' => '', 'why' => "Is \"hot\" about popularity\nor time?", 'current' => trans('ui.nav.hot', [], 'bg')])
        ->and($second->kind)->toBe(SiteTextSuggestionKind::Question)
        ->and($second->status)->toBe(SiteTextSuggestionStatus::Open)
        ->and($first->fresh()->status)->toBe(SiteTextSuggestionStatus::Withdrawn);
});

it('refuses a question that is empty or too long, from someone who does not translate, or on a line changed since', function () {
    $translator = User::factory()->translator()->create();

    expect(siteTextRefusal(fn () => askAbout($translator, 'ui.nav.hot', 'bg', '  ')))->toBe('no_question')
        ->and(siteTextRefusal(fn () => askAbout($translator, 'ui.nav.hot', 'bg', str_repeat('a', AskAboutSiteTextAction::LIMIT + 1))))->toBe('no_question')
        ->and(siteTextRefusal(fn () => askAbout(User::factory()->moderator()->create(), 'ui.nav.hot', 'bg', 'Why?')))->toBe('not_allowed')
        ->and(siteTextRefusal(fn () => app(AskAboutSiteTextAction::class)->handle($translator, 'ui.nav.hot', 'bg', 'Why?', 'stale')))->toBe('changed')
        // A question is asked, never suggested as a change.
        ->and(siteTextRefusal(fn () => app(SuggestSiteTextChangeAction::class)->handle($translator, 'ui.nav.hot', 'bg', 'question', 'x', null, siteText('ui.nav.hot', 'bg')->fingerprint())))->toBe('unknown_text')
        ->and(SiteTextSuggestion::query()->count())->toBe(0);
});

it('answers a question, keeping the answer as the line\'s note when asked to; a question is never accepted or rejected', function () {
    $admin = User::factory()->admin()->create();
    $question = askAbout(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'Popularity or temperature?');
    $other = askAbout(User::factory()->translator()->create(), 'ui.nav.hot', 'uk', 'Same here?');

    expect(siteTextRefusal(fn () => app(DecideSiteTextSuggestionAction::class)->accept($admin, $question->id)))->toBe('a_question')
        ->and(siteTextRefusal(fn () => app(DecideSiteTextSuggestionAction::class)->reject($admin, $question->id, 'No')))->toBe('a_question')
        ->and(siteTextRefusal(fn () => app(AnswerSiteTextQuestionAction::class)->handle($admin, $question->id, ' ')))->toBe('no_answer')
        ->and(siteTextRefusal(fn () => app(AnswerSiteTextQuestionAction::class)->handle(User::factory()->translator()->create(), $question->id, 'Popularity.')))->toBe('not_allowed');

    $answered = app(AnswerSiteTextQuestionAction::class)->handle($admin, $question->id, 'Popularity: what many read now.', true);
    app(AnswerSiteTextQuestionAction::class)->handle($admin, (string) $other->id, 'Yes.');

    expect($answered->status)->toBe(SiteTextSuggestionStatus::Answered)
        ->and($answered->only(['answer', 'decided_by']))->toBe(['answer' => 'Popularity: what many read now.', 'decided_by' => $admin->id])
        ->and($answered->closed_at)->not->toBeNull()
        ->and(SiteTextNote::query()->sole()->only(['key', 'note', 'updated_by']))->toBe(['key' => 'ui.nav.hot', 'note' => 'Popularity: what many read now.', 'updated_by' => $admin->id])
        ->and(siteTextRefusal(fn () => app(AnswerSiteTextQuestionAction::class)->handle($admin, $question->id, 'Again.')))->toBe('not_a_question');
});

it('keeps a line\'s note for every language, written and taken away by an administrator only, never in a batch file', function () {
    $admin = User::factory()->admin()->create();

    app(SaveSiteTextNoteAction::class)->handle($admin, 'ui.nav.hot', '  Means popular right now.  ');

    expect(SiteTextNote::query()->sole()->note)->toBe('Means popular right now.')
        ->and(siteTextRefusal(fn () => app(SaveSiteTextNoteAction::class)->handle(User::factory()->translator()->create(), 'ui.nav.hot', 'x')))->toBe('not_allowed')
        ->and(siteTextRefusal(fn () => app(SaveSiteTextNoteAction::class)->handle($admin, 'ui.nav.cold', 'x')))->toBe('unknown_text')
        ->and(siteTextRefusal(fn () => app(SaveSiteTextNoteAction::class)->handle($admin, 'ui.nav.hot', str_repeat('a', SaveSiteTextNoteAction::LIMIT + 1))))->toBe('note_too_long')
        ->and(SiteTextBatchFile::INSTRUCTIONS)->not->toContain('note');

    app(SaveSiteTextNoteAction::class)->handle($admin, 'ui.nav.hot', '');

    expect(SiteTextNote::query()->count())->toBe(0);
});

it('lets a translator ask from a line\'s row and read the answer there, the line\'s note shown to them', function () {
    $translator = User::factory()->translator()->create();
    $this->actingAs($translator);
    SiteTextNote::query()->create(['key' => 'ui.nav.hot', 'note' => 'Means popular right now.', 'updated_by' => User::factory()->admin()->create()->id]);
    $page = Livewire::withQueryParams(['locale' => 'bg'])->test(SiteTextsPage::class);

    $page->call('askQuestion', 'ui.nav.hot', 'bg', 'Popularity?', siteText('ui.nav.hot', 'bg')->fingerprint())
        ->assertReturned(fn (array $answer): bool => $answer['asked'] === true && $answer['mine']['note'] === 'Your question · waiting for an answer' && $answer['mine']['proposed'] === 'Popularity?')
        ->call('askQuestion', 'ui.nav.hot', 'bg', '', siteText('ui.nav.hot', 'bg')->fingerprint())
        ->assertReturned(fn (array $answer): bool => $answer['asked'] === false && $answer['field'] === true);

    app(AnswerSiteTextQuestionAction::class)->handle(User::factory()->admin()->create(), SiteTextSuggestion::query()->sole()->id, 'Yes.');

    $text = collect(Livewire::withQueryParams(['locale' => 'bg'])->test(SiteTextsPage::class)->viewData('lines'))->firstWhere('key', 'ui.nav.hot');

    expect(collect($text['mine'])->firstWhere('kind', 'question'))->toMatchArray(['note' => 'Your question · answered', 'proposed' => 'Popularity?', 'answer' => 'Yes.'])
        ->and($text['lineNote'])->toBe('Means popular right now.')
        // The row shows the note it is sent.
        ->and((string) livewireFragment(Livewire::withQueryParams(['locale' => 'bg'])->test(SiteTextsPage::class), "//*[@role='table']/template[@x-for='text in pageTexts']"))->toContain('x-text="text.lineNote"');

    $page->call('context', 'ui.nav.hot', 'bg')->assertReturned(fn (array $context): bool => $context['note']['text'] === 'Means popular right now.' && $context['canEditNote'] === false);
    $page->call('saveNote', 'ui.nav.hot', 'Mine now')->assertReturned(fn (array $answer): bool => $answer['saved'] === false);
});

it('lets an administrator write a line\'s note in the drawer, and answer a question on the Suggestions page', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $question = askAbout(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'Popularity?');

    Livewire::withQueryParams(['locale' => 'bg'])->test(SiteTextsPage::class)
        ->call('saveNote', 'ui.nav.hot', 'Means popular right now.')
        ->assertReturned(fn (array $answer): bool => $answer['saved'] === true && $answer['note']['text'] === 'Means popular right now.');

    $page = Livewire::test(SiteTextSuggestionsPage::class);

    expect($page->html())->toContain('Question')->toContain('Popularity?');

    $page->call('startAnswer', $question->id)
        ->call('answerQuestion')
        ->assertHasErrors('answer')
        ->set('answer', 'Yes, what many read now.')
        ->set('keepAsNote', true)
        ->call('answerQuestion')
        ->assertDispatched('rg-admin-toast', tone: 'success');

    expect($question->fresh()->status)->toBe(SiteTextSuggestionStatus::Answered)
        ->and(SiteTextNote::query()->sole()->note)->toBe('Yes, what many read now.')
        ->and(Livewire::withQueryParams(['tab' => 'history'])->test(SiteTextSuggestionsPage::class)->html())->toContain('Answer: Yes, what many read now.');
});

it('leaves a question open while a change to its line is accepted, and lets its asker withdraw it', function () {
    $admin = User::factory()->admin()->create();
    $asker = User::factory()->translator()->create();
    $question = askAbout($asker, 'ui.nav.hot', 'bg', 'Popularity?');
    $change = app(SuggestSiteTextChangeAction::class)->handle(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'translation', 'Актуални', null, siteText('ui.nav.hot', 'bg')->fingerprint());

    app(DecideSiteTextSuggestionAction::class)->accept($admin, $change->id);

    expect($question->fresh()->status)->toBe(SiteTextSuggestionStatus::Open)
        ->and(siteTextRefusal(fn () => app(DecideSiteTextSuggestionAction::class)->withdraw(User::factory()->translator()->create(), $question->id)))->toBe('not_allowed');

    app(DecideSiteTextSuggestionAction::class)->withdraw($asker, $question->id);

    expect($question->fresh()->status)->toBe(SiteTextSuggestionStatus::Withdrawn);
});

it('keeps an answer as the line\'s note only when asked to, replacing the note there was', function () {
    $admin = User::factory()->admin()->create();
    SiteTextNote::query()->create(['key' => 'ui.nav.hot', 'note' => 'The old note.', 'updated_by' => $admin->id]);

    app(AnswerSiteTextQuestionAction::class)->handle($admin, askAbout(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'A?')->id, 'Not kept.');

    expect(SiteTextNote::query()->sole()->note)->toBe('The old note.');

    app(AnswerSiteTextQuestionAction::class)->handle($admin, askAbout(User::factory()->translator()->create(), 'ui.nav.hot', 'uk', 'B?')->id, 'Kept.', true);

    expect(SiteTextNote::query()->sole()->note)->toBe('Kept.');
});

it('saves a note only over the note its writer saw', function () {
    $admin = User::factory()->admin()->create();
    app(SaveSiteTextNoteAction::class)->handle($admin, 'ui.nav.hot', 'First.', '');

    expect(siteTextRefusal(fn () => app(SaveSiteTextNoteAction::class)->handle($admin, 'ui.nav.hot', 'Mine.', '')))->toBe('note_changed')
        ->and(siteTextRefusal(fn () => app(SaveSiteTextNoteAction::class)->handle($admin, 'ui.nav.hot', '', 'Not what it says.')))->toBe('note_changed')
        ->and(SiteTextNote::query()->sole()->note)->toBe('First.');

    app(SaveSiteTextNoteAction::class)->handle($admin, 'ui.nav.hot', 'Second.', 'First.');

    expect(SiteTextNote::query()->sole()->note)->toBe('Second.');
});

it('puts no note in a batch file', function () {
    $admin = User::factory()->admin()->create();
    app(SaveSiteTextNoteAction::class)->handle($admin, 'ui.nav.hot', 'A note nobody ships.');
    $change = app(SuggestSiteTextChangeAction::class)->handle(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'translation', 'Актуални', null, siteText('ui.nav.hot', 'bg')->fingerprint());
    app(DecideSiteTextSuggestionAction::class)->accept($admin, $change->id);
    $batch = app(BatchSiteTextSuggestionsAction::class)->create($admin);

    expect(app(SiteTextBatchFile::class)->json($batch))->not->toContain('A note nobody ships.')->toContain('Актуални');
});

it('deletes an answered question 12 months after it was answered, and not before', function () {
    $admin = User::factory()->admin()->create();
    $old = app(AnswerSiteTextQuestionAction::class)->handle($admin, askAbout(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'Old?')->id, 'Yes.');
    $old->update(['closed_at' => now()->subMonths(12)->subDay()]);
    $recent = app(AnswerSiteTextQuestionAction::class)->handle($admin, askAbout(User::factory()->translator()->create(), 'ui.nav.hot', 'uk', 'Recent?')->id, 'Yes.');

    $this->artisan('translations:purge-reviews')->assertSuccessful();

    expect($old->fresh())->toBeNull()
        ->and($recent->fresh())->not->toBeNull();
});

it('offers a waiting question an answer, never a decision, and answers it once however often it is sent', function () {
    $this->actingAs(User::factory()->admin()->create());
    $question = askAbout(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'Popularity?');
    $page = Livewire::test(SiteTextSuggestionsPage::class);
    $row = (string) livewireFragment($page, "//*[@data-suggestion='{$question->id}']");

    expect($row)->toContain('Answer')->not->toContain('accept(')->not->toContain('startReject(');

    $page->call('startAnswer', $question->id)->call('cancel')->assertSet('answering', null);

    $page->call('startAnswer', $question->id)
        ->set('answer', 'Yes.')
        ->call('answerQuestion')
        ->assertDispatched('rg-admin-toast', tone: 'success')
        ->call('answerQuestion')
        ->assertNotDispatched('rg-admin-toast', tone: 'error');

    expect($question->fresh()->status)->toBe(SiteTextSuggestionStatus::Answered);
});

it('keeps an answer as the note only over the note the answer form showed, and refuses a note written first where there was none', function () {
    $admin = User::factory()->admin()->create();
    $question = askAbout(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'A?');
    SiteTextNote::query()->create(['key' => 'ui.nav.hot', 'note' => 'Written meanwhile.', 'updated_by' => $admin->id]);

    expect(siteTextRefusal(fn () => app(AnswerSiteTextQuestionAction::class)->handle($admin, $question->id, 'Kept?', true, '')))->toBe('note_changed')
        ->and($question->fresh()->status)->toBe(SiteTextSuggestionStatus::Open)
        ->and(SiteTextNote::query()->sole()->note)->toBe('Written meanwhile.');

    app(AnswerSiteTextQuestionAction::class)->handle($admin, $question->id, 'Kept.', true, 'Written meanwhile.');

    expect(SiteTextNote::query()->sole()->note)->toBe('Kept.');
});

it('answers a question about a line the release took out, but never keeps the answer as that line\'s note', function () {
    $admin = User::factory()->admin()->create();
    $question = askAbout(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'A?');
    SiteTextSuggestion::query()->whereKey($question->id)->update(['key' => 'ui.nav.taken_out']);

    expect(siteTextRefusal(fn () => app(AnswerSiteTextQuestionAction::class)->handle($admin, $question->id, 'Kept?', true, '')))->toBe('unknown_text')
        ->and($question->fresh()->status)->toBe(SiteTextSuggestionStatus::Open)
        ->and(SiteTextNote::query()->count())->toBe(0);

    app(AnswerSiteTextQuestionAction::class)->handle($admin, $question->id, 'Answered.');

    expect($question->fresh()->status)->toBe(SiteTextSuggestionStatus::Answered);
});
