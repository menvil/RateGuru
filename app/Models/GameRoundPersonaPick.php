<?php

namespace App\Models;

use Database\Factories\GameRoundPersonaPickFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The option a Persona chose in a round of a content set: part of the set's
 * draft, saved with it (SaveContentSetAction). Whether the choice matches the
 * round's answer is worked out from the answer as it stands, never stored.
 *
 * @property int $id
 * @property int $round_id
 * @property int $persona_user_id
 * @property int $option_position
 */
class GameRoundPersonaPick extends Model
{
    /** @use HasFactory<GameRoundPersonaPickFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'round_id' => 'integer',
            'persona_user_id' => 'integer',
            'option_position' => 'integer',
        ];
    }

    /** @return BelongsTo<GameRound, $this> */
    public function round(): BelongsTo
    {
        return $this->belongsTo(GameRound::class, 'round_id');
    }

    /** @return BelongsTo<User, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(User::class, 'persona_user_id');
    }
}
