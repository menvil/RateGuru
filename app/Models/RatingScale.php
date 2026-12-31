<?php

namespace App\Models;

use App\Support\Rating\RatingConfigurationManager;
use Database\Factories\RatingScaleFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A question's regional scale (docs/rating/configurable-voting.md, "Regional
 * scales"): the answers visitors from its countries see in place of the
 * question's own. Each of its options lies over a stretch of the question's
 * own answers (RatingOption::$range_from to $range_to), and a vote cast in
 * any scale is read in any other by how far their stretches overlap
 * (RatingScaleLine).
 *
 * Turned off, it keeps its options as they were: their votes are still read
 * by their stretches, and nobody sees its buttons. A country is in at most
 * one switched-on scale of a question.
 *
 * @property int $id
 * @property int $rating_group_id
 * @property string $key
 * @property string $name
 * @property list<string> $countries
 * @property bool $same_in_every_language
 * @property bool $is_active
 * @property int $sort_order
 */
class RatingScale extends Model
{
    /** @use HasFactory<RatingScaleFactory> */
    use HasFactory;

    protected $guarded = [];

    /** A saved or deleted scale is read again by the rest of the request (RatingConfigurationManager). */
    protected static function booted(): void
    {
        static::saved(fn () => app(RatingConfigurationManager::class)->forget());
        static::deleted(fn () => app(RatingConfigurationManager::class)->forget());
    }

    protected function casts(): array
    {
        return [
            'countries' => 'array',
            'same_in_every_language' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /** @return BelongsTo<RatingGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(RatingGroup::class, 'rating_group_id');
    }

    /**
     * Every option it has had, archived ones too: an archived option's votes are still read by its stretch.
     *
     * @return HasMany<RatingOption, $this>
     */
    public function options(): HasMany
    {
        return $this->hasMany(RatingOption::class)->orderBy('range_from')->orderBy('id');
    }

    /**
     * The buttons it shows, left to right: its options neither switched off nor archived.
     *
     * @return Collection<int, RatingOption>
     */
    public function currentOptions(): Collection
    {
        return $this->options
            ->filter(fn (RatingOption $option): bool => $option->isCurrent())
            ->values();
    }

    public function hasCountry(string $country): bool
    {
        return in_array($country, $this->countries ?? [], true);
    }

    /**
     * Whether a vote or an author's answer points at any of its options, archived ones too: such a scale is
     * turned off, never deleted.
     */
    public function isInUse(): bool
    {
        return $this->usedOptionIds() !== [];
    }

    /**
     * Its options a vote or an author's answer points at, archived ones too, in one read for the lot: what
     * may only be archived, never deleted, and keeps the stretch it was answered in.
     *
     * @return list<int>
     */
    public function usedOptionIds(): array
    {
        $options = RatingOption::query()->where('rating_scale_id', $this->id)->select('id');

        return RatingVote::query()->whereIn('rating_option_id', $options)->distinct()->pluck('rating_option_id')
            ->merge(PostAuthorAnswer::query()->whereIn('rating_option_id', $options)->distinct()->pluck('rating_option_id'))
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
