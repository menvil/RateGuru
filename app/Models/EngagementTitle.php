<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A title (docs/architecture/engagement.md, "Titles"): its name, what unlocks
 * it — a medal or a tier of one, a site level, a place on a leaderboard at a
 * close — and whether it is kept once unlocked or held by one member at a time.
 *
 * @property int $id
 * @property string $key
 * @property string $name
 * @property array<string, string>|null $name_translations
 * @property array<string, mixed> $unlock
 * @property string $kind
 * @property string $status
 */
class EngagementTitle extends Model
{
    public const string PERMANENT = 'permanent';

    /** Held by one member at a time — the board's latest winners — and passed to the next. */
    public const string HOLDER = 'holder';

    public const string BY_MEDAL = 'medal';

    public const string BY_LEVEL = 'level';

    public const string BY_PLACE = 'place';

    public const array UNLOCKS = [self::BY_MEDAL => 'A medal', self::BY_LEVEL => 'A level', self::BY_PLACE => 'A place on a leaderboard'];

    public const string DRAFT = 'draft';

    public const string ACTIVE = 'active';

    public const string ARCHIVED = 'archived';

    protected $fillable = ['key', 'name', 'name_translations', 'unlock', 'kind', 'status', 'position'];

    protected function casts(): array
    {
        return ['name_translations' => 'array', 'unlock' => 'array', 'position' => 'integer'];
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', self::ACTIVE);
    }

    /** @return HasMany<User, $this> the members who chose to show it */
    public function shownBy(): HasMany
    {
        return $this->hasMany(User::class, 'shown_title_id');
    }

    /** @return HasMany<EngagementTitleHolder, $this> */
    public function holders(): HasMany
    {
        return $this->hasMany(EngagementTitleHolder::class, 'title_id');
    }
}
