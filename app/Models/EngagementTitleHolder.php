<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A member who unlocked a title, and when a holder title passed on from them (EngagementTitle).
 *
 * @property int $id
 * @property int $title_id
 * @property int $user_id
 * @property CarbonImmutable $unlocked_at
 * @property CarbonImmutable|null $lost_at
 */
class EngagementTitleHolder extends Model
{
    protected $fillable = ['title_id', 'user_id', 'unlocked_at', 'lost_at'];

    protected function casts(): array
    {
        return ['unlocked_at' => 'immutable_datetime', 'lost_at' => 'immutable_datetime'];
    }

    /**
     * The titles a member holds now and may show: not passed on, and active.
     *
     * @param  Builder<self>  $query
     */
    public function scopeHeld(Builder $query): void
    {
        $query->whereNull('lost_at')->whereHas('title', fn (Builder $title) => $title->where('status', EngagementTitle::ACTIVE));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<EngagementTitle, $this> */
    public function title(): BelongsTo
    {
        return $this->belongsTo(EngagementTitle::class, 'title_id');
    }
}
