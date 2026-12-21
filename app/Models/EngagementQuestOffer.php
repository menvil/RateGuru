<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A quest offered to a member for one of its periods, and when they completed it (EngagementQuest).
 *
 * @property int $id
 * @property int $quest_id
 * @property int $user_id
 * @property string $period
 * @property CarbonImmutable $offered_at
 * @property CarbonImmutable|null $completed_at
 */
class EngagementQuestOffer extends Model
{
    protected $fillable = ['quest_id', 'user_id', 'period', 'offered_at', 'completed_at'];

    protected function casts(): array
    {
        return ['offered_at' => 'immutable_datetime', 'completed_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<EngagementQuest, $this> */
    public function quest(): BelongsTo
    {
        return $this->belongsTo(EngagementQuest::class, 'quest_id');
    }
}
