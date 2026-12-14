<?php

namespace App\Support\Translations;

/**
 * One line of the application's own text (lang/{locale}/*.php) in one
 * language: its key — the catalog, then the line's dotted key, as __() takes
 * it — the English it translates, and the language's text, or null when the
 * language has no such line.
 *
 * A line with a number is written as its forms joined by "|", in Laravel's
 * positional order; English having them is what makes a line plural, and
 * every language's text of it is read the same way. A form may carry a
 * Laravel range prefix ("{0}", "[2,*]"), which is how the line is matched,
 * not part of its text, so it is left out of the forms.
 */
final readonly class SiteText
{
    public function __construct(
        public string $key,
        public string $catalog,
        public string $english,
        public ?string $translation,
    ) {}

    /** Whether the line counts something, read from its English. */
    public function isPlural(): bool
    {
        return str_contains($this->english, '|');
    }

    /** @return list<string> the English, form by form */
    public function englishForms(): array
    {
        return $this->forms($this->english);
    }

    /** @return list<string> the language's text, form by form; none when it has no such line */
    public function translationForms(): array
    {
        return $this->translation === null ? [] : $this->forms($this->translation);
    }

    /** Whether the language's text is the English unchanged — a name, often, or a line nobody translated. */
    public function isSameAsEnglish(): bool
    {
        return $this->translation === $this->english;
    }

    /**
     * The :placeholders the English carries, which every language has to keep
     * as they are — the ones TranslationCatalogInspector holds them to.
     *
     * @return list<string>
     */
    public function placeholders(): array
    {
        preg_match_all('/:[a-zA-Z_][a-zA-Z0-9_]*/', $this->english, $matches);

        $placeholders = array_values(array_unique($matches[0]));
        sort($placeholders);

        return $placeholders;
    }

    /** @return list<string> */
    private function forms(string $line): array
    {
        if (! $this->isPlural()) {
            return [$line];
        }

        return array_map(
            fn (string $form): string => trim((string) preg_replace('/^\s*(\{\d+\}|\[[^\]]*\])\s*/', '', $form)),
            explode('|', $line),
        );
    }
}
