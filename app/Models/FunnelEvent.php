<?php

namespace App\Models;

use App\Enums\FunnelEventKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a funnel's history: what an administrator changed.
 *
 * @property int $id
 * @property int $funnel_id
 * @property FunnelEventKind $kind
 * @property string $summary
 * @property int $actor_user_id
 * @property CarbonImmutable $occurred_at
 */
class FunnelEvent extends Model
{
    protected $table = 'funnel_events';

    /** @var list<string> */
    protected $guarded = ['id'];

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'funnel_id' => 'integer',
            'kind' => FunnelEventKind::class,
            'actor_user_id' => 'integer',
            'occurred_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Funnel, $this> */
    public function funnel(): BelongsTo
    {
        return $this->belongsTo(Funnel::class, 'funnel_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
