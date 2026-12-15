<?php

namespace App\Support\Translations;

use App\Enums\SiteTextSuggestionKind;
use App\Exceptions\Translations\CannotSuggestSiteTextChangeException;
use App\Support\Locale\PluralForms;

/**
 * A proposed text for one line of the site's own text, held to what the line
 * has to be before anyone is asked to look at it — the checks the release's
 * own tests would make, so nothing accepted breaks one: the same
 * :placeholders as the English, the forms a line with a number takes in the
 * language — every one its rule has, or one for every number, or as many as
 * the line has now — while its English keeps the forms it has, and no "|" in
 * a line without one. A proposal arrives as a line, or as its forms one by
 * one, as the form in a row sends them: those come without the conditions
 * ("{1}", "[2,*]") the line chooses its forms by, which are given back to
 * them from the line as it is, form for form. Either way it is one line here,
 * each form trimmed, joined by "|". Pure: no I/O.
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

        $current = $kind === SiteTextSuggestionKind::English ? $text->english : (string) $text->translation;
        // A line typed whole is read form by form, each trimmed, as the line's own forms are.
        $parts = ! is_array($proposed) && $text->isPlural() ? explode('|', (string) $parts[0]) : $parts;
        $parts = array_map(fn (string $part): string => trim(str_replace("\r\n", "\n", $part)), $parts);

        if (is_array($proposed)) {
            $parts = self::withConditions($parts, $current);
        }

        $line = implode('|', $parts);

        if (array_filter($parts, fn (string $part): bool => $part !== '') === []) {
            throw CannotSuggestSiteTextChangeException::becauseItIsEmpty();
        }

        if (mb_strlen($line) > self::LIMIT) {
            throw CannotSuggestSiteTextChangeException::becauseItIsTooLong(self::LIMIT);
        }

        $forms = explode('|', $line);
        $needed = ! $text->isPlural() ? 1 : ($kind === SiteTextSuggestionKind::English ? count($text->englishForms()) : $this->forms->count($locale));
        $allowed = $kind === SiteTextSuggestionKind::English || ! $text->isPlural()
            ? [$needed]
            : array_values(array_unique([$needed, 1, ...($current === '' ? [] : [count(explode('|', $current))])]));

        if (! in_array(count($forms), $allowed, true) || in_array('', array_map(fn (string $form): string => trim(PluralForms::text($form)), $forms), true)) {
            throw CannotSuggestSiteTextChangeException::becauseFormsDiffer($needed);
        }

        $placeholders = $text->placeholders();

        if (self::placeholdersIn($line) !== $placeholders) {
            throw CannotSuggestSiteTextChangeException::becausePlaceholdersDiffer($placeholders);
        }

        if ($line === implode('|', array_map(trim(...), explode('|', $current)))) {
            throw CannotSuggestSiteTextChangeException::becauseItIsUnchanged();
        }

        return $line;
    }

    /**
     * Forms sent one by one, each given back the condition the line's form in
     * its place has; as they are when the line has other forms, or none.
     *
     * @param  list<string>  $parts
     * @return list<string>
     */
    private static function withConditions(array $parts, string $current): array
    {
        $now = $current === '' ? [] : explode('|', $current);

        if (count($now) !== count($parts)) {
            return $parts;
        }

        return array_map(function (string $part, string $form): string {
            $condition = PluralForms::condition($form);

            if ($condition === '' || str_starts_with($part, trim($condition))) {
                return $part;
            }

            // The condition as the line writes it, the space after it included.
            $rest = substr($form, strlen($condition));

            return ltrim($condition.substr($rest, 0, strlen($rest) - strlen(ltrim($rest)))).$part;
        }, $parts, $now);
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
