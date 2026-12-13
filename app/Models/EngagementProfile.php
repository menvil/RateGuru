<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A member's XP and site level (engagement_profiles): the total of their XP
 * entries, kept so it reads as one row, and the level that total reaches.
 *
 * @property int $user_id
 * @property int $xp
 * @property int $level
 */
class EngagementProfile extends Model
{
    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['user_id' => 'integer', 'xp' => 'integer', 'level' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
