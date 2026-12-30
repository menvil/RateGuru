<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One working-out of the chances, from which matured visits and at which
 * prices.
 *
 * @property int $id
 * @property string $status
 * @property string $reason
 * @property int $price_set_id
 * @property CarbonImmutable $matured_before
 * @property int $visits_scanned
 * @property array<string, mixed>|null $confirmation_curve
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $finished_at
 * @property string|null $error
 * @property array<int|string, int>|null $goals the goals it has the chances of, each with the version that was counted — for it, or for the run before where it couldn't be
 * @property array<int|string, array{0: int, 1: int}>|null $goals_failed those that couldn't be counted: the version, and how many times it was tried
 * @property CarbonImmutable|null $goals_counted_at when the last of them was counted; null until each was asked once
 */
class TrafficChanceRun extends Model
{
    protected $table = 'traffic_chance_runs';

    /** @var list<string> */
    protected $guarded = ['id'];

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'price_set_id' => 'integer',
            'matured_before' => 'immutable_datetime',
            'visits_scanned' => 'integer',
            'confirmation_curve' => 'array',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'goals' => 'array',
            'goals_failed' => 'array',
            'goals_counted_at' => 'immutable_datetime',
        ];
    }

    /** Whether the goal, as it is now, was counted for this run itself. */
    public function hasCounted(Funnel $goal): bool
    {
        return ($this->goals[$goal->id] ?? null) === $goal->lock_version && $this->timesFailed($goal) === 0;
    }

    /** How many times in a row the goal, as it is now, couldn't be counted for this run. */
    public function timesFailed(Funnel $goal): int
    {
        [$version, $times] = $this->goals_failed[$goal->id] ?? [null, 0];

        return $version === $goal->lock_version ? $times : 0;
    }

    /** @return HasMany<TrafficStepChance, $this> */
    public function chances(): HasMany
    {
        return $this->hasMany(TrafficStepChance::class, 'run_id');
    }
}
