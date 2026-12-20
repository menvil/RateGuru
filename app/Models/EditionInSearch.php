<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A language edition search engines are offered now: since when, and since
 * when its language has been short of fully translated, while it still is
 * (SearchableEditions). Written only by KeepEditionsInSearchAction.
 *
 * @property string $locale
 * @property Carbon $entered_at
 * @property Carbon|null $failing_since
 */
class EditionInSearch extends Model
{
    protected $table = 'editions_in_search';

    protected $primaryKey = 'locale';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    /**
     * Of these languages, those in search as the last reading left them, in
     * the order given: what a page goes by while a reading is being worked out.
     *
     * @param  list<string>  $locales
     * @return list<string>
     */
    public static function amongThese(array $locales): array
    {
        $kept = self::query()->whereIn('locale', $locales)->pluck('locale')->all();

        return array_values(array_filter($locales, fn (string $locale): bool => in_array($locale, $kept, true)));
    }

    protected function casts(): array
    {
        return [
            'entered_at' => 'datetime',
            'failing_since' => 'datetime',
        ];
    }
}
