<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A score on a board's period: a member's, as their facts stand (UpdateBoardScoresAction), or a Persona's while it
 * fills the board (FillBoardsWithPersonasAction).
 *
 * @property int $id
 * @property int $board_id
 * @property string $period
 * @property int $user_id
 * @property int $score
 * @property bool $persona
 */
class EngagementBoardScore extends Model
{
    protected $table = 'engagement_board_scores';

    protected $fillable = ['board_id', 'period', 'user_id', 'score', 'persona'];

    protected function casts(): array
    {
        return ['score' => 'integer', 'persona' => 'boolean'];
    }
}
