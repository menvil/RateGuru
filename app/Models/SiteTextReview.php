<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One language's check of one line of the site's own text: the line's key,
 * the English and the language's text it was made on, who made it and when.
 * Replaced by the next check of the same line, so there is one per language
 * and line. Written by MarkSiteTextReviewedAction; what it says about the
 * line now is SiteTextReviewStatus's to tell.
 *
 * @property int $id
 * @property string $locale
 * @property string $key
 * @property string $english
 * @property string $translation
 * @property int|null $reviewed_by
 * @property Carbon $reviewed_at
 * @property string|null $check_id
 * @property-read User|null $reviewer
 */
class SiteTextReview extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * Which check this is — its own id, who made it and when — as a page
     * holds it, so a check made again since is told apart from the one the
     * page showed, even by the same translator within the same second.
     */
    public function stamp(): string
    {
        return sha1("{$this->id}|{$this->check_id}|{$this->reviewed_by}|{$this->reviewed_at->format('Y-m-d H:i:s')}");
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
