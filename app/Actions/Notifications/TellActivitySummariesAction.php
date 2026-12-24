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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Tells each member, once a day and in the evening of their own time, how many votes and followers the day brought
 * (docs/architecture/notifications.md, "The evening's summary"): one notice instead of one for each, and none on a day
 * that brought nothing. One not read yet gives way to the new one, which counts both.
 *
 * `users.activity_told_until` keeps up to which moment a member's news was counted, whether an evening told of it or left
 * it out as switched off; the next evening goes on from there.
 */
final readonly class TellActivitySummariesAction
{
    /** How recent the news is that an evening tells of: a day, and more for evenings the scheduler missed. The first counts as far back. */
    public const int LOOKBACK_HOURS = 72;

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

        $due = fn (Builder $members): Builder => $members->whereNull('activity_told_until')
            ->orWhere('activity_told_until', '<=', $now->subHours(self::GAP_HOURS)->utc());

        foreach ($this->activity->membersWithNews($now->subHours(self::LOOKBACK_HOURS))->chunk(self::MEMBERS_AT_A_TIME) as $ids) {
            // Not a Persona: nobody reads its bell.
            foreach (User::query()->whereKey($ids->all())->whereNull('anonymized_at')->where('role', '!=', UserRole::Persona)->where($due)->get() as $member) {
                $slot = DailySlot::at((string) $member->timezone, (string) config('push.send_at'), $now, (string) config('push.default_timezone'));

                if (! $slot->open) {
                    continue;
                }

                // One who cannot be told is reported and told on a later run; the others are told now.
                try {
                    $told += $this->tell($member, $follows, $now) ? 1 : 0;
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        }

        return $told;
    }

    private function tell(User $member, bool $follows, CarbonImmutable $now): bool
    {
        return DB::transaction(function () use ($member, $follows, $now): bool {
            $locked = User::query()->whereKey($member->id)->lockForUpdate()->first();

            if ($locked === null || $locked->isTombstoned()) {
                return false;
            }

            $toldUntil = $locked->activity_told_until;

            // Told meanwhile, by a run that overlaps this one.
            if ($toldUntil !== null && $toldUntil->greaterThan($now->subHours(self::GAP_HOURS))) {
                return false;
            }

            // A moment short of now: what is being written this second is counted tomorrow rather than never.
            $until = $now->subMinute()->startOfSecond();
            $since = $toldUntil ?? $now->subHours(self::LOOKBACK_HOURS);
            $votes = $this->activity->votes($locked, $since, $until);
            $followers = $this->activity->followers($locked, $since, $until);

            if ($votes + $followers === 0) {
                return false;
            }

            // Counted, told or not: what is switched off this evening is not told on a later one.
            User::query()->whereKey($locked->id)->toBase()->update(['activity_told_until' => $until->utc()]);

            $votesWanted = $locked->wantsNotice(NoticeKind::Votes);
            $followersWanted = $follows && $locked->wantsNotice(NoticeKind::Followers);
            $votes = $votesWanted ? $votes : 0;
            $followers = $followersWanted ? $followers : 0;

            if ($votes + $followers === 0) {
                return false;
            }

            $unread = $locked->unreadNotifications()->where('type', ActivitySummaryNotification::class)->first();

            if ($unread !== null) {
                // Both in one, and no more than there is by now: a vote taken back and given again is one. What was
                // switched off since is not said again.
                $since = CarbonImmutable::parse((string) $unread->data['since']);
                $votes = $votesWanted ? min($votes + (int) $unread->data['votes'], $this->activity->votes($locked, $since, $until)) : 0;
                $followers = $followersWanted ? min($followers + (int) $unread->data['followers'], $this->activity->followers($locked, $since, $until)) : 0;
            }

            $summary = new ActivitySummaryNotification($votes, $followers, overDays: $unread !== null, since: $since);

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
