<?php

namespace App\Models;

use App\Support\Engagement\SiteLevels;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * One step of a ladder: its position — the level — its English name, and the
 * XP it starts at (engagement_ladder_steps).
 *
 * @property int $id
 * @property int $ladder_id
 * @property int $position
 * @property string $name
 * @property array<string, string>|null $name_translations
 * @property int $threshold
 */
class EngagementLadderStep extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['ladder_id' => 'integer', 'position' => 'integer', 'threshold' => 'integer', 'name_translations' => 'array'];
    }

    /**
     * The site's levels: the steps of the `site` ladder, the one ladder members climb by XP.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOfTheSite(Builder $query): void
    {
        $query->whereIn('ladder_id', EngagementLadder::query()->where('key', EngagementLadder::SITE)->select('id'));
    }

    protected static function booted(): void
    {
        // The site's levels are read from a cache (SiteLevels): a name, a translation or a threshold saved is read again.
        static::saved(fn () => DB::afterCommit(fn () => SiteLevels::forget()));
        static::deleted(fn () => DB::afterCommit(fn () => SiteLevels::forget()));
    }
}
