<?php

namespace App\Models;

use App\Enums\EngagementCount;
use App\Support\Engagement\Conditions\ConditionRow;
use App\Support\Engagement\Conditions\EngagementCondition;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * A medal (docs/architecture/engagement.md, "Medals"): a condition on the
 * member's facts, given once, in tiers — each at its own threshold of the
 * condition's first row of what must be true — or again every week or month.
 * A hidden medal is not shown until it is earned; one available only between
 * two moments is given only then; one with no condition is given by hand only.
 * Its key never changes once it is given.
 *
 * @property int $id
 * @property string $key
 * @property int|null $collection_id
 * @property string $name
 * @property array<string, string>|null $name_translations
 * @property string|null $description
 * @property array<string, string>|null $description_translations
 * @property string $type
 * @property string|null $repeat
 * @property bool $hidden
 * @property CarbonImmutable|null $available_from
 * @property CarbonImmutable|null $available_to
 * @property string $status
 * @property array<string, mixed>|null $condition
 * @property int $xp
 * @property int|null $art_asset_id
 * @property-read MediaAsset|null $artAsset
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
            'name_translations' => 'array', 'description_translations' => 'array', 'art_asset_id' => 'integer',
            'available_from' => 'immutable_datetime', 'available_to' => 'immutable_datetime',
        ];
    }

    /** What is written beside how a medal is given — its texts in other languages, its picture — nothing the engine reads. */
    private const array BESIDE_THE_ENGINE = ['name_translations', 'description_translations', 'art_asset_id', 'updated_at'];

    protected static function booted(): void
    {
        // A translation or a picture saved is no change to how the medal is given: it is checked only when that changes.
        static::saving(fn (self $medal) => $medal->onlyTextsOrPictureChanged() ? null : $medal->ensureValid());
        // Once what saved it commits: a read before then would keep what came before for minutes.
        static::saved(fn (self $medal) => $medal->wasChanged(['status', 'condition']) || $medal->wasRecentlyCreated ? DB::afterCommit(fn () => Cache::forget(self::SIGNALS_KEY)) : null);
        static::deleted(fn () => DB::afterCommit(fn () => Cache::forget(self::SIGNALS_KEY)));
    }

    /**
     * A medal as the engine can give it: a key a fact can name it by, a kind it knows, a period for a repeated one,
     * and a condition it can read — all of whose rows must be true for one in tiers, whose first row the tiers reach.
     */
    public function ensureValid(): void
    {
        if (preg_match('/\A[a-z0-9_-]{1,40}\z/', $this->key) !== 1) {
            throw new InvalidArgumentException('A medal\'s key is 1 to 40 of a-z, 0-9, _ and -.');
        }

        if (! in_array($this->type, [self::ONCE, self::TIERS, self::REPEAT], true)
            || ! in_array($this->status, [self::DRAFT, self::ACTIVE, self::ARCHIVED], true)) {
            throw new InvalidArgumentException('A medal is given once, in tiers or again, and is a draft, active or archived.');
        }

        if (($this->type === self::REPEAT) !== in_array($this->repeat, ['week', 'month'], true)) {
            throw new InvalidArgumentException('A repeated medal, and only one, is given again each week or month.');
        }

        $condition = $this->parsedCondition();

        if ($this->type === self::TIERS && $condition === null) {
            throw new InvalidArgumentException('A medal in tiers climbs a condition: one given by hand only is given once or again.');
        }

        if ($this->type === self::TIERS && $condition->match !== EngagementCondition::ALL) {
            throw new InvalidArgumentException('A medal in tiers needs all its rows: one of any would give every tier at once.');
        }

        if ($this->type === self::TIERS && ! self::takesTiers($condition)) {
            throw new InvalidArgumentException('A medal in tiers counts its first row a way a threshold can climb — not whether there is one at all — and at least its threshold.');
        }
    }

    /**
     * The signals the active medals read: a fact of one of them is a reason to look at the member's medals.
     *
     * @return list<string>
     */
    public static function signals(): array
    {
        // A medal whose condition cannot be read is reported and passed over: every fact the site writes asks this.
        return Cache::remember(self::SIGNALS_KEY, 300, fn (): array => self::query()->where('status', self::ACTIVE)->get()
            ->flatMap(function (self $medal): array {
                // A medal the engine cannot read is reported and passed over: the others' signals still count, and no
                // member's fact waits on it.
                try {
                    return $medal->readsSignals();
                } catch (InvalidArgumentException $exception) {
                    report($exception);

                    return [];
                }
            })->unique()->values()->all());
    }

    private function onlyTextsOrPictureChanged(): bool
    {
        return $this->exists && array_diff(array_keys($this->getDirty()), self::BESIDE_THE_ENGINE) === [];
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

    /** @return BelongsTo<MediaAsset, $this> */
    public function artAsset(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'art_asset_id');
    }

    /** @return HasMany<EngagementMedalAward, $this> */
    public function awards(): HasMany
    {
        return $this->hasMany(EngagementMedalAward::class, 'medal_id');
    }

    /** @return HasMany<EngagementMedalTier, $this> */
    public function tiers(): HasMany
    {
        return $this->hasMany(EngagementMedalTier::class, 'medal_id')->orderBy('position');
    }

    /** Its condition, or null for a medal given by hand only. */
    public function parsedCondition(): ?EngagementCondition
    {
        return $this->condition === null ? null : EngagementCondition::fromArray($this->condition);
    }

    /** Whether it is given by hand only: it has no condition. */
    public function byHand(): bool
    {
        return $this->condition === null;
    }

    /**
     * The condition with its first row of what must be true reaching a tier's threshold instead of its own.
     */
    public function conditionAt(int $threshold): EngagementCondition
    {
        $condition = $this->parsedCondition() ?? throw new LogicException('A medal given by hand only has no tiers to climb.');
        $rows = $condition->rows;
        $climbed = self::tierRow($condition);

        if ($climbed !== null) {
            $row = $rows[$climbed];
            $rows[$climbed] = new ConditionRow($row->signal, $row->count, $row->op, $threshold, $row->period, $row->filters, false, $row->sample, $row->perPlay);
        }

        return new EngagementCondition($condition->match, $rows);
    }

    /**
     * Whether the first row of what must be true counts a way tiers can climb: anything but whether there is one, at
     * least its threshold — a member who reached Silver's has reached Bronze's.
     */
    public static function takesTiers(EngagementCondition $condition): bool
    {
        $climbed = self::tierRow($condition);

        return $climbed !== null && $condition->rows[$climbed]->count !== EngagementCount::First && $condition->rows[$climbed]->op === 'gte';
    }

    /** The index of the row tiers climb: the first of what must be true — the one place that says which it is. */
    public static function tierRow(EngagementCondition $condition): ?int
    {
        foreach ($condition->rows as $index => $row) {
            if (! $row->not) {
                return $index;
            }
        }

        return null;
    }

    /** @return list<string> */
    public function readsSignals(): array
    {
        return array_values(array_unique(array_map(fn (ConditionRow $row): string => $row->signal->value, $this->parsedCondition()->rows ?? [])));
    }

    /** Whether a moment is within its window, where it has one. */
    public function openAt(CarbonImmutable $at): bool
    {
        return ($this->available_from === null || $at->greaterThanOrEqualTo($this->available_from))
            && ($this->available_to === null || $at->lessThanOrEqualTo($this->available_to));
    }
}
