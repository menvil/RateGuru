<?php

namespace App\Models;

use App\Enums\AnalyticsStep;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A step a person took and when (docs/architecture/analytics.md, "The
 * moments of each step"): who, by the number Analytics knows them by; the
 * post, the game or the medal it was done on, or how many days a streak
 * reached, or 0; which kind of the step it was, or nothing; the second it
 * happened, counted from 1970 in UTC; the day it counts on; the visit it is
 * counted with, and the visit that began the session it was done in; and the
 * version of the game. Written by RefreshAnalyticsMomentsAction only.
 *
 * @property int $id
 * @property int $person_key
 * @property AnalyticsStep $step
 * @property int $subject
 * @property string $detail
 * @property int $happened_at
 * @property string $day
 * @property int|null $visit_id
 * @property int|null $session_id
 * @property int|null $version_id
 */
class AnalyticsMoment extends Model
{
    protected $table = 'analytics_moments';

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'person_key' => 'integer',
            'step' => AnalyticsStep::class,
            'subject' => 'integer',
            'happened_at' => 'integer',
            'visit_id' => 'integer',
            'session_id' => 'integer',
            'version_id' => 'integer',
        ];
    }

    /** @return BelongsTo<TrafficVisit, $this> */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(TrafficVisit::class, 'visit_id');
    }
}
