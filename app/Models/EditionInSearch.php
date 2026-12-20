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

    protected function casts(): array
    {
        return [
            'entered_at' => 'datetime',
            'failing_since' => 'datetime',
        ];
    }
}
