<?php

namespace App\Models;

use App\Enums\PushAudience;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "Tell players about a new duel" on a version (docs/architecture/push.md,
 * "Duel pushes"): while it runs, the daily push tells its audience about the
 * version's new rival, once each, unless they already played the version.
 *
 * @property int $id
 * @property int $game_id
 * @property int $version_id
 * @property PushAudience $audience
 * @property string $rival the new rival's name, as the version froze it
 * @property int|null $created_by_user_id
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Game $game
 * @property-read GameVersion $version
 */
class PushCampaign extends Model
{
    /** Days a campaign runs. */
    public const int DAYS = 3;

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'audience' => PushAudience::class,
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Game, $this> */
    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    /** @return BelongsTo<GameVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(GameVersion::class);
    }

    /**
     * @param  Builder<PushCampaign>  $query
     * @return Builder<PushCampaign>
     */
    public function scopeRunning(Builder $query, CarbonImmutable $now): Builder
    {
        return $query->where('starts_at', '<=', $now)->where('ends_at', '>', $now);
    }

    public function subject(): string
    {
        return 'new_duel:'.$this->id;
    }
}
