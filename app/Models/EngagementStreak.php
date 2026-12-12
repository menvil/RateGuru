<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A member's streak (engagement_streaks): the days in a row it is at, its
 * best, the last of the member's days it counted, the freezes they hold and
 * the day they were last reminded of it.
 *
 * @property int $user_id
 * @property int $current
 * @property int $best
 * @property string|null $last_day
 * @property int $freezes
 * @property string|null $reminded_day
 */
class EngagementStreak extends Model
{
    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['user_id' => 'integer', 'current' => 'integer', 'best' => 'integer', 'freezes' => 'integer'];
    }
}
