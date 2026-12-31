<?php

namespace App\Models;

use App\Support\Rating\RatingConfigurationManager;
use App\Support\Translations\TranslatableField;
use Database\Factories\RatingOptionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $archived_at when Archive took it away from voters; null while it is not archived
 * @property int|null $rating_scale_id the regional scale it is an answer of; null for the question's own answers
 * @property float|null $range_from where its stretch of the question's own answers starts (a regional one's only)
 * @property float|null $range_to where that stretch ends
 */
class RatingOption extends Model
{
    /** @use HasFactory<RatingOptionFactory> */
    use HasFactory;

    protected $guarded = [];

    /** A saved or deleted question or answer is read again by the rest of the request (RatingConfigurationManager). */
    protected static function booted(): void
    {
        static::saved(fn () => app(RatingConfigurationManager::class)->forget());
        static::deleted(fn () => app(RatingConfigurationManager::class)->forget());
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'archived_at' => 'datetime',
            'range_from' => 'float',
            'range_to' => 'float',
            'label_translations' => 'array',
            'description_translations' => 'array',
        ];
    }

    public function translatedLabel(?string $locale = null): string
    {
        return TranslatableField::resolve($this->label_translations, $this->label, $locale);
    }

    /** @return BelongsTo<RatingGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(RatingGroup::class, 'rating_group_id');
    }

    /** @return BelongsTo<RatingScale, $this> */
    public function scale(): BelongsTo
    {
        return $this->belongsTo(RatingScale::class, 'rating_scale_id');
    }

    /** Whether it is an answer of a regional scale rather than of the question itself. */
    public function isRegional(): bool
    {
        return $this->rating_scale_id !== null;
    }

    /** Whether it takes new votes: neither switched off nor archived. */
    public function isCurrent(): bool
    {
        return $this->is_active && $this->archived_at === null;
    }

    /**
     * Whether a vote for it is taken now: current, and, for a regional one, its scale switched on — a scale
     * turned off shows nobody its buttons.
     */
    public function takesVotes(): bool
    {
        return $this->isCurrent()
            && ($this->rating_scale_id === null || RatingScale::query()->whereKey($this->rating_scale_id)->where('is_active', true)->exists());
    }

    /** @return HasMany<RatingVote, $this> */
    public function votes(): HasMany
    {
        return $this->hasMany(RatingVote::class);
    }

    /**
     * The option's answers counted on each post (post_rating_totals): what the cards read in place of its votes.
     *
     * @return HasMany<PostRatingTotal, $this>
     */
    public function totals(): HasMany
    {
        return $this->hasMany(PostRatingTotal::class, 'rating_option_id');
    }

    /** @return HasMany<PostAuthorAnswer, $this> */
    public function authorAnswers(): HasMany
    {
        return $this->hasMany(PostAuthorAnswer::class, 'rating_option_id');
    }

    /**
     * Whether anything refers to the option — a vote, or an author's answer
     * to their own post. Such an option is archived, never deleted: the rows
     * that point at it would lose their meaning, and the database refuses it.
     */
    public function isInUse(): bool
    {
        return $this->votes()->exists() || $this->authorAnswers()->exists();
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }
}
