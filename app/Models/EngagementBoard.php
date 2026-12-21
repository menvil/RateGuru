<?php

namespace App\Models;

use App\Enums\EngagementSignal;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * A leaderboard (docs/architecture/engagement.md, "Leaderboards"): what it
 * ranks members by — a game's points, a game's accuracy, XP — over which
 * period of UTC days, which countries' members, and the medals its first
 * places are given when a period closes.
 *
 * A period is named by its key: `2026-w50` a week from Monday, `2026-12` a
 * month, a season by its first day, `all` for all time, which never closes.
 *
 * @property int $id
 * @property string $key
 * @property string $name
 * @property array<string, string>|null $name_translations
 * @property int|null $game_id
 * @property string $measure
 * @property int $min_rounds
 * @property string $period
 * @property CarbonImmutable|null $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property list<string>|null $countries
 * @property int $personas_until
 * @property list<array<string, mixed>>|null $awards each `{up_to, medal}`: places 1 to `up_to` given the medal keyed `medal`
 * @property string $status
 */
class EngagementBoard extends Model
{
    public const string POINTS = 'points';

    public const string ACCURACY = 'accuracy';

    public const string XP = 'xp';

    /** What a board ranks members by, as Engagement names it. */
    public const array MEASURES = [self::POINTS => 'Game points', self::ACCURACY => 'Accuracy', self::XP => 'XP'];

    public const string WEEK = 'week';

    public const string MONTH = 'month';

    public const string SEASON = 'season';

    public const string ALL = 'all';

    public const array PERIODS = [self::WEEK => 'Week, Monday to Sunday', self::MONTH => 'Month', self::SEASON => 'Between two dates', self::ALL => 'All time'];

    /** How long after a period ends it is closed: a fact of its last moments is evaluated meanwhile. */
    public const int CLOSE_AFTER = 30;

    /** How long after a period ends a late fact may still count for it, while it is not closed: past the hourly close. */
    public const int LATE_HOURS = 2;

    public const string DRAFT = 'draft';

    public const string ACTIVE = 'active';

    public const string ARCHIVED = 'archived';

    protected $fillable = ['key', 'name', 'name_translations', 'game_id', 'measure', 'min_rounds', 'period', 'starts_on', 'ends_on', 'countries', 'personas_until', 'awards', 'status', 'position'];

    /** Where the signals the active boards read are held: a fact of one is worth looking at boards for. */
    public const string SIGNALS_KEY = 'engagement.board_signals';

    protected static function booted(): void
    {
        // Once the change commits: a request reading the boards meanwhile would keep them as they were.
        static::saved(fn () => DB::afterCommit(fn () => Cache::forget(self::SIGNALS_KEY)));
        static::deleted(fn () => DB::afterCommit(fn () => Cache::forget(self::SIGNALS_KEY)));
    }

    /**
     * The signals the active boards read beside XP's — a game's points, a round answered — or none while no board is
     * active.
     *
     * @return list<string>
     */
    public static function signals(): array
    {
        return Cache::remember(self::SIGNALS_KEY, 300, fn (): array => self::query()->active()->get(['measure'])
            ->flatMap(fn (self $board): array => match ($board->measure) {
                self::POINTS => [EngagementSignal::GamePoints->value],
                self::ACCURACY => [EngagementSignal::RoundAnswered->value],
                default => [],
            })->unique()->values()->all());
    }

    protected function casts(): array
    {
        return [
            'name_translations' => 'array',
            'min_rounds' => 'integer',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'countries' => 'array',
            'personas_until' => 'integer',
            'awards' => 'array',
            'position' => 'integer',
        ];
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', self::ACTIVE);
    }

