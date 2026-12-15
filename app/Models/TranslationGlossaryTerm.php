<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Normalizer;

/**
 * A glossary term (TranslationGlossary): the English term, the form a
 * translation into `locale` must give it — `*` for every language — and a note
 * for whoever reads the glossary.
 *
 * @property int $id
 * @property string $locale
 * @property string $term
 * @property string $term_key
 * @property string $form
 * @property string|null $note
 */
class TranslationGlossaryTerm extends Model
{
    protected $fillable = ['locale', 'term', 'form', 'note'];

    protected static function booted(): void
    {
        // Kept composed, and compared by its key: a term typed in decomposed form is the same term, and found in text.
        static::saving(function (self $entry): void {
            $entry->term = self::composed(trim($entry->term));
            $entry->term_key = self::keyOf($entry->term);
        });
    }

    /** A text in composed form (NFC): "é" one character, however it was typed. */
    public static function composed(string $text): string
    {
        $composed = Normalizer::normalize($text, Normalizer::FORM_C);

        return is_string($composed) ? $composed : $text;
    }

    /**
     * A term as the glossary compares it: folded (folded()). A text is searched for it folded the same way
     * (TranslationGlossary::used()), so two terms with one key are one term there too, and two with two keys never.
     */
    public static function keyOf(string $term): string
    {
        return self::folded(trim($term));
    }

    /**
     * A text composed, its case folded — "XP" an "xp", "ſ" an "s", "ς" a "σ" — by PHP's own Unicode tables, one
     * character for one: as long as the text, each letter still a letter.
     */
    public static function folded(string $text): string
    {
        return mb_convert_case(self::composed($text), MB_CASE_FOLD_SIMPLE);
    }
}
