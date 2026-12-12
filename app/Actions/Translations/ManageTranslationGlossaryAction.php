<?php

namespace App\Actions\Translations;

use App\Models\TranslationGlossaryTerm;
use App\Models\User;
use App\Support\TranslationEngine\Data\TranslationBatchRequest;
use App\Support\Translations\TranslationGlossary;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Adds, changes and removes the translation glossary's terms (Localization →
 * Glossary, docs/admin/translation-center.md "Glossary"), for an administrator
 * who manages the project's translations. A term is one per language, whatever
 * its case: "XP" and "xp" are the same term.
 */
final class ManageTranslationGlossaryAction
{
    /** @throws InvalidArgumentException when the language has the term already */
    public function save(User $actor, ?int $id, string $locale, string $term, string $form, ?string $note): TranslationGlossaryTerm
    {
        Gate::forUser($actor)->authorize('manage-project-settings');

        // A language's terms are a few dozen: compared here, in any case, rather than in SQL.
        $taken = TranslationGlossaryTerm::query()->where('locale', $locale)->when($id !== null, fn ($query) => $query->whereKeyNot($id))
            ->pluck('term')->contains(fn (string $each): bool => mb_strtolower($each) === mb_strtolower($term));

        if ($taken) {
            throw new InvalidArgumentException('This term is in the glossary already for that language.');
        }

        // A language's own terms and those for every language go together: no more than one request takes.
        if ($id === null && $this->reach($locale) >= TranslationBatchRequest::MAX_GLOSSARY_TERMS) {
            throw new InvalidArgumentException('The glossary is full for that language: '.TranslationBatchRequest::MAX_GLOSSARY_TERMS.' terms with those for every language. Remove one first.');
        }

        $entry = $id === null ? new TranslationGlossaryTerm : TranslationGlossaryTerm::query()->findOrFail($id);

        try {
            $entry->fill(['locale' => $locale, 'term' => $term, 'form' => $form, 'note' => $note === '' ? null : $note])->save();
        } catch (UniqueConstraintViolationException) {
            throw new InvalidArgumentException('This term is in the glossary already for that language.');
        }

        return $entry;
    }

    /** The most terms one language reads: its own and every language's — for every language, the fullest language's. */
    private function reach(string $locale): int
    {
        $counts = TranslationGlossaryTerm::query()->pluck('locale')->countBy();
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
