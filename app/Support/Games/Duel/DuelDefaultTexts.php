<?php

namespace App\Support\Games\Duel;

use App\Enums\GameFlowStepType;
use App\Support\Games\Snapshot\LocalizedText;
use Illuminate\Translation\Translator;

/**
 * A Duel step's texts in the site's own words (games.duel.*), in each
 * language, as an administrator writes them: {rival}, {target} and {count}
 * for the site's :rival, :target and :count, and a line with plural forms in
 * the form it takes for three — the ladder's usual rivals, a usual target.
 *
 * A new Duel step starts with them in English (GameFlowStepType::defaultTexts)
 * and in every other language (SaveGameFlowAction), so the Flow tab shows
 * them and Translation Center lists them translated. A text still in these
 * words is said in the site's own line, its plural form chosen for the
 * number it is about (DuelTexts); a text the administrator changed is said
 * as written.
 */
final class DuelDefaultTexts
{
    /** The number a line with plural forms is written for. */
    private const NUMBER = 3;

    private const PLACEHOLDERS = [':rival' => '{rival}', ':target' => '{target}', ':count' => '{count}'];

    /** @var array<string, array<string, string>> by language */
    private static array $read = [];

    /**
     * The texts in one language, by text key; a language that has no line
     * for one leaves it out.
     *
     * @return array<string, string>
     */
    public static function in(string $locale): array
    {
        if (isset(self::$read[$locale])) {
            return self::$read[$locale];
        }

        $texts = [];
        $translator = app(Translator::class);

        foreach (array_keys(GameFlowStepType::Duel->texts()) as $key) {
            // The language's own line, never English in its place.
            $line = $translator->get('games.duel.'.$key, [], $locale, false);

            if (! is_string($line) || $line === 'games.duel.'.$key) {
                continue;
            }

            if (str_contains($line, '|')) {
                // The translator's own rules: the languages Laravel has none for included (PluralSelector).
                $line = $translator->getSelector()->choose($line, self::NUMBER, $locale);
            }

            $texts[$key] = strtr($line, self::PLACEHOLDERS);
        }

        return self::$read[$locale] = $texts;
    }

    /**
     * The other languages of the texts still in the site's English words:
     * each in the site's own words, by text key and language.
     *
     * @param  array<string, string>  $english  by text key
     * @param  list<string>  $locales  the languages to translate into
     * @return array<string, array<string, string>>
     */
    public static function translationsOf(array $english, array $locales): array
    {
        $defaults = self::in(LocalizedText::REFERENCE);
        $translations = [];

        foreach ($english as $key => $text) {
            if (! isset($defaults[$key]) || $text !== $defaults[$key]) {
                continue;
            }

            foreach ($locales as $locale) {
                $own = $locale === LocalizedText::REFERENCE ? null : (self::in($locale)[$key] ?? null);

                if ($own !== null) {
                    $translations[$key][$locale] = $own;
                }
            }
        }

        return $translations;
    }

    /**
     * Whether a text, in the player's language, is still the site's own
     * words: its translation there as the site has it, or with none there,
     * its English as the site has it.
     */
    public static function untouched(LocalizedText $text, string $key, string $locale): bool
    {
        $values = $text->toArray();
        $own = $values[$locale] ?? null;

        return $own !== null
            ? $own === (self::in($locale)[$key] ?? null)
            : ($values[LocalizedText::REFERENCE] ?? null) === (self::in(LocalizedText::REFERENCE)[$key] ?? null);
    }
}
