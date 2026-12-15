<?php

use App\Actions\Translations\ManageTranslationGlossaryAction;
use App\Filament\Pages\TranslationGlossaryPage;
use App\Models\ProjectSettings;
use App\Models\TranslationGlossaryTerm;
use App\Models\User;
use App\Support\TranslationEngine\Data\TranslationBatchRequest;
use App\Support\Translations\TranslationGlossary;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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

it('keeps the language chosen for a term being written while the list is filtered', function () {
    [$target, $other] = twoTranslatedLocales();

    Livewire::test(TranslationGlossaryPage::class)
        ->set('language', $target)
        ->assertSet('draft.locale', $target)
        ->set('draft.term', 'XP')
        ->set('language', $other)
        ->assertSet('draft.locale', $target)
        ->set('draft.form', 'EP')
        ->call('saveTerm')
        ->assertHasNoErrors()
        // Saved, the next one starts in the language looked at again.
        ->assertSet('draft.locale', $other);

    expect(TranslationGlossaryTerm::query()->sole()->locale)->toBe($target);
});

it('is an administrator’s who manages the project’s translations', function () {
    $this->actingAs(User::factory()->create());
    $member = User::factory()->create();
    $term = TranslationGlossaryTerm::query()->create(['locale' => '*', 'term' => 'Guru', 'form' => 'Guru']);
    $glossary = app(ManageTranslationGlossaryAction::class);

    $this->get(TranslationGlossaryPage::getUrl())->assertForbidden();
    // Refused by the change itself, whoever asks it: nothing added, nothing removed.
    expect(fn () => $glossary->save($member, null, '*', 'XP', 'XP', null))->toThrow(AuthorizationException::class)
        ->and(fn () => $glossary->save($member, $term->id, '*', 'Guru', 'Gurú', null))->toThrow(AuthorizationException::class)
        ->and(fn () => $glossary->remove($member, $term->id))->toThrow(AuthorizationException::class)
        ->and(TranslationGlossaryTerm::query()->get(['term', 'form'])->toArray())->toBe([['term' => 'Guru', 'form' => 'Guru']]);
});

it('keeps apart terms that differ only by an accent, or that read as one number, on every database', function () {
    $admin = User::factory()->admin()->create();
    $glossary = app(ManageTranslationGlossaryAction::class);

    $glossary->save($admin, null, TranslationGlossary::EVERY_LANGUAGE, 'Cafe', 'Cafe', null);
    $glossary->save($admin, null, TranslationGlossary::EVERY_LANGUAGE, 'Café', 'Café', null);
    $glossary->save($admin, null, TranslationGlossary::EVERY_LANGUAGE, '100', '100', null);
    $glossary->save($admin, null, TranslationGlossary::EVERY_LANGUAGE, '1e2', '1e2', null);

    // Each database orders accents its own way: compared as a set.
    expect(TranslationGlossaryTerm::query()->pluck('term')->sort(fn (string $a, string $b): int => strcmp($a, $b))->values()->all())->toBe(['100', '1e2', 'Cafe', 'Café'])
        // The same term in another case is still one.
        ->and(fn () => $glossary->save($admin, null, TranslationGlossary::EVERY_LANGUAGE, 'CAFÉ', 'Café', null))->toThrow(InvalidArgumentException::class);
});

it('takes a term for the one it matches in a text in any case, and no other', function () {
    [$target] = twoTranslatedLocales();
    $admin = User::factory()->admin()->create();
    $glossary = app(ManageTranslationGlossaryAction::class);
    $glossary->save($admin, null, TranslationGlossary::EVERY_LANGUAGE, 'star', 'Stern', null);
    $glossary->save($admin, null, $target, 'ΟΔΟΣ', 'Weg', null);

    // A long "ſ" is an "s" in any case, a final "ς" a "σ", "ﬅ" an "ﬆ": the same terms, as a text found to use them.
    expect(fn () => $glossary->save($admin, null, TranslationGlossary::EVERY_LANGUAGE, 'ſtar', 'Stern', null))->toThrow(InvalidArgumentException::class, 'in the glossary already')
        ->and(TranslationGlossary::used('ſtar', ['A star']))->toBeTrue()
        ->and(TranslationGlossaryTerm::keyOf("\u{FB05}ar"))->toBe(TranslationGlossaryTerm::keyOf("\u{FB06}ar"))
        ->and(TranslationGlossary::used("\u{FB06}ar", ["A \u{FB05}ar"]))->toBeTrue()
        ->and(TranslationGlossary::used('star', ['A Starlet']))->toBeFalse()
        ->and(app(TranslationGlossary::class)->for($target, ['A star on the οδος']))->toBe(['star' => 'Stern', 'ΟΔΟΣ' => 'Weg']);
    // A dotted "İ" is a letter of its own there, as it is here.
    $glossary->save($admin, null, TranslationGlossary::EVERY_LANGUAGE, 'İzmir', 'İzmir', null);
    $glossary->save($admin, null, TranslationGlossary::EVERY_LANGUAGE, 'izmir', 'Izmir', null);

    expect(TranslationGlossaryTerm::query()->count())->toBe(4);
});

it('keeps a term as long as the engine takes, measured as it is kept', function () {
    // A hundred characters, its key folded one for one.
    app(ManageTranslationGlossaryAction::class)->save(User::factory()->admin()->create(), null, TranslationGlossary::EVERY_LANGUAGE, str_repeat('İ', 100), 'I', null);

    expect(mb_strlen(TranslationGlossaryTerm::query()->sole()->term_key))->toBe(100);

    // "̈́" composes into two characters: after 99 "a", one goes into an "ä" — a hundred, taken; after 99 "b", a
    // hundred and one, refused before the database would.
    Livewire::test(TranslationGlossaryPage::class)
        ->set('draft.term', str_repeat('a', 99)."\u{0344}")
        ->set('draft.form', 'A')
        ->call('saveTerm')
        ->assertHasNoErrors()
        ->set('draft.term', str_repeat('b', 99)."\u{0344}")
        ->set('draft.form', 'B')
        ->call('saveTerm')
        ->assertHasErrors(['draft.term' => 'max']);

    expect(TranslationGlossaryTerm::query()->count())->toBe(2)
        ->and(mb_strlen(TranslationGlossaryTerm::query()->where('form', 'A')->sole()->term))->toBe(100);
});

it('refuses a save while another change to the glossary holds it, to be tried again', function () {
    $held = Cache::lock('translations.glossary.writing', 10);
    $held->get();

    expect(fn () => app(ManageTranslationGlossaryAction::class)->save(User::factory()->admin()->create(), null, TranslationGlossary::EVERY_LANGUAGE, 'Guru', 'Guru', null))
        ->toThrow(InvalidArgumentException::class, 'Another change to the glossary is being saved');

    $held->release();
});

it('says a term removed while it is being changed was removed, never failing', function () {
    $admin = User::factory()->admin()->create();
    $term = app(ManageTranslationGlossaryAction::class)->save($admin, null, TranslationGlossary::EVERY_LANGUAGE, 'Guru', 'Guru', null);
    // Gone right after the glossary is read for the change.
    $gone = false;
    DB::listen(function ($query) use (&$gone, $term): void {
        if (! $gone && str_contains($query->sql, 'translation_glossary_terms') && str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
            $gone = true;
            TranslationGlossaryTerm::query()->whereKey($term->id)->delete();
        }
    });

    expect(fn () => app(ManageTranslationGlossaryAction::class)->save($admin, $term->id, TranslationGlossary::EVERY_LANGUAGE, 'Guru', 'Gurú', null))
        ->toThrow(InvalidArgumentException::class, 'removed meanwhile');
});
