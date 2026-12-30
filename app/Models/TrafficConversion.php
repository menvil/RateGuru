<?php

namespace App\Models;

use App\Enums\TrafficEvent;
use App\Enums\TrafficPostbackSkip;
use App\Enums\TrafficValueBasis;
use Carbon\CarbonImmutable;
use Database\Factories\TrafficConversionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A moment a paid visit reached, once per visit, with what it was worth then —
 * the value its postbacks carry — or why no postback went for it. Of a goal of
 * Analytics → Funnels, once per visit and goal (goal_key, the goal's ID again).
 *
 * @property int $id
 * @property int $visit_id
 * @property TrafficEvent $event
 * @property CarbonImmutable $occurred_at
 * @property int $source_id
 * @property int|null $game_id
 * @property int|null $version_id
 * @property int|null $attempt_id
 * @property string|null $step
 * @property string|null $goal
 * @property string $value
 * @property TrafficValueBasis $value_basis
 * @property TrafficPostbackSkip|null $postback_skip
 * @property int|null $goal_id
 * @property int $goal_key
 * @property int|null $goal_step at which of the goal's steps the network was told, when not at the last
 */
class TrafficConversion extends Model
{
    /** @use HasFactory<TrafficConversionFactory> */
    use HasFactory;

    protected $table = 'traffic_conversions';

    /** @var list<string> */
    protected $guarded = ['id'];

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'visit_id' => 'integer',
            'event' => TrafficEvent::class,
            'occurred_at' => 'immutable_datetime',
            'source_id' => 'integer',
            'game_id' => 'integer',
            'version_id' => 'integer',
            'attempt_id' => 'integer',
            'value' => 'decimal:8',
            'value_basis' => TrafficValueBasis::class,
            'postback_skip' => TrafficPostbackSkip::class,
            'goal_id' => 'integer',
            'goal_key' => 'integer',
            'goal_step' => 'integer',
        ];
    }

    /** @return BelongsTo<TrafficVisit, $this> */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(TrafficVisit::class, 'visit_id');
    }

    /** @return BelongsTo<TrafficSource, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(TrafficSource::class, 'source_id');
    }

    /** @return BelongsTo<Funnel, $this> */
    public function funnelGoal(): BelongsTo
    {
        // One deleted since is still what was told.
        return $this->belongsTo(Funnel::class, 'goal_id')->withTrashed();
    }

    /** Which goal it is of, as the logs name it: “Voted within a week”, and at which step it was told when not at the last. */
    public function goalTold(): ?string
    {
        $name = $this->funnelGoal?->name;

        return $name === null ? null : $name.($this->goal_step === null ? '' : ' · step '.$this->goal_step);
    }

    /** @return BelongsTo<GameAttempt, $this> */
    public function attempt(): BelongsTo
    {
        return $this->belongsTo(GameAttempt::class, 'attempt_id');
    }

    /** @return HasMany<TrafficPostback, $this> */
    public function postbacks(): HasMany
    {
        return $this->hasMany(TrafficPostback::class, 'conversion_id');
    }
}
