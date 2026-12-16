<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A member passed by another on a board's period, once a day a pair (UpdateBoardScoresAction).
 */
class EngagementBoardOvertake extends Model
{
    protected $table = 'engagement_board_overtakes';

    protected $fillable = ['board_id', 'period', 'user_id', 'by_user_id', 'day', 'at'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['at' => 'immutable_datetime'];
    }
}
