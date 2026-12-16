<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A board's period closed — when, and how many members it placed (CloseBoardsAction).
 */
class EngagementBoardPeriod extends Model
{
    protected $table = 'engagement_board_periods';

    protected $fillable = ['board_id', 'period', 'closed_at', 'members', 'told_at'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['closed_at' => 'immutable_datetime', 'told_at' => 'immutable_datetime'];
    }
}
