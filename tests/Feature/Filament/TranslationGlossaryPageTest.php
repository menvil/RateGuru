<?php

use App\Actions\Translations\ManageTranslationGlossaryAction;
use App\Filament\Pages\TranslationGlossaryPage;
use App\Models\ProjectSettings;
use App\Models\TranslationGlossaryTerm;
use App\Models\User;
use App\Support\TranslationEngine\Data\TranslationBatchRequest;
use App\Support\Translations\TranslationGlossary;
use Livewire\Livewire;

/*
 * Localization → Glossary (docs/architecture/translation-engine.md, "The
 * request"): the terms machine translations give a set form, added, changed
 * and removed one at a time by an administrator who manages the project's
 * translations, and read from then on.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->actingAs(User::factory()->admin()->create());
});

it('adds a term, for every language or one, and machine translations read it at once', function () {
    [$target] = twoTranslatedLocales();
    app(TranslationGlossary::class)->for($target, ['Guru']);

    Livewire::test(TranslationGlossaryPage::class)
        ->set('draft.term', ' Guru ')
        ->set('draft.form', 'Guru')
        ->call('saveTerm')
        ->assertHasNoErrors()
        ->assertSet('draft.term', '')
        ->set('draft.locale', $target)
        ->set('draft.term', 'XP')
        ->set('draft.form', 'EP')
        ->set('draft.note', 'Erfahrungspunkte')
        ->call('saveTerm')
        ->assertHasNoErrors()
        ->assertSee('Erfahrungspunkte');

    expect(TranslationGlossaryTerm::query()->orderBy('term')->get(['locale', 'term', 'form'])->toArray())->toBe([
        ['locale' => '*', 'term' => 'Guru', 'form' => 'Guru'],
        ['locale' => $target, 'term' => 'XP', 'form' => 'EP'],
    ])->and(app(TranslationGlossary::class)->for($target, ['Guru of XP']))->toBe(['Guru' => 'Guru', 'XP' => 'EP']);
});

it('refuses a term the language has already, in any case', function () {
    TranslationGlossaryTerm::query()->create(['locale' => '*', 'term' => 'XP', 'form' => 'XP']);

    Livewire::test(TranslationGlossaryPage::class)
        ->set('draft.term', 'xp')
        ->set('draft.form', 'xp')
        ->call('saveTerm')
        ->assertHasErrors(['draft.term']);

    expect(TranslationGlossaryTerm::query()->count())->toBe(1);
});

it('keeps a term and its form within what the translation engine takes', function () {
    Livewire::test(TranslationGlossaryPage::class)
        ->set('draft.term', 'Guru')
        ->set('draft.form', str_repeat('a', TranslationBatchRequest::MAX_GLOSSARY_ENTRY_LENGTH + 1))
        ->call('saveTerm')
        ->assertHasErrors(['draft.form']);

    expect(TranslationGlossaryTerm::query()->exists())->toBeFalse();
});

it('takes no more terms for a language than one request carries, those for every language counted', function () {
    [$target] = twoTranslatedLocales();
    TranslationGlossaryTerm::query()->insert(array_map(fn (int $n): array => ['locale' => $n % 2 === 0 ? '*' : $target, 'term' => "term{$n}", 'term_key' => "term{$n}", 'form' => "form{$n}", 'created_at' => now(), 'updated_at' => now()], range(1, TranslationBatchRequest::MAX_GLOSSARY_TERMS)));

    Livewire::test(TranslationGlossaryPage::class)
        ->set('draft.term', 'One more')
        ->set('draft.form', 'One more')
        ->call('saveTerm')
        ->assertHasErrors(['draft.term']);

    expect(TranslationGlossaryTerm::query()->count())->toBe(TranslationBatchRequest::MAX_GLOSSARY_TERMS);
});

it('counts a term moved to another language there, as a new one, and takes a term typed in either Unicode form as one', function () {
    [$target, $other] = twoTranslatedLocales();
    TranslationGlossaryTerm::query()->insert(array_map(fn (int $n): array => ['locale' => $target, 'term' => "term{$n}", 'term_key' => "term{$n}", 'form' => "form{$n}", 'created_at' => now(), 'updated_at' => now()], range(1, TranslationBatchRequest::MAX_GLOSSARY_TERMS)));
    $elsewhere = TranslationGlossaryTerm::query()->create(['locale' => $other, 'term' => 'Elsewhere', 'form' => 'Elsewhere']);
    $admin = User::factory()->admin()->create();

    // Moved into a language that is full: refused, as a new term there would be.
    expect(fn () => app(ManageTranslationGlossaryAction::class)->save($admin, $elsewhere->id, $target, 'Elsewhere', 'Elsewhere', null))->toThrow(InvalidArgumentException::class)
        ->and($elsewhere->fresh()->locale)->toBe($other);

    // "Café" composed, then decomposed: one term, kept composed, found in either form of the English.
    $composed = "Caf\u{00E9}";
    $decomposed = "Cafe\u{0301}";
    $cafe = app(ManageTranslationGlossaryAction::class)->save($admin, null, $other, $decomposed, 'Kafe', null);

    expect($cafe->term)->toBe($composed)
        ->and(fn () => app(ManageTranslationGlossaryAction::class)->save($admin, null, $other, $composed, 'Kafe', null))->toThrow(InvalidArgumentException::class)
        ->and(app(TranslationGlossary::class)->for($other, ["Meet me at the {$decomposed}."]))->toBe([$composed => 'Kafe']);
});

it('opens on the language in its address, a new term starting in it', function () {
    [$target] = twoTranslatedLocales();

    Livewire::withQueryParams(['language' => $target])->test(TranslationGlossaryPage::class)
        ->assertSet('draft.locale', $target);
    Livewire::withQueryParams(['language' => 'xx'])->test(TranslationGlossaryPage::class)
        ->assertSet('language', '')
        ->assertSet('draft.locale', '*');
});

it('changes a term and removes one', function () {
    $term = TranslationGlossaryTerm::query()->create(['locale' => '*', 'term' => 'Duel', 'form' => 'Duel']);
    $other = TranslationGlossaryTerm::query()->create(['locale' => '*', 'term' => 'Quest', 'form' => 'Quest']);

    Livewire::test(TranslationGlossaryPage::class)
        ->call('edit', $term->id)
        ->assertSet('draft.term', 'Duel')
        ->set('draft.form', 'Duell')
        ->call('saveTerm')
        ->assertHasNoErrors()
        ->call('remove', $other->id);

    expect(TranslationGlossaryTerm::query()->pluck('form', 'term')->all())->toBe(['Duel' => 'Duell']);
});

it('filters the terms by language', function () {
    [$target, $other] = twoTranslatedLocales();
    TranslationGlossaryTerm::query()->create(['locale' => $target, 'term' => 'Medal', 'form' => 'Medaille']);
    TranslationGlossaryTerm::query()->create(['locale' => $other, 'term' => 'Streak', 'form' => 'Série']);

    Livewire::test(TranslationGlossaryPage::class)
        ->set('language', $target)
        ->assertSee('Medaille')
        ->assertDontSee('Série')
        ->set('language', 'nonsense')
        ->assertSet('language', '');
});

it('is an administrator’s who manages the project’s translations', function () {
    $this->actingAs(User::factory()->create());

    $this->get(TranslationGlossaryPage::getUrl())->assertForbidden();
});
