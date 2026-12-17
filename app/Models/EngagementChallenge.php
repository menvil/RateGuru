<?php

namespace App\Models;

use App\Support\Engagement\Conditions\EngagementCondition;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A challenge (docs/architecture/engagement.md, "Challenges"): who it is for,
 * when members may join it and how many days each then has, its tasks — a
 * condition — the reward everyone who does them gets, and the prize the first
 * ones get: as many as it has, entries overbooked by a share, as an airline
 * sells seats. A share of the members it is for never see it, to measure it
 * against.
 *
 * @property int $id
 * @property string $key
 * @property string $name
 * @property array<string, string>|null $name_translations
 * @property string|null $description
 * @property array<string, string>|null $description_translations
 * @property string|null $rules
 * @property array<string, string>|null $rules_translations
 * @property string $status
 * @property CarbonImmutable|null $opens_at
 * @property CarbonImmutable|null $closes_at
 * @property int $days
 * @property array<string, mixed> $audience
 * @property array<string, mixed> $tasks
 * @property list<array<string, mixed>> $rewards
 * @property string|null $prize
 * @property array<string, string>|null $prize_translations
 * @property int $prizes
 * @property int $overbooking
 * @property int $control
 */
class EngagementChallenge extends Model
{
    public const string DRAFT = 'draft';

    /** Taking entries between its dates; its members doing its tasks. */
    public const string LIVE = 'live';

    /** Taking no entries; its members who joined still doing its tasks. */
    public const string PAUSED = 'paused';

    /** Over: no entries, and the tasks of those still doing them no longer count. */
    public const string FINISHED = 'finished';

    public const array STATUSES = [self::DRAFT, self::LIVE, self::PAUSED, self::FINISHED];

    /** Who it is for: every member, those who signed up since it opened, or those away a number of days. */
    public const string EVERYONE = 'everyone';

    public const string NEW = 'new';

    public const string AWAY = 'away';

    public const array AUDIENCES = [self::EVERYONE, self::NEW, self::AWAY];

    /** The most days a member has to do its tasks. */
    public const int MOST_DAYS = 90;

    /** The most it can be overbooked: three times as many more entries as prizes. */
    public const int MOST_OVERBOOKING = 300;

    /** The largest control group: half of the members it is for. */
    public const int MOST_CONTROL = 50;

    /** Where the signals the tasks of the challenges counting read are kept: every fact the site writes asks. */
    public const string SIGNALS_KEY = 'engagement.challenge_signals';

    protected $fillable = [
        'key', 'name', 'name_translations', 'description', 'description_translations', 'rules', 'rules_translations', 'status',
        'opens_at', 'closes_at', 'days', 'audience', 'tasks', 'rewards', 'prize', 'prize_translations', 'prizes', 'overbooking', 'control',
    ];

