<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A member's score on a board's period, as their facts stand (UpdateBoardScoresAction).
 */
class EngagementBoardScore extends Model
{
    protected $table = 'engagement_board_scores';

    protected $fillable = ['board_id', 'period', 'user_id', 'score'];
}
