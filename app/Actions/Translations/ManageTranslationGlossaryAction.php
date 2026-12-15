<?php

namespace App\Actions\Translations;

use App\Models\TranslationGlossaryTerm;
use App\Models\User;
use App\Support\TranslationEngine\Data\TranslationBatchRequest;
use App\Support\Translations\TranslationGlossary;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Adds, changes and removes the translation glossary's terms (Localization →
 * Glossary, docs/architecture/translation-engine.md "The request"), for an administrator
 * who manages the project's translations. A term is one per language, whatever
 * its case: "XP" and "xp" are the same term.
 */
final class ManageTranslationGlossaryAction
{
    /** The lock one save of a term holds while it counts and writes. */
    private const string WRITING = 'translations.glossary.writing';

    /** @throws InvalidArgumentException when the language has the term already */
    public function save(User $actor, ?int $id, string $locale, string $term, string $form, ?string $note): TranslationGlossaryTerm
    {
        Gate::forUser($actor)->authorize('manage-project-settings');

        // One save at a time, held before the glossary is read and until it commits: two saved at once are counted one
        // after the other, so neither passes the most because the other was not there yet — a lock on rows there are
        // would not hold back a row being added, nor anything while the glossary is empty.
        return Cache::lock(self::WRITING, 10)->block(5, fn (): TranslationGlossaryTerm => DB::transaction(function () use ($id, $locale, $term, $form, $note): TranslationGlossaryTerm {
            $rows = TranslationGlossaryTerm::query()->get(['id', 'locale', 'term_key']);
            $others = $rows->when($id !== null, fn ($all) => $all->where('id', '!=', $id));
            $key = TranslationGlossaryTerm::keyOf($term);

            // Compared as text: "100" and "1e2" are two terms, never one number.
            if ($others->where('locale', $locale)->contains(fn (TranslationGlossaryTerm $row): bool => $row->term_key === $key)) {
                throw new InvalidArgumentException('This term is in the glossary already for that language.');
            }

            // A language's own terms and those for every language go together: no more than one request takes. A term
            // moved to another language counts there, as a new one does.
            $current = $id === null ? null : ($rows->firstWhere('id', $id) ?? throw new InvalidArgumentException('This term was removed meanwhile.'));

            if (($current === null || $current->locale !== $locale) && self::reach($others->pluck('locale')->all(), $locale) >= TranslationBatchRequest::MAX_GLOSSARY_TERMS) {
                throw new InvalidArgumentException('The glossary is full for that language: '.TranslationBatchRequest::MAX_GLOSSARY_TERMS.' terms with those for every language. Remove one first.');
            }

            $entry = $id === null ? new TranslationGlossaryTerm : TranslationGlossaryTerm::query()->findOrFail($id);

            try {
                $entry->fill(['locale' => $locale, 'term' => $term, 'form' => $form, 'note' => $note === '' ? null : $note])->save();
            } catch (UniqueConstraintViolationException) {
                throw new InvalidArgumentException('This term is in the glossary already for that language.');
            }

            return $entry;
        }));
    }

    /**
     * The most terms one language reads: its own and every language's — for every language, the fullest language's.
     *
     * @param  list<string>  $locales  the language of each term there is
     */
    private static function reach(array $locales, string $locale): int
    {
        $counts = collect($locales)->countBy();
        $everywhere = (int) $counts->get(TranslationGlossary::EVERY_LANGUAGE, 0);
        $own = $locale === TranslationGlossary::EVERY_LANGUAGE
            ? (int) ($counts->except(TranslationGlossary::EVERY_LANGUAGE)->max() ?? 0)
            : (int) $counts->get($locale, 0);

        return $everywhere + $own;
    }

    public function remove(User $actor, int $id): void
    {
        Gate::forUser($actor)->authorize('manage-project-settings');

        TranslationGlossaryTerm::query()->whereKey($id)->first()?->delete();
    }
}
