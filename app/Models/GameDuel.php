<?php

namespace App\Models;

use App\Enums\GameDuelStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One fight of an attempt's Duel, against a rival of its version's frozen
 * ladder, on the frozen set it names. Written by StartDuelAction and
 * RecordDuelAnswerAction alone.
 *
 * @property int $id
 * @property int $attempt_id
 * @property int $rung
 * @property int|null $persona_user_id
 * @property string $set_key
 * @property int $target
 * @property bool $is_rematch
 * @property GameDuelStatus $status
 * @property int $rounds_answered
 * @property int $player_matches
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $completed_at
 */
class GameDuel extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'attempt_id' => 'integer',
            'rung' => 'integer',
            'persona_user_id' => 'integer',
            'target' => 'integer',
            'is_rematch' => 'boolean',
            'status' => GameDuelStatus::class,
            'rounds_answered' => 'integer',
            'player_matches' => 'integer',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    /**
     * The fight as the ladder's rules read it (DuelLadderState).
     *
     * @return array{id: int, rung: int, persona: int, set: string, target: int, rematch: bool, status: GameDuelStatus, matches: int, answered: int}
     */
    public function fight(): array
    {
        return [
            'id' => (int) $this->id,
            'rung' => $this->rung,
            'persona' => (int) $this->persona_user_id,
            'set' => $this->set_key,
            'target' => $this->target,
            'rematch' => $this->is_rematch,
            'status' => $this->status,
            'matches' => $this->player_matches,
            'answered' => $this->rounds_answered,
        ];
    }

    /** @return BelongsTo<GameAttempt, $this> */
    public function attempt(): BelongsTo
    {
        return $this->belongsTo(GameAttempt::class, 'attempt_id');
    }

    /** @return HasMany<GameDuelAnswer, $this> */
    public function answers(): HasMany
    {
        return $this->hasMany(GameDuelAnswer::class, 'duel_id')->orderBy('round_index');
    }
}
