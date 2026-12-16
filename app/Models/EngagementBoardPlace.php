<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A member's place on a board's period, fixed when it closed (CloseBoardsAction).
 */
class EngagementBoardPlace extends Model
{
    protected $table = 'engagement_board_places';

    protected $fillable = ['board_id', 'period', 'user_id', 'place', 'score', 'created_at'];

    public const UPDATED_AT = null;
}
