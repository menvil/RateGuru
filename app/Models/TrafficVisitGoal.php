<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A goal with a price a visit brought, once, when it was first reached:
 * written by RecordGoalsReachedAction alone. The three goals whose prices a
 * set always has are told by the visit's own marks instead.
 *
 * @property int $id
 * @property int $visit_id
 * @property int $goal_id
 * @property CarbonImmutable $reached_at
 * @property CarbonImmutable $counted_to the end of the last time it was reached that counts for the visit
 */
class TrafficVisitGoal extends Model
{
    protected $table = 'traffic_visit_goals';

    /** @var list<string> */
    protected $guarded = ['id'];

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'visit_id' => 'integer',
            'goal_id' => 'integer',
            'reached_at' => 'immutable_datetime',
            'counted_to' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<TrafficVisit, $this> */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(TrafficVisit::class, 'visit_id');
    }
}
