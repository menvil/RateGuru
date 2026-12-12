<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One step of a tiered medal (engagement_medal_tiers): Bronze to Diamond, each
 * reached at its own threshold, with its own XP where it has one.
 *
 * @property int $id
 * @property int $medal_id
 * @property int $position
 * @property int $threshold
 * @property int|null $xp
 * @property int|null $art_asset_id
 * @property-read MediaAsset|null $artAsset
 */
class EngagementMedalTier extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['medal_id' => 'integer', 'position' => 'integer', 'threshold' => 'integer', 'xp' => 'integer', 'art_asset_id' => 'integer'];
    }

    /** @return BelongsTo<MediaAsset, $this> */
    public function artAsset(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'art_asset_id');
    }
}
