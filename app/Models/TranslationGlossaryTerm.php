<?php

namespace App\Models;

use App\Support\Translations\TranslationGlossary;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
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
        // Once what changed it commits: a request reading the glossary meanwhile would keep it as it was before.
        static::saved(fn () => DB::afterCommit(fn () => TranslationGlossary::forget()));
        static::deleted(fn () => DB::afterCommit(fn () => TranslationGlossary::forget()));
    }

    /** A text in composed form (NFC): "é" one character, however it was typed. */
    public static function composed(string $text): string
    {
        $composed = Normalizer::normalize($text, Normalizer::FORM_C);

        return is_string($composed) ? $composed : $text;
    }

    /** A term as the glossary compares it: composed and in lower case. */
    public static function keyOf(string $term): string
    {
        return mb_strtolower(self::composed(trim($term)));
    }
}
