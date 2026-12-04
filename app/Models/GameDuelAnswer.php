<?php

namespace App\Models;

use App\Enums\GameAnswerOutcome;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A player's pick in one round of a fight, judged against the frozen round.
 *
 * @property int $id
 * @property int $duel_id
 * @property int $round_index
 * @property string $round_key
 * @property int $option_position
 * @property GameAnswerOutcome $outcome
 * @property CarbonImmutable $answered_at
 */
class GameDuelAnswer extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'duel_id' => 'integer',
            'round_index' => 'integer',
            'option_position' => 'integer',
            'outcome' => GameAnswerOutcome::class,
            'answered_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<GameDuel, $this> */
    public function duel(): BelongsTo
    {
        return $this->belongsTo(GameDuel::class, 'duel_id');
    }
}