    /** @return BelongsTo<Game, $this> */
    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    /**
     * The accounts a board ranks, on a query of users — `users.` its columns where `$table` says: active members with a
     * handle to name them by, and the Personas a board is filled with, who have a score only while it is
     * (FillBoardsWithPersonasAction). A close places them, the site shows them, the overtaken push names them: one rule.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function ranked(Builder $query, string $table = 'users'): Builder
    {
        return $query->whereIn("{$table}.role", [UserRole::User->value, UserRole::Persona->value])
            ->whereNull("{$table}.anonymized_at")
            ->where("{$table}.status", UserStatus::Active->value)
            ->whereNotNull("{$table}.username");
    }

    /**
     * A period's scores of the accounts a board ranks (ranked()) — or of its members alone, the Personas filling it
     * left out: what its standings, its close and its count of who plays read.
     *
     * @return Builder<EngagementBoardScore>
     */
    public static function rankedScores(self|int $board, string $period, bool $membersOnly = false): Builder
    {
        return self::ranked(EngagementBoardScore::query()->join('users', 'users.id', '=', 'engagement_board_scores.user_id'))
            ->where('engagement_board_scores.board_id', $board instanceof self ? $board->id : $board)
            ->where('engagement_board_scores.period', $period)
            ->when($membersOnly, fn (Builder $query) => $query->where('engagement_board_scores.persona', false)->where('users.role', UserRole::User->value));
    }

    /** The period running at a moment, by its key — or null for a season not running then. */
    public function currentPeriod(CarbonImmutable $now): ?string
    {
        $day = $now->utc();

        return match ($this->period) {
            self::WEEK => $day->format('o').'-w'.$day->format('W'),
            self::MONTH => $day->format('Y-m'),
            self::SEASON => $this->starts_on !== null && $this->ends_on !== null
                && $day->format('Y-m-d') >= $this->starts_on->format('Y-m-d') && $day->format('Y-m-d') <= $this->ends_on->format('Y-m-d')
                    ? $this->starts_on->format('Y-m-d') : null,
            self::ALL => self::ALL,
            default => throw new LogicException("No period [{$this->period}]."),
        };
    }

    /**
     * The UTC moments a period of the board runs between — its first, and the first after it — or nulls for all time.
     *
     * @return array{0: CarbonImmutable|null, 1: CarbonImmutable|null}
     */
    public function bounds(string $period): array
    {
        // By the key's own form, whatever the board's period is now: a key kept from before it changed still reads.
        if (preg_match('/^(\d{4})-w(\d{2})$/', $period, $week) === 1) {
            $start = CarbonImmutable::now('UTC')->setISODate((int) $week[1], (int) $week[2])->startOfDay();

            return [$start, $start->addWeek()];
        }

        if (preg_match('/^\d{4}-\d{2}$/', $period) === 1) {
            return [CarbonImmutable::parse($period.'-01', 'UTC'), CarbonImmutable::parse($period.'-01', 'UTC')->addMonth()];
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $period) === 1) {
            // A season's end is the board's, while it is the season named; a season gone ends where it began.
            $end = $this->starts_on?->format('Y-m-d') === $period && $this->ends_on !== null ? $this->ends_on->format('Y-m-d') : $period;

            return [CarbonImmutable::parse($period, 'UTC'), CarbonImmutable::parse($end, 'UTC')->addDay()];
        }

        return [null, null];
    }

    /**
     * The period just before the running one, while it may still take a late fact: until it is closed — CLOSE_AFTER
     * past its end, at the hourly run after — and over less than LATE_HOURS ago.
     */
    public function closingPeriod(CarbonImmutable $now): ?string
    {
        $before = $this->currentPeriod($now->subHours(self::LATE_HOURS));

        return $before !== null && $before !== $this->currentPeriod($now)
            && EngagementBoardPeriod::query()->where('board_id', $this->id)->where('period', $before)->doesntExist() ? $before : null;
    }

    /**
     * Whether a period of the board is over and may be closed at a moment: CLOSE_AFTER minutes past its end, so the
     * facts of its last moments are in its scores. Never for all time.
     */
    public function isOver(string $period, CarbonImmutable $now): bool
    {
        $end = $this->bounds($period)[1];

        return $end !== null && $end->addMinutes(self::CLOSE_AFTER)->lessThanOrEqualTo($now);
    }
}
