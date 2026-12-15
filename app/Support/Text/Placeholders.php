<?php

namespace App\Support\Text;

/**
 * The placeholders a translation lost (docs/architecture/translation-engine.md,
 * "The request"): each one its English has that the translation does not keep
 * verbatim — in every one of its forms, where it gives one form for each
 * number, separated by `|`, as a tiered medal's description does; a form
 * without `{count}` would show no number for the counts it stands for.
 */
final class Placeholders
{
    /**
     * @param  list<string>  $placeholders
     * @return list<string>
     */
    public static function lost(array $placeholders, string $text, bool $pluralForms = false): array
    {
        $forms = $pluralForms ? explode('|', $text) : [$text];
        $lost = [];

        foreach ($forms as $form) {
            foreach ($placeholders as $placeholder) {
                if (! str_contains($form, $placeholder)) {
                    $lost[$placeholder] = true;
                }
            }
        }

        return array_keys($lost);
    }
}
