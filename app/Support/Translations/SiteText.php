<?php

namespace App\Support\Translations;

use App\Support\Locale\PluralForms;

/**
 * One line of the application's own text (lang/{locale}/*.php) in one
 * language: its key — the catalog, then the line's dotted key, as __() takes
 * it — the English it translates, and the language's text, or null when the
 * language has no such line.
 *
 * A line with a number is written as its forms joined by "|", in Laravel's
 * positional order; English having them is what makes a line plural, and
 * every language's text of it is read the same way. A form may carry a
 * Laravel condition ("{0}", "[2,*]"), which is how the form is chosen, not
 * part of its text, so it is left out of the forms (PluralForms::text()).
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

    /** Whether the language has no such line, so its visitors read the English (Laravel's fallback). */
    public function isMissing(): bool
    {
        return $this->translation === null;
    }

    /**
     * The line as a page showed it: its key, English and the language's text.
     * A check sent back with it is recorded only while the release still says
     * the same, so nobody marks right a text they never saw.
     *
     * Sixteen hexadecimal characters of the hash, 64 bits: plenty to tell one
     * release's text from the next, which is all it is for — it guards
     * against a text changed under the page, not against a guess. Site texts
     * sends one with each of its nine hundred lines, and a whole hash was
     * some forty per cent of the page as it travels.
     */
    public function fingerprint(): string
    {
        return substr(hash('sha256', implode("\0", [$this->key, $this->english, $this->translation ?? ''])), 0, 16);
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

        return array_map(fn (string $form): string => PluralForms::text($form), explode('|', $line));
    }
}
