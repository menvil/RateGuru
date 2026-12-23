<?php

namespace App\Actions\Notifications;

use App\Enums\NoticeKind;
use App\Enums\UserRole;
use App\Models\User;
use App\Notifications\ActivitySummaryNotification;
use App\Queries\Notifications\ActivitySummaryQuery;
use App\Support\Push\DailySlot;
use App\Support\Settings\ProjectSettingsManager;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Tells each member, once a day and in the evening of their own time, how many votes and followers the day brought
 * (docs/architecture/notifications.md, "The evening's summary"): one notice instead of one for each, and none on a day
 * that brought nothing. One not read yet gives way to the new one, which counts both.
 *
 * The notice itself remembers what was told: the member's own day, and up to which moment it counted.
 */
final readonly class TellActivitySummariesAction
{
    /** How far back it counts for someone not told anything lately: a day, and one more for a scheduler that missed an evening. */
    public const int LOOKBACK_HOURS = 48;

    /** Hours between two summaries, whatever their days say: someone who moves time zones gets no second one. */
    private const int GAP_HOURS = 18;

    private const int MEMBERS_AT_A_TIME = 200;

    public function __construct(
        private ActivitySummaryQuery $activity,
        private ProjectSettingsManager $settings,
    ) {}

    /** @return int the members told */
    public function handle(CarbonImmutable $now): int
    {
        $told = 0;
        $follows = $this->settings->featureEnabled('show_follow_buttons');

        foreach ($this->activity->membersWithNews($now->subHours(self::LOOKBACK_HOURS))->chunk(self::MEMBERS_AT_A_TIME) as $ids) {
            // Not a Persona: nobody reads its bell.
            foreach (User::query()->whereKey($ids->all())->whereNull('anonymized_at')->where('role', '!=', UserRole::Persona)->get() as $member) {
                $slot = DailySlot::at((string) $member->timezone, (string) config('push.send_at'), $now, (string) config('push.default_timezone'));

                if (! $slot->open) {
                    continue;
                }

                // One who cannot be told is reported and told on a later run; the others are told now.
                try {
                    $told += $this->tell($member, $slot->localDay, $follows, $now) ? 1 : 0;
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        }

        return $told;
    }

    private function tell(User $member, string $day, bool $follows, CarbonImmutable $now): bool
    {
        return DB::transaction(function () use ($member, $day, $follows, $now): bool {
            $locked = User::query()->whereKey($member->id)->lockForUpdate()->first();

            if ($locked === null || $locked->isTombstoned()) {
                return false;
            }

            $lookback = $now->subHours(self::LOOKBACK_HOURS);
            $earlier = $locked->notifications()->where('type', ActivitySummaryNotification::class)
                ->where(fn ($notices) => $notices->whereNull('read_at')->orWhere('created_at', '>', $lookback->utc()))
                ->reorder()->latest()->orderByDesc('id')->get();
            $last = $earlier->first();
            $toldUntil = $last instanceof DatabaseNotification ? CarbonImmutable::parse((string) $last->data['until']) : $lookback;

            if ($last instanceof DatabaseNotification && ($last->data['day'] === $day || $toldUntil->greaterThan($now->subHours(self::GAP_HOURS)))) {
                return false;
            }

            // A moment short of now: what is being written this second is counted tomorrow rather than never.
            $until = $now->subMinute()->startOfSecond();
            $since = $toldUntil->max($lookback);
            $votes = $locked->wantsNotice(NoticeKind::Votes) ? $this->activity->votes($locked, $since, $until) : 0;
            $followers = $follows && $locked->wantsNotice(NoticeKind::Followers) ? $this->activity->followers($locked, $since, $until) : 0;

            if ($votes + $followers === 0) {
                return false;
            }

            $unread = $earlier->first(fn (DatabaseNotification $notice): bool => $notice->read_at === null);
            $summary = new ActivitySummaryNotification(
                votes: $votes + (int) ($unread->data['votes'] ?? 0),
                followers: $followers + (int) ($unread->data['followers'] ?? 0),
                overDays: $unread !== null,
                until: $until,
                day: $day,
            );

            if ($unread !== null) {
                // The same id: a page that lists the one before still opens and marks it.
                $unread->delete();
                $summary->id = (string) $unread->id;
            }

            $locked->notify($summary);

            return true;
        });
    }
}
