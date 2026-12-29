<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A time the visitor of a paid click was on the site while it held their
 * browser (RecordHeldBrowserStayAction): from the first thing they did to the
 * last with no silence as long as ends a session between. Kept with the click.
 *
 * Keyed by its visit and its beginning together.
 *
 * @property int $visit_id
 * @property CarbonImmutable $began_at
 * @property CarbonImmutable $last_at
 */
class TrafficVisitStay extends Model
{
    protected $table = 'traffic_visit_stays';

    public $timestamps = false;

    public $incrementing = false;

    /** @var list<string> */
    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'visit_id' => 'integer',
            'began_at' => 'immutable_datetime',
            'last_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<TrafficVisit, $this> */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(TrafficVisit::class, 'visit_id');
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSelectQuery($query): Builder
    {
        return $this->setKeysForSaveQuery($query);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSaveQuery($query): Builder
    {
        return $query
            ->where('visit_id', $this->original['visit_id'] ?? $this->getAttribute('visit_id'))
            ->where('began_at', $this->original['began_at'] ?? $this->getAttribute('began_at'));
    }
}
