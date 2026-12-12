<?php

namespace App\Models;

use App\Support\Engagement\Conditions\ConditionRow;
use App\Support\Engagement\Conditions\EngagementCondition;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

/**
 * A medal (docs/architecture/engagement.md, "Medals"): a condition on the
 * member's facts, given once, in tiers — each at its own threshold of the
 * condition's first row of what must be true — or again every week or month.
 * A hidden medal is not shown until it is earned; one available only between
 * two moments is given only then. Its key never changes once it is given.
 *
 * @property int $id
 * @property string $key
 * @property int|null $collection_id
 * @property string $name
 * @property string|null $description
 * @property string $type
 * @property string|null $repeat
 * @property bool $hidden
 * @property CarbonImmutable|null $available_from
 * @property CarbonImmutable|null $available_to
 * @property string $status
 * @property array<string, mixed> $condition
 * @property int $xp
 * @property-read EngagementCollection|null $collection
 */
class EngagementMedal extends Model
{
    public const string ONCE = 'once';

    public const string TIERS = 'tiers';

    public const string REPEAT = 'repeat';

    public const string ACTIVE = 'active';

    public const string DRAFT = 'draft';

    public const string ARCHIVED = 'archived';

    /** The cache key of the signals active medals read, forgotten whenever a medal is saved. */
    public const string SIGNALS_KEY = 'engagement.medal_signals';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'collection_id' => 'integer', 'hidden' => 'boolean', 'condition' => 'array', 'xp' => 'integer',
            'available_from' => 'immutable_datetime', 'available_to' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget(self::SIGNALS_KEY));
        static::deleted(fn () => Cache::forget(self::SIGNALS_KEY));
    }

    /**
     * The signals the active medals read: a fact of one of them is a reason to look at the member's medals.
     *
     * @return list<string>
     */
    public static function signals(): array
    {
        return Cache::remember(self::SIGNALS_KEY, 300, fn (): array => self::query()->where('status', self::ACTIVE)->get()
            ->flatMap(fn (self $medal): array => $medal->readsSignals())->unique()->values()->all());
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', self::ACTIVE);
    }

    /** @return BelongsTo<EngagementCollection, $this> */
    public function collection(): BelongsTo
    {
        return $this->belongsTo(EngagementCollection::class, 'collection_id');
    }

    /** @return HasMany<EngagementMedalTier, $this> */
    public function tiers(): HasMany
    {
        return $this->hasMany(EngagementMedalTier::class, 'medal_id')->orderBy('position');
    }

    public function parsedCondition(): EngagementCondition
    {
        return EngagementCondition::fromArray($this->condition);
    }

    /**
     * The condition with its first row of what must be true reaching a tier's threshold instead of its own.
     */
    public function conditionAt(int $threshold): EngagementCondition
    {
        $condition = $this->parsedCondition();
        $rows = $condition->rows;

        foreach ($rows as $index => $row) {
            if (! $row->not) {
                $rows[$index] = new ConditionRow($row->signal, $row->count, $row->op, $threshold, $row->period, $row->filters, false, $row->sample, $row->perPlay);

                break;
            }
        }

        return new EngagementCondition($condition->match, $rows);
    }

    /** @return list<string> */
    public function readsSignals(): array
    {
        return array_values(array_unique(array_map(fn (ConditionRow $row): string => $row->signal->value, $this->parsedCondition()->rows)));
    }

    /** Whether it can be given at a moment: active, and within its window where it has one. */
    public function availableAt(CarbonImmutable $at): bool
    {
        return $this->status === self::ACTIVE
            && ($this->available_from === null || $at->greaterThanOrEqualTo($this->available_from))
            && ($this->available_to === null || $at->lessThanOrEqualTo($this->available_to));
    }
}
