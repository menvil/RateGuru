<?php

namespace App\Support\Translations;

use App\Models\TranslationGlossaryTerm;

/**
 * The translation glossary (docs/architecture/translation-engine.md, "The request"), as
 * a machine translation reads it: for one language, each term the English uses
 * and the form the translation must give it — the language's own entry over
 * one for every language. Only the terms the texts use go along, so a request
 * carries a few lines, not the whole glossary. Read as committed for each
 * request — a few rows a language, beside a call to the engine — so a term
 * saved or removed counts from the next request on.
 */
final class TranslationGlossary
{
    /** The language of a term every language keeps the same way. */
    public const string EVERY_LANGUAGE = '*';

    /**
     * @param  list<string>  $texts  the English a request translates
     * @return array<string, string> term => the form it must take
     */
    public function for(string $locale, array $texts): array
    {
        // By the term in any case, as the glossary keeps it: the language's own entry wins over the one for every
        // language, whichever was read first.
        $terms = [];

        foreach ($this->terms($locale) as $row) {
            $key = TranslationGlossaryTerm::keyOf($row['term']);

            if (($row['locale'] === self::EVERY_LANGUAGE && ! isset($terms[$key])) || $row['locale'] === $locale) {
                $terms[$key] = [$row['term'], $row['form']];
            }
        }

        $glossary = [];

        foreach ($terms as [$term, $form]) {
            $glossary[$term] = $form;
        }

        return self::usedBy($glossary, $texts);
    }

    /**
     * The entries of a glossary the texts use — a request's for one chunk of it, which needs only its own items'.
     *
     * @param  array<array-key, mixed>  $glossary
     * @param  list<string>  $texts
     * @return array<string, string>
     */
    public static function usedBy(array $glossary, array $texts): array
    {
        $used = [];
        $folded = array_map(TranslationGlossaryTerm::folded(...), $texts);

        foreach ($glossary as $term => $form) {
            if (is_string($form) && self::foundIn((string) $term, $folded)) {
                $used[(string) $term] = $form;
            }
        }

        return $used;
    }

    /**
     * Whether a text uses a term: as a word of its own, in any case.
     *
     * @param  list<string>  $texts
     */
    public static function used(string $term, array $texts): bool
    {
        return self::foundIn($term, array_map(TranslationGlossaryTerm::folded(...), $texts));
    }

    /**
     * Both folded as the glossary keys a term (TranslationGlossaryTerm::keyOf()), then compared as they are: a text
     * whose "é" was typed in two characters still uses "Café", and the search takes for one term just what the
     * glossary does — whatever Unicode the regular expressions know.
     *
     * @param  list<string>  $folded  texts, folded
     */
    private static function foundIn(string $term, array $folded): bool
    {
        $pattern = '/(?<![\p{L}\p{N}])'.preg_quote(TranslationGlossaryTerm::keyOf($term), '/').'(?![\p{L}\p{N}])/u';

        foreach ($folded as $text) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{locale: string, term: string, form: string}> */
    private function terms(string $locale): array
    {
        return array_values(TranslationGlossaryTerm::query()->whereIn('locale', [$locale, self::EVERY_LANGUAGE])->orderBy('id')->get(['locale', 'term', 'form'])
            ->map(fn (TranslationGlossaryTerm $term): array => ['locale' => $term->locale, 'term' => $term->term, 'form' => $term->form])
            ->all());
    }
}
