<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A ladder an XP total climbs (engagement_ladders): the site's levels, keyed
 * `site`; later each game's ranks.
 *
 * @property int $id
 * @property string $key
 */
class EngagementLadder extends Model
{
    public const SITE = 'site';

    protected $guarded = ['id'];

    /** @return HasMany<EngagementLadderStep, $this> */
    public function steps(): HasMany
    {
        return $this->hasMany(EngagementLadderStep::class, 'ladder_id')->orderBy('position');
    }
}
