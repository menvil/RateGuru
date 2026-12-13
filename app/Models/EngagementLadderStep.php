<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One step of a ladder: its position — the level — its English name, and the
 * XP it starts at (engagement_ladder_steps).
 *
 * @property int $id
 * @property int $ladder_id
 * @property int $position
 * @property string $name
 * @property int $threshold
 */
class EngagementLadderStep extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['ladder_id' => 'integer', 'position' => 'integer', 'threshold' => 'integer'];
    }
}
