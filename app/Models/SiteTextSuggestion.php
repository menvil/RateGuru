<?php

namespace App\Models;

use App\Enums\SiteTextSuggestionKind;
use App\Enums\SiteTextSuggestionStatus;
use Database\Factories\SiteTextSuggestionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A change suggested to one line of the site's own text, and what became of
 * it (site_text_suggestions). Written only by the suggestion actions —
 * SuggestSiteTextChangeAction, WithdrawSiteTextSuggestionAction and the
 * administrator's Accept, Reject and Undo accept.
 *
 * @property int $id
 * @property string $locale
 * @property string $key
 * @property SiteTextSuggestionKind $kind
 * @property string $current
 * @property string $proposed
 * @property string|null $why
 * @property SiteTextSuggestionStatus $status
 * @property int|null $author_id
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $accepted
 * @property string|null $reason
 * @property Carbon|null $closed_at
 * @property Carbon $created_at
 * @property-read User|null $author
 * @property-read User|null $decider
 */
class SiteTextSuggestion extends Model
{
    /** @use HasFactory<SiteTextSuggestionFactory> */
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'kind' => SiteTextSuggestionKind::class,
            'status' => SiteTextSuggestionStatus::class,
            'decided_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
