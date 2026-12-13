<?php

namespace App\Support\Translations;

use App\Models\TranslationGlossaryTerm;
use Illuminate\Support\Facades\Cache;

/**
 * The translation glossary (docs/architecture/translation-engine.md, "The request"), as
 * a machine translation reads it: for one language, each term the English uses
 * and the form the translation must give it — the language's own entry over
 * one for every language. Only the terms the texts use go along, so a request
 * carries a few lines, not the whole glossary. Read from a cache, forgotten
 * whenever a term is saved or removed (TranslationGlossaryTerm).
 */
final class TranslationGlossary
{
    /** The language of a term every language keeps the same way. */
    public const string EVERY_LANGUAGE = '*';

    private const string CACHE_KEY = 'translations.glossary';

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @param  list<string>  $texts  the English a request translates
     * @return array<string, string> term => the form it must take
     */
    public function for(string $locale, array $texts): array
    {
        // By the term in any case, as the glossary keeps it: the language's own entry wins over the one for every
        // language, whichever was read first.
        $terms = [];

        foreach ($this->terms() as $row) {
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

        foreach ($glossary as $term => $form) {
            if (is_string($form) && self::used((string) $term, $texts)) {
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
        // Both composed: a text whose "é" was typed in two characters still uses "Café".
        $pattern = '/(?<![\p{L}\p{N}])'.preg_quote(TranslationGlossaryTerm::composed($term), '/').'(?![\p{L}\p{N}])/iu';

        foreach ($texts as $text) {
            if (preg_match($pattern, TranslationGlossaryTerm::composed($text)) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{locale: string, term: string, form: string}> */
    private function terms(): array
    {
        return Cache::remember(self::CACHE_KEY, 300, fn (): array => TranslationGlossaryTerm::query()->orderBy('term')->get(['locale', 'term', 'form'])
            ->map(fn (TranslationGlossaryTerm $term): array => ['locale' => $term->locale, 'term' => $term->term, 'form' => $term->form])
            ->values()->all());
    }
}
