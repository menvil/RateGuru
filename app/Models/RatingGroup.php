<?php

namespace App\Models;

use App\Support\Geo\Countries;
use App\Support\Rating\RatingConfigurationManager;
use App\Support\Translations\TranslatableField;
use Database\Factories\RatingGroupFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RatingGroup extends Model
{
    /** @use HasFactory<RatingGroupFactory> */
    use HasFactory;

    /** The fewest active options a question has: a choice of two at least. */
    public const FEWEST_OPTIONS = 2;

    /** The most active options a question has: the vote form stays short. */
    public const MOST_OPTIONS = 15;

    protected $fillable = [
        'key',
        'label',
        'label_translations',
        'description',
        'description_translations',
        'same_in_every_language',
        'is_active',
        'sort_order',
    ];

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
            'same_in_every_language' => 'boolean',
            'label_translations' => 'array',
            'description_translations' => 'array',
        ];
    }

    public function translatedLabel(?string $locale = null): string
    {
        return TranslatableField::resolve($this->label_translations, $this->label, $locale);
    }

    /**
     * The question's own answers: what it asks everyone who sees no regional scale of it, and the line every
     * scale's options lie over (docs/rating/configurable-voting.md, "Regional scales"). A regional scale's
     * options are its scale's (RatingScale::options()), never these.
     *
     * @return HasMany<RatingOption, $this>
     */
    public function options(): HasMany
    {
        return $this->hasMany(RatingOption::class)->whereNull('rating_scale_id');
    }

    /**
     * Every answer of the question, its own and its regional scales': what a vote may point at.
     *
     * @return HasMany<RatingOption, $this>
     */
    public function allOptions(): HasMany
    {
        return $this->hasMany(RatingOption::class);
    }

    /** @return HasMany<RatingScale, $this> */
    public function scales(): HasMany
    {
        return $this->hasMany(RatingScale::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Its own options taking votes, in their order: the buttons of a visitor who sees no scale, and the line every
     * scale lies over.
     *
     * @return Collection<int, RatingOption>
     */
    public function currentOptions(): Collection
    {
        return $this->options
            ->filter(fn (RatingOption $option): bool => $option->isCurrent())
            ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
            ->values();
    }

    /**
     * Its scales switched on: the ones visitors see.
     *
     * @return Collection<int, RatingScale>
     */
    public function currentScales(): Collection
    {
        return $this->scales->filter(fn (RatingScale $scale): bool => $scale->is_active)->values();
    }

    /** How many of its own answers take votes: the length of the line its scales' options lie over. */
    public function lineLength(): int
    {
        return $this->options()->active()->whereNull('archived_at')->count();
    }

    /**
     * Of these countries, the ones a switched-on scale of the question other than $except shows already, each
     * named with that scale: "France (in Europe)". A country sees one scale of a question.
     *
     * @param  iterable<string>  $codes
     * @return list<string>
     */
    public function countriesTaken(iterable $codes, ?RatingScale $except = null): array
    {
        $taken = [];
        $others = $this->scales()->active()->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except->id))->get();

        foreach ($others as $other) {
            foreach ($codes as $code) {
                if ($other->hasCountry($code)) {
                    $taken[] = Countries::name($code)." (in {$other->name})";
                }
            }
        }

        return $taken;
    }

    /**
     * Whether it has a regional scale, switched on or off: its own answers are then the line the scales'
     * options lie over, and can only be renamed.
     */
    public function hasScales(): bool
    {
        return $this->relationLoaded('scales') ? $this->scales->isNotEmpty() : $this->scales()->exists();
    }

    /** @return HasMany<RatingVote, $this> */
    public function votes(): HasMany
    {
        return $this->hasMany(RatingVote::class);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** Whether this many active options are what an active question has: from FEWEST_OPTIONS to MOST_OPTIONS. */
    public function holdsActiveOptions(int $count): bool
    {
        return $count >= self::FEWEST_OPTIONS && $count <= self::MOST_OPTIONS;
    }

    /** Whether a question with this many active options can take one more. */
    public function hasRoomForActiveOption(int $active): bool
    {
        return $active < self::MOST_OPTIONS;
    }

    /** Whether a question with this many active options can lose one. */
    public function canSpareActiveOption(int $active): bool
    {
        return $active > self::FEWEST_OPTIONS;
    }
}
