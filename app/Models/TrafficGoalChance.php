<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The chance that a new visitor who reached a step reaches a goal with a
 * price, for one slice of one run.
 *
 * @property int $id
 * @property int $run_id
 * @property int $goal_id
 * @property string $slice_key
 * @property string $step
 * @property int $visitors
 * @property int $reached
 * @property string $chance
 * @property bool $thin
 */
class TrafficGoalChance extends Model
{
    protected $table = 'traffic_goal_chances';

    /** @var list<string> */
    protected $guarded = ['id'];

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'run_id' => 'integer',
            'goal_id' => 'integer',
            'visitors' => 'integer',
            'reached' => 'integer',
            'chance' => 'decimal:8',
            'thin' => 'boolean',
        ];
    }

    /** @return BelongsTo<TrafficChanceRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(TrafficChanceRun::class, 'run_id');
    }
}
