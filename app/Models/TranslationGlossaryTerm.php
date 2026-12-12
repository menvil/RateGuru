<?php

namespace App\Models;

use App\Support\Translations\TranslationGlossary;
use Illuminate\Database\Eloquent\Model;

/**
 * A glossary term (TranslationGlossary): the English term, the form a
 * translation into `locale` must give it — `*` for every language — and a note
 * for whoever reads the glossary.
 *
 * @property int $id
 * @property string $locale
 * @property string $term
 * @property string $form
 * @property string|null $note
 */
class TranslationGlossaryTerm extends Model
{
    protected $fillable = ['locale', 'term', 'form', 'note'];

    protected static function booted(): void
    {
        static::saved(fn () => TranslationGlossary::forget());
        static::deleted(fn () => TranslationGlossary::forget());
    }
}