    protected function casts(): array
    {
        return [
            'name_translations' => 'array',
            'description_translations' => 'array',
            'rules_translations' => 'array',
            'opens_at' => 'immutable_datetime',
            'closes_at' => 'immutable_datetime',
            'days' => 'integer',
            'audience' => 'array',
            'tasks' => 'array',
            'rewards' => 'array',
            'prize_translations' => 'array',
            'prizes' => 'integer',
            'overbooking' => 'integer',
            'control' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        // Once what saved it commits: a fact read meanwhile would hold the signals as they were before it.
        static::saved(fn () => DB::afterCommit(fn () => Cache::forget(self::SIGNALS_KEY)));
        static::deleted(fn () => DB::afterCommit(fn () => Cache::forget(self::SIGNALS_KEY)));
    }

    /** @return list<string> the signals its tasks read */
    public function readsSignals(): array
    {
        return array_values(array_unique(array_map(fn ($row): string => $row->signal->value, $this->parsedTasks()->rows)));
    }

    /**
     * @return list<string> the signals the tasks of the challenges whose members' tasks count — live or paused — read: a
     *                      member's fact of one may complete a challenge
     */
    public static function signals(): array
    {
        // A challenge whose tasks cannot be read is reported and passed over: every fact the site writes asks this.
        return Cache::remember(self::SIGNALS_KEY, 300, fn (): array => self::query()->whereIn('status', [self::LIVE, self::PAUSED])->get()
            ->flatMap(function (self $challenge): array {
                try {
                    return $challenge->readsSignals();
                } catch (InvalidArgumentException $exception) {
                    report($exception);

                    return [];
                }
            })->unique()->values()->all());
    }

    /** @param  Builder<self>  $query */
    public function scopeTakingEntries(Builder $query, CarbonImmutable $now): void
    {
        $query->where('status', self::LIVE)
            ->where('opens_at', '<=', $now->utc())
            ->where(fn (Builder $open) => $open->whereNull('closes_at')->orWhere('closes_at', '>', $now->utc()));
    }

    /** @return HasMany<EngagementChallengeCode, $this> its prize codes, loaded ahead or typed as given */
    public function codes(): HasMany
    {
        return $this->hasMany(EngagementChallengeCode::class, 'challenge_id');
    }

    /** @return HasMany<EngagementChallengeEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(EngagementChallengeEntry::class, 'challenge_id');
    }

    /** Its tasks: a row may count the member's days in it. */
    public function parsedTasks(): EngagementCondition
    {
        return EngagementCondition::fromArray($this->tasks, joined: true);
    }

    /** Whether members may join it now: live, and between its dates. */
    public function takesEntries(CarbonImmutable $now): bool
    {
        return $this->status === self::LIVE
            && $this->opens_at !== null && $this->opens_at->lte($now)
            && ($this->closes_at === null || $this->closes_at->gt($now));
    }

    /** Whether the tasks of the members who joined still count: live or paused, never once finished. */
    public function counts(): bool
    {
        return in_array($this->status, [self::LIVE, self::PAUSED], true);
    }

    /** Who it is for: everyone, new members or members away (AUDIENCES). */
    public function audienceWho(): string
    {
        $who = $this->audience['who'] ?? self::EVERYONE;

        return in_array($who, self::AUDIENCES, true) ? $who : self::EVERYONE;
    }

    /** @return list<string> the countries of sign-up it is for, ISO codes; none for every country */
    public function countries(): array
    {
        $codes = array_map(fn (mixed $code): string => is_string($code) ? strtoupper(trim($code)) : '', $this->audience['countries'] ?? []);

        return array_values(array_unique(array_filter($codes, fn (string $code): bool => preg_match('/\A[A-Z]{2}\z/', $code) === 1)));
    }

    /** How many days away a member is to be one it is for, when it is for members away. */
    public function awayDays(): int
    {
        return max(1, (int) ($this->audience['away_days'] ?? 30));
    }

    /**
     * How many may have joined and not run out of time — those doing its tasks and those who did them: its prizes and
     * as many more as it is overbooked by; null for no limit, a challenge without a prize.
     */
    public function seats(): ?int
    {
        // As made, before it is read back, a challenge holds none of what it was made without.
        return self::seatsFor((int) $this->prizes, (int) $this->overbooking);
    }

    /**
     * Its prizes given out or waiting for a check — a prize given to an account since deleted among them: its code stays
     * given, its entry gone.
     */
    public function claimedPrizes(): int
    {
        return $this->entries()->whereIn('prize', EngagementChallengeEntry::CLAIMED)->count() + $this->codes()->givenAway()->count();
    }

    /**
     * Whether a member can still join it, its seats taken and its prizes given out or waiting so far: a seat left, and a
     * prize. What joining checks and what a member's journey offers alike.
     */
    public function hasRoom(int $seated, int $claimed): bool
    {
        $seats = $this->seats();

        return $seats === null || ($seated < $seats && $claimed < $this->prizes);
    }

    /** The seats so many prizes leave, overbooked by a share: what members may join and what an editor says alike. */
    public static function seatsFor(int $prizes, int $overbooking): ?int
    {
        return $prizes > 0 ? intdiv($prizes * (100 + $overbooking), 100) : null;
    }

    /** Whether a member it is for is in its control group, who never see it: the same answer every time it is asked. */
    public function keepsOut(int $userId): bool
    {
        return $this->control > 0 && crc32("{$this->id}:{$userId}") % 100 < $this->control;
    }
}
