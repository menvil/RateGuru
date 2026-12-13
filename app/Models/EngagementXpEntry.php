<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The XP a member was given for one fact — zero for one past its limit, its
 * cap, or given once already — dated on the fact's day (engagement_xp_entries).
 *
 * @property int $id
 * @property int $user_id
 * @property int $fact_id
 * @property string $signal
 * @property int|null $group_id
 * @property int $xp
 * @property string $local_day
 */
class EngagementXpEntry extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['user_id' => 'integer', 'fact_id' => 'integer', 'group_id' => 'integer', 'xp' => 'integer', 'created_at' => 'immutable_datetime'];
    }
}
