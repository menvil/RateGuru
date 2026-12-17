<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A note for translators on one line of the site's own text, in every
 * language (site_text_notes). Written only by SaveSiteTextNoteAction and
 * AnswerSiteTextQuestionAction; never part of lang/ or of a batch file.
 *
 * @property int $id
 * @property string $key
 * @property string $note
 * @property int $updated_by
 * @property Carbon $updated_at
 * @property-read User|null $author
 */
class SiteTextNote extends Model
{
    protected $guarded = [];

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
