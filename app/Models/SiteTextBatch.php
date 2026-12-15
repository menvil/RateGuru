<?php

namespace App\Models;

use Database\Factories\SiteTextBatchFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A batch of accepted changes to the site's own text, handed to whoever makes
 * the next release as a downloaded file (SiteTextBatchFile) made again from
 * its suggestions on every download (site_text_batches). Written only by
 * BatchSiteTextSuggestionsAction, and deleted, once empty, by it or by
 * translations:purge-reviews.
 *
 * @property int $id
 * @property int $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class SiteTextBatch extends Model
{
    /** @use HasFactory<SiteTextBatchFactory> */
    use HasFactory;

    protected $guarded = [];

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<SiteTextSuggestion, $this> */
    public function suggestions(): HasMany
    {
        return $this->hasMany(SiteTextSuggestion::class, 'batch_id');
    }
}
