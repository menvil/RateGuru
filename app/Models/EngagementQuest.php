<?php

namespace App\Models;

use App\Support\Engagement\Conditions\EngagementCondition;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A quest (docs/architecture/engagement.md, "Quests"): its kind and schedule,
 * the tasks a member does — a condition, every row of it — its reward, and for
 * a personal one who it is offered to.
 *
 * @property int $id
 * @property string $key
 * @property string $kind
 * @property string $name
 * @property array<string, string>|null $name_translations
 * @property string $status
 * @property list<int>|null $days
 * @property CarbonImmutable|null $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property array<string, mixed>|null $audience
 * @property array<string, mixed> $tasks
 * @property list<array<string, mixed>> $rewards
 * @property int $position
 */
class EngagementQuest extends Model
{
    public const string DAILY = 'daily';

    public const string WEEKLY = 'weekly';

    public const string SEASONAL = 'seasonal';

    public const string PERSONAL = 'personal';

    /** Each kind, as Engagement → Quests names it. */
    public const array KINDS = [self::DAILY => 'Daily', self::WEEKLY => 'Weekly', self::SEASONAL => 'Seasonal', self::PERSONAL => 'Personal'];

    public const string DRAFT = 'draft';

    public const string ACTIVE = 'active';

    public const string ARCHIVED = 'archived';

    public const array STATUSES = [self::DRAFT, self::ACTIVE, self::ARCHIVED];

    /** The period of a personal quest, offered and done once. */
    public const string ONCE = 'once';

    /** Where the signals active quests read are held: a fact of one is worth looking at quests for. */
    public const string SIGNALS_KEY = 'engagement.quest_signals';

    protected $fillable = ['key', 'kind', 'name', 'name_translations', 'status', 'days', 'starts_on', 'ends_on', 'audience', 'tasks', 'rewards', 'position'];

    protected function casts(): array
    {
        return [
            'name_translations' => 'array',
            'days' => 'array',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'audience' => 'array',
            'tasks' => 'array',
            'rewards' => 'array',
            'position' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        // Once what saved it commits: a fact read meanwhile would hold the signals as they were before it.
        static::saved(fn () => DB::afterCommit(fn () => Cache::forget(self::SIGNALS_KEY)));
        static::deleted(fn () => DB::afterCommit(fn () => Cache::forget(self::SIGNALS_KEY)));
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', self::ACTIVE);
    }

    /** @return HasMany<EngagementQuestOffer, $this> */
    public function offers(): HasMany
    {
        return $this->hasMany(EngagementQuestOffer::class, 'quest_id');
    }

    public function parsedTasks(): EngagementCondition
    {
        return EngagementCondition::fromArray($this->tasks);
    }

    /** Who a personal quest is offered to; null for everyone, and for any other kind. */
    public function parsedAudience(): ?EngagementCondition
    {
        return $this->kind === self::PERSONAL && is_array($this->audience) ? EngagementCondition::fromArray($this->audience) : null;
    }

    /**
     * The period a member's day falls in — the day, the week's Monday, the season's first day, `once` — or null on a
     * day the quest is not offered.
     */
    public function periodOn(string $today): ?string
    {
        $day = CarbonImmutable::parse($today, 'UTC');

        return match ($this->kind) {
            self::DAILY => in_array($day->dayOfWeek, $this->days ?? [], true) ? $today : null,
            self::WEEKLY => $day->startOfWeek(CarbonInterface::MONDAY)->format('Y-m-d'),
            self::SEASONAL => $this->starts_on !== null && $this->ends_on !== null && $this->starts_on->format('Y-m-d') <= $today && $today <= $this->ends_on->format('Y-m-d')
                ? $this->starts_on->format('Y-m-d') : null,
            self::PERSONAL => self::ONCE,
            default => null,
        };
    }

    /** The member's first day after the period their day falls in: the next day, Monday, the day after the season; null for a personal quest. */
    public function nextPeriodOn(string $today): ?string
    {
        $day = CarbonImmutable::parse($today, 'UTC');

        return match ($this->kind) {
            self::DAILY => $day->addDay()->format('Y-m-d'),
            self::WEEKLY => $day->startOfWeek(CarbonInterface::MONDAY)->addWeek()->format('Y-m-d'),
            self::SEASONAL => $this->ends_on?->addDay()->format('Y-m-d'),
            default => null,
        };
    }

    /** @return list<string> the signals its tasks and its audience read */
    public function readsSignals(): array
    {
        $rows = [...$this->parsedTasks()->rows, ...($this->parsedAudience()->rows ?? [])];

        return array_values(array_unique(array_map(fn ($row): string => $row->signal->value, $rows)));
    }

    /** @return list<string> the signals active quests read: a member's fact of one may complete a quest, or offer one */
    public static function signals(): array
    {
        // A quest whose tasks cannot be read is reported and passed over: every fact the site writes asks this.
        return Cache::remember(self::SIGNALS_KEY, 300, fn (): array => self::query()->active()->get()
            ->flatMap(function (self $quest): array {
                try {
                    return $quest->readsSignals();
                } catch (InvalidArgumentException $exception) {
                    report($exception);

                    return [];
                }
            })->unique()->values()->all());
    }
}
