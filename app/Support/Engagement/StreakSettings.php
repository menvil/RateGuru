<?php

namespace App\Support\Engagement;

use App\Enums\EngagementSignal;
use App\Models\EngagementSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The streaks' rules (docs/architecture/engagement.md, "Streaks"), as
 * Engagement → Streaks saves them: which of a member's actions make a day
 * count, the freezes given each week and the most a member holds, one more
 * for every week kept, and the evening reminder. A change applies from the
 * moment it is saved: days already counted stay as they were.
 */
final readonly class StreakSettings
{
    /** Each act a day can count for, and the signals that are it. */
    public const array ACTS = [
        'vote' => [EngagementSignal::VoteCast, EngagementSignal::RatingAnswered],
        'comment' => [EngagementSignal::CommentPosted],
        'post' => [EngagementSignal::PostSubmitted],
        'game' => [EngagementSignal::GameCompleted],
        'duel' => [EngagementSignal::DuelWon, EngagementSignal::DuelLost],
        'visit' => [EngagementSignal::SiteOpened],
    ];

    /** What each act is, as Engagement → Streaks says it. */
    public const array WORDS = [
        'vote' => ['A vote or a rating answer', 'On someone else’s post.'],
        'comment' => ['A comment or a reply', 'Counts once it is posted, whatever becomes of it.'],
        'post' => ['A post', 'Sent: published at once, or for moderation.'],
        'game' => ['A game played to the result', 'A game only started does not count.'],
        'duel' => ['A duel played to its end', 'Won or lost, either side of it.'],
        'visit' => ['Only opening the site', 'Makes a streak easy to keep without taking part; it says little about engagement.'],
    ];

    /** The acts a day counts for until an administrator saves others. */
    public const array COUNTED_FIRST = ['vote', 'comment', 'post', 'game', 'duel'];

    /** The hours a reminder may be sent at, in the member's own time. */
    public const array REMIND_AT = ['18:00', '19:00', '20:00', '21:00'];

    private const string KEY = 'streaks';

    private const string CACHE_KEY = 'engagement.streak_settings';

    /** @param  list<string>  $acts */
    public function __construct(
        public array $acts,
        public int $freeEachWeek,
        public int $mostFreezes,
        public bool $freezeEveryWeekKept,
        public bool $remind,
        public string $remindAt,
    ) {}

    public static function current(): self
    {
        /** @var array<string, mixed> $value */
        $value = Cache::remember(self::CACHE_KEY, 300, fn (): array => EngagementSetting::query()->find(self::KEY)->value ?? []);

        return self::fromArray($value);
    }

    /** @param  array<string, mixed>  $value */
    public static function fromArray(array $value): self
    {
        // None saved yet: the acts a day counts for at first, not nothing.
        $acts = array_values(array_intersect(array_keys(self::ACTS), is_array($value['acts'] ?? null) ? $value['acts'] : self::COUNTED_FIRST));
        $remindAt = is_string($value['remind_at'] ?? null) && in_array($value['remind_at'], self::REMIND_AT, true) ? $value['remind_at'] : '20:00';

        return new self(
            $acts,
            max(0, min(7, (int) ($value['free_each_week'] ?? 1))),
            max(0, min(10, (int) ($value['most_freezes'] ?? 2))),
            (bool) ($value['freeze_every_week_kept'] ?? true),
            (bool) ($value['remind'] ?? true),
            $remindAt,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'acts' => $this->acts,
            'free_each_week' => $this->freeEachWeek,
            'most_freezes' => $this->mostFreezes,
            'freeze_every_week_kept' => $this->freezeEveryWeekKept,
            'remind' => $this->remind,
            'remind_at' => $this->remindAt,
        ];
    }

    /** Saved, and read again from the next request on: inside the caller's transaction, the cache forgotten after it. */
    public function save(): void
    {
        EngagementSetting::query()->updateOrCreate(['key' => self::KEY], ['value' => $this->toArray()]);
        DB::afterCommit(fn () => Cache::forget(self::CACHE_KEY));
    }

    /** Whether a fact of this signal makes the member's day count for their streak. */
    public function counts(EngagementSignal $signal): bool
    {
        foreach ($this->acts as $act) {
            if (in_array($signal, self::ACTS[$act], true)) {
                return true;
            }
        }

        return false;
    }
}
