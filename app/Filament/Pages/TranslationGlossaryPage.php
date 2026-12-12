<?php

namespace App\Filament\Pages;

use App\Actions\Translations\ManageTranslationGlossaryAction;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\TranslationGlossaryTerm;
use App\Models\User;
use App\Support\TranslationEngine\Data\TranslationBatchRequest;
use App\Support\Translations\TranslationGlossary;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Localization → Glossary (docs/admin/translation-center.md, "Glossary"): the
 * terms a machine translation must give a set form — a name every language
 * keeps as it is, a word one language always says one way — added, changed and
 * removed one at a time (ManageTranslationGlossaryAction). `draft` is the term
 * being added or changed; `language` filters the list.
 */
final class TranslationGlossaryPage extends Page
{
    protected string $view = 'filament.pages.translation-glossary';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::LOCALIZATION;

    protected static ?string $navigationLabel = 'Glossary';

    protected static ?string $title = 'Glossary';

    protected static ?string $slug = 'translation-glossary';

    protected static ?int $navigationSort = 25;

    /** Every term, a language's own, or `*` for those every language keeps. */
    #[Url]
    public mixed $language = '';

    /** @var array{id: int|null, locale: string, term: string, form: string, note: string} */
    public array $draft = ['id' => null, 'locale' => TranslationGlossary::EVERY_LANGUAGE, 'term' => '', 'form' => '', 'note' => ''];

    public static function canAccess(): bool
    {
        return Gate::allows('manage-project-settings');
    }

    public function mount(): void
    {
        $this->updatedLanguage();
    }

    public function updatedLanguage(): void
    {
        if (! is_string($this->language) || ($this->language !== '' && ! array_key_exists($this->language, self::languages()))) {
            $this->language = '';
        }

        // A new term starts in the language looked at.
        if ($this->draft['id'] === null && $this->language !== '') {
            $this->draft['locale'] = $this->language;
        }
    }

    public function edit(mixed $id): void
    {
        $term = is_numeric($id) ? TranslationGlossaryTerm::query()->find((int) $id) : null;

        if ($term === null) {
            return;
        }

        $this->draft = ['id' => $term->id, 'locale' => $term->locale, 'term' => $term->term, 'form' => $term->form, 'note' => (string) $term->note];
        $this->resetErrorBag();
    }

    public function cancel(): void
    {
        $this->draft = ['id' => null, 'locale' => is_string($this->language) && $this->language !== '' ? $this->language : TranslationGlossary::EVERY_LANGUAGE, 'term' => '', 'form' => '', 'note' => ''];
        $this->resetErrorBag();
    }

    public function saveTerm(): void
    {
        $draft = $this->validate([
            'draft.locale' => ['required', 'string', Rule::in(array_keys(self::languages()))],
            'draft.term' => ['required', 'string', 'max:'.TranslationBatchRequest::MAX_GLOSSARY_ENTRY_LENGTH],
            'draft.form' => ['required', 'string', 'max:'.TranslationBatchRequest::MAX_GLOSSARY_ENTRY_LENGTH],
            'draft.note' => ['nullable', 'string', 'max:300'],
        ], [
            'draft.locale.*' => 'Choose a language, or every language.',
            'draft.term.required' => 'Enter the English term.',
            'draft.term.max' => 'A term is '.TranslationBatchRequest::MAX_GLOSSARY_ENTRY_LENGTH.' characters at most.',
            'draft.form.required' => 'Enter the form a translation must give it: the term itself to keep it as it is.',
            'draft.form.max' => 'A form is '.TranslationBatchRequest::MAX_GLOSSARY_ENTRY_LENGTH.' characters at most.',
            'draft.note.max' => 'A note is 300 characters at most.',
        ])['draft'];
        $changing = $this->draft['id'] !== null;

        try {
            app(ManageTranslationGlossaryAction::class)->save($this->admin(), $changing ? (int) $this->draft['id'] : null, $draft['locale'], trim($draft['term']), trim($draft['form']), trim((string) ($draft['note'] ?? '')));
        } catch (InvalidArgumentException $exception) {
            $this->addError('draft.term', $exception->getMessage());

            return;
        }

        $this->dispatch('rg-admin-toast', message: $changing ? 'Term saved.' : 'Term added. Machine translations use it from now on.', tone: 'success');
        $this->cancel();
    }

    public function remove(mixed $id): void
    {
        if (! is_numeric($id)) {
            return;
        }

        app(ManageTranslationGlossaryAction::class)->remove($this->admin(), (int) $id);

        if ($this->draft['id'] === (int) $id) {
            $this->cancel();
        }

        $this->dispatch('rg-admin-toast', message: 'Term removed.', tone: 'success');
    }

    /**
     * Every language a term can be for: every language, then each installed one but English, as Translation Center
     * lists them.
     *
     * @return array<string, string> code => its name
     */
    public static function languages(): array
    {
        $languages = [TranslationGlossary::EVERY_LANGUAGE => 'Every language'];

        foreach (TranslationCenterPage::targets() as $code => $target) {
            $languages[$code] = "{$target['label']} — {$target['native']}";
        }

        return $languages;
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $languages = self::languages();
        $all = TranslationGlossaryTerm::query()->orderBy('term')->orderBy('locale')->get();

        return [
            'languages' => $languages,
            'terms' => $all->filter(fn (TranslationGlossaryTerm $term): bool => $this->language === '' || $term->locale === $this->language)->values(),
            'total' => $all->count(),
            'everywhere' => $all->where('locale', TranslationGlossary::EVERY_LANGUAGE)->count(),
            'withTerms' => $all->where('locale', '!=', TranslationGlossary::EVERY_LANGUAGE)->pluck('locale')->unique()->count(),
        ];
    }

    private function admin(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
