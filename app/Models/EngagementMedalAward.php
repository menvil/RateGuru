<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A medal a member was given (engagement_medal_awards): which tier or period,
 * how — by its condition, for what came before it was switched on, or by
 * hand — and when they were told. Taken back only by hand, with a reason.
 *
 * @property int $id
 * @property int $user_id
 * @property int $medal_id
 * @property int $tier
 * @property string $period
 * @property string $source
 * @property int|null $awarded_by_user_id
 * @property string|null $reason
 * @property CarbonImmutable $awarded_at
 * @property CarbonImmutable|null $notified_at
 * @property CarbonImmutable|null $revoked_at
 * @property int|null $revoked_by_user_id
 * @property string|null $revoke_reason
 * @property-read EngagementMedal $medal
 */
class EngagementMedalAward extends Model
{
    public const string BY_RULE = 'rule';

    public const string FROM_HISTORY = 'history';

    public const string BY_HAND = 'manual';

    /** Given as a quest's reward (CompleteQuestsAction). */
    public const string FROM_QUEST = 'quest';

    /** Given for a place on a leaderboard when its period closed (CloseBoardsAction). */
    public const string FROM_BOARD = 'board';

    /** Given as a challenge's reward (CompleteChallengesAction). */
    public const string FROM_CHALLENGE = 'challenge';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer', 'medal_id' => 'integer', 'tier' => 'integer', 'awarded_by_user_id' => 'integer', 'revoked_by_user_id' => 'integer',
            'awarded_at' => 'immutable_datetime', 'notified_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<EngagementMedal, $this> */
    public function medal(): BelongsTo
    {
        return $this->belongsTo(EngagementMedal::class, 'medal_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
