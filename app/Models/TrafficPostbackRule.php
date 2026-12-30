<?php

namespace App\Models;

use App\Enums\TrafficEvent;
use Carbon\CarbonImmutable;
use Database\Factories\TrafficPostbackRuleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a network is told, and when: the address to call for one event of the
 * visitor's way, with its goal code. One of a goal of Analytics → Funnels
 * says which, at which of its steps when not at the last, for which of the
 * source's campaigns when not for every one, and from when on: what was
 * reached before it was switched on is never told.
 *
 * @property int $id
 * @property int $source_id
 * @property TrafficEvent $event
 * @property string|null $goal_code
 * @property TrafficEvent|null $needs_event
 * @property string $url_template
 * @property bool $enabled
 * @property int $position
 * @property int|null $goal_id
 * @property int|null $goal_step how many of the goal's steps are enough; the whole of it without one
 * @property int|null $campaign_id
 * @property CarbonImmutable|null $told_since
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class TrafficPostbackRule extends Model
{
    /** @use HasFactory<TrafficPostbackRuleFactory> */
    use HasFactory;

    protected $table = 'traffic_postback_rules';

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'source_id' => 'integer',
            'event' => TrafficEvent::class,
            'needs_event' => TrafficEvent::class,
            'enabled' => 'boolean',
            'position' => 'integer',
            'goal_id' => 'integer',
            'goal_step' => 'integer',
            'campaign_id' => 'integer',
            'told_since' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<TrafficSource, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(TrafficSource::class, 'source_id');
    }

    /** @return BelongsTo<Funnel, $this> */
    public function goal(): BelongsTo
    {
        return $this->belongsTo(Funnel::class, 'goal_id');
    }

    /** @return BelongsTo<TrafficCampaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(TrafficCampaign::class, 'campaign_id');
    }

    /** Whether it is of the clicks of this campaign: every one of the source's, or this one. */
    public function isFor(?int $campaignId): bool
    {
        return $this->campaign_id === null || $this->campaign_id === $campaignId;
    }
}
