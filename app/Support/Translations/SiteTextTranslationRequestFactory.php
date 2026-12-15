<?php

namespace App\Support\Translations;

use App\Support\Locale\LanguageRules;
use App\Support\Locale\LocaleManager;
use App\Support\Locale\PluralForms;
use App\Support\TranslationEngine\Data\TranslationBatchRequest;
use App\Support\TranslationEngine\Data\TranslationItem;
use App\Support\TranslationEngine\Enums\TranslationDataClassification;
use App\Support\TranslationEngine\Exceptions\InvalidTranslationRequestException;

/**
 * Describes one line of the site's own text to the translation engine, for a
 * draft in one language — everything taken from the release's catalogs as
 * they are, never from the browser.
 *
 * A line without a number is one item: its English, what it is (the area it
 * belongs to, its key, the files that use it) and how the other languages say
 * it. A line with a number is one item per form the language needs, in the
 * language's order, each with which numbers it is for, translated from the
 * English one of those numbers shows: the one that keeps every placeholder any
 * of them keeps, then the smallest number above zero. So French's "0, 1"
 * starts from ":count vote", not from the English for 0, ":count votes"; and
 * Ukrainian's "1, 21, 31…" starts from what English says for 21, with its
 * :count, not from an English "{1}" written for exactly one without it. The
 * engine translates a text, as it always does, and the forms come back as many
 * as the language has, never parsed out of one answer; the other languages'
 * lines, written in their own forms, are left out there.
 *
 * Each item lists the placeholders its English has, which the engine keeps
 * literally or refuses.
 */
final class SiteTextTranslationRequestFactory
{
    /** How many files a line's context names at most. */
    private const int USAGES_SHOWN = 5;

    public function __construct(
        private readonly SiteTextCatalog $catalog,
        private readonly SiteTextUsages $usages,
        private readonly PluralForms $forms,
        private readonly LocaleManager $locales,
    ) {}

    /** @throws InvalidTranslationRequestException when the line cannot be described to the engine */
    public function make(SiteText $text, string $locale): TranslationBatchRequest
    {
        return new TranslationBatchRequest(
            // Named so a translator cannot mistake the script or variant: Serbian is sr-Cyrl, not Latin.
            LanguageRules::translationLocale($locale),
            TranslationDataClassification::PublicContent,
            $text->isPlural() ? $this->formItems($text, $locale) : [$this->item($text->key, $text, $text->english, $this->context($text), $this->otherLanguages($text, $locale))],
            [],
        );
    }

    /** @return list<TranslationItem> one per form of the language, in its order */
    private function formItems(SiteText $text, string $locale): array
    {
        $numbers = $this->forms->numbersByForm($locale);
        $names = $this->forms->names($locale, implode('|', array_fill(0, count($numbers), 'x')));
        $items = [];

        foreach ($numbers as $index => $shown) {
            $for = count($numbers) === 1 ? 'every number' : 'numbers like '.$names[$index];

            $items[] = $this->item(
                "{$text->key}#{$index}",
                $text,
                $this->englishFor($text, $shown),
                $this->context($text)."\nForm: what the line says for {$for}",
            );
        }

        return $items;
    }

    /**
     * The English a form of the target is translated from: of what English
     * says for each of the form's numbers, the one with the most of the line's
     * placeholders, then the one for the smallest number above zero.
     *
     * @param  list<int>  $numbers
     */
    private function englishFor(SiteText $text, array $numbers): string
    {
        $best = null;

        foreach ($numbers as $number) {
            $english = $this->forms->textFor($text->english, $number, TranslationCatalogInspector::REFERENCE_LOCALE);
            $rank = [
                count(array_filter($text->placeholders(), fn (string $placeholder): bool => str_contains($english, $placeholder))),
                $number > 0 ? -$number : PHP_INT_MIN,
            ];

            if ($best === null || $rank > $best[0]) {
                $best = [$rank, $english];
            }
        }

        return $best[1] ?? $text->english;
    }

    /** @param  array<string, string>  $others */
    private function item(string $id, SiteText $text, string $english, string $context, array $others = []): TranslationItem
    {
        return new TranslationItem(
            id: $id,
            sourceLocale: TranslationCatalogInspector::REFERENCE_LOCALE,
            sourceText: $english,
            contentType: "site_texts.{$text->catalog}",
            multiline: str_contains($english, "\n"),
            context: $context,
            placeholders: array_values(array_filter($text->placeholders(), fn (string $placeholder): bool => str_contains($english, $placeholder))),
            existingTranslations: $others,
        );
    }

    /** What the line is and where it is used, in a few labelled lines. */
    private function context(SiteText $text): string
    {
        $usages = $this->usages->of($text->key);

        return implode("\n", array_filter([
            'Section: Site text — '.SiteTextCatalog::areaLabel($text->catalog),
            ($description = SiteTextCatalog::areaDescription($text->catalog)) !== null ? "Area: {$description}" : null,
            "Key: {$text->key}",
            $usages === [] ? null : 'Used in: '.implode(', ', array_slice($usages, 0, self::USAGES_SHOWN)),
        ]));
    }

    /**
     * How the other installed languages say the line, as context: never
     * English, never the target, never a language that lacks it. Within the
     * project's own budget, in installed order.
     *
     * @return array<string, string>
     */
    private function otherLanguages(SiteText $text, string $target): array
    {
        $others = [];
        $used = 0;

        foreach (array_keys($this->locales->supported()) as $locale) {
            if ($locale === TranslationCatalogInspector::REFERENCE_LOCALE || $locale === $target) {
                continue;
            }

            $translation = $this->catalog->find($text->key, $locale)?->translation;

            if ($translation === null || trim($translation) === '' || $used + mb_strlen($translation) > ProjectTranslationRequestFactory::CONTEXT_TRANSLATIONS_BUDGET) {
                continue;
            }

            $others[$locale] = $translation;
            $used += mb_strlen($translation);
        }

        return $others;
    }
}
