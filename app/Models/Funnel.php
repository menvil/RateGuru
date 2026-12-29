<?php

namespace App\Models;

use App\Enums\BuiltInGoal;
use App\Exceptions\Analytics\InvalidFunnelException;
use App\Support\Analytics\Funnels\FunnelDefinition;
use Carbon\CarbonImmutable;
use Database\Factories\FunnelFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A funnel of Analytics → Funnels: a name and what it counts
 * (FunnelDefinition, as stored), a goal when it is marked as one. Those of
 * the site itself (built_in) are read-only. One archived is read, but offered
 * nowhere; one deleted is only marked, so Undo brings it back as it was.
 * Written by SaveFunnelAction and its neighbours, under its lock_version.
 *
 * @property int $id
 * @property BuiltInGoal|null $built_in
 * @property string $name
 * @property array<string, mixed> $definition
 * @property bool $is_goal
 * @property int|null $created_by_user_id
 * @property int|null $updated_by_user_id
 * @property int $lock_version
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $deleted_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class Funnel extends Model
{
    /** @use HasFactory<FunnelFactory> */
    use HasFactory;

    use SoftDeletes;

    protected $table = 'funnels';

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'built_in' => BuiltInGoal::class,
            'definition' => 'array',
            'is_goal' => 'boolean',
            'created_by_user_id' => 'integer',
            'updated_by_user_id' => 'integer',
            'lock_version' => 'integer',
            'archived_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * What it counts.
     *
     * @throws InvalidFunnelException of one saved before a step it has was taken off
     */
    public function counts(): FunnelDefinition
    {
        return FunnelDefinition::fromArray($this->definition);
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * Those offered wherever a funnel or a goal is picked.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOffered(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** @return HasMany<FunnelEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(FunnelEvent::class, 'funnel_id');
    }
}
