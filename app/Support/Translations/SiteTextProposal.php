<?php

namespace App\Support\Translations;

use App\Enums\SiteTextSuggestionKind;
use App\Exceptions\Translations\CannotSuggestSiteTextChangeException;
use App\Support\Locale\PluralForms;

/**
 * A proposed text for one line of the site's own text, held to what the line
 * has to be before anyone is asked to look at it — the checks the release's
 * own tests would make, so nothing accepted breaks one: the same
 * :placeholders as the English, every form a line with a number needs in the
 * language (its English keeps the forms it has), and no "|" in a line
 * without one. A proposal arrives as a line, or as its forms one by one;
 * either way it is one line here, forms joined by "|". Pure: no I/O.
 */
final class SiteTextProposal
{
    /** The longest a proposal may be, the longest line in the catalogs several times over. */
    public const int LIMIT = 2000;

    public function __construct(private readonly PluralForms $forms = new PluralForms) {}

    /**
     * The proposal as the line it would be, or why it cannot be.
     *
     * @throws CannotSuggestSiteTextChangeException
     */
    public function normalize(SiteText $text, SiteTextSuggestionKind $kind, string $locale, mixed $proposed): string
    {
        $parts = is_array($proposed) ? array_values($proposed) : [$proposed];

        if ($parts === [] || array_filter($parts, fn (mixed $part): bool => ! is_string($part)) !== []) {
            throw CannotSuggestSiteTextChangeException::becauseItIsEmpty();
        }

        $parts = array_map(fn (string $part): string => trim(str_replace("\r\n", "\n", $part)), $parts);
        $line = implode('|', $parts);
        $current = $kind === SiteTextSuggestionKind::English ? $text->english : (string) $text->translation;

        if (array_filter($parts, fn (string $part): bool => $part !== '') === []) {
            throw CannotSuggestSiteTextChangeException::becauseItIsEmpty();
        }

        if (mb_strlen($line) > self::LIMIT) {
            throw CannotSuggestSiteTextChangeException::becauseItIsTooLong(self::LIMIT);
        }

        $forms = explode('|', $line);
        $needed = ! $text->isPlural() ? 1 : ($kind === SiteTextSuggestionKind::English ? count($text->englishForms()) : $this->forms->count($locale));

        if (count($forms) !== $needed || in_array('', array_map(fn (string $form): string => trim(PluralForms::text($form)), $forms), true)) {
            throw CannotSuggestSiteTextChangeException::becauseFormsDiffer($needed);
        }

        $placeholders = $text->placeholders();

        if (self::placeholdersIn($line) !== $placeholders) {
            throw CannotSuggestSiteTextChangeException::becausePlaceholdersDiffer($placeholders);
        }

        if ($line === $current) {
            throw CannotSuggestSiteTextChangeException::becauseItIsUnchanged();
        }

        return $line;
    }

    /** @return list<string> */
    private static function placeholdersIn(string $line): array
    {
        preg_match_all('/:[a-zA-Z_][a-zA-Z0-9_]*/', $line, $matches);

        $placeholders = array_values(array_unique($matches[0]));
        sort($placeholders);

        return $placeholders;
    }
}
