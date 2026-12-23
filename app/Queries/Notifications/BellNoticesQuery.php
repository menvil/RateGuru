<?php

namespace App\Queries\Notifications;

use App\Models\User;
use App\Notifications\ChallengeCompletedNotification;
use App\Notifications\ChallengePrizeGivenNotification;
use App\Notifications\ChallengePrizeRefusedNotification;
use App\Notifications\LevelReachedNotification;
use App\Notifications\MedalEarnedNotification;
use App\Notifications\MedalsSummaryNotification;
use App\Notifications\QuestCompletedNotification;
use App\Notifications\SiteTextReviewNotice;
use App\Notifications\StreakAtRiskNotification;
use App\Notifications\TitleUnlockedNotification;
use App\Support\Engagement\EngagementOnSite;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * The notices the site's bell shows, and how many of them a member has not read: one answer for the bell on the page
 * and for the count its open pages are told of (TellUnreadNoticesAction).
 */
final readonly class BellNoticesQuery
{
    /** Said only while members see Engagement: switched off, their links would lead nowhere. */
    private const array ENGAGEMENT = [
        LevelReachedNotification::class,
        MedalEarnedNotification::class,
        MedalsSummaryNotification::class,
        StreakAtRiskNotification::class,
        QuestCompletedNotification::class,
        ChallengeCompletedNotification::class,
        ChallengePrizeGivenNotification::class,
        ChallengePrizeRefusedNotification::class,
        TitleUnlockedNotification::class,
    ];

    public function __construct(private EngagementOnSite $engagement) {}

    /**
     * Of a member's notices, those the bell shows. One about the administration's own work is the admin panel's, never
     * the site's.
     *
     * @template TRelation of Relation
     *
     * @param  TRelation  $notices
     * @return TRelation
     */
    public function shown(mixed $notices): mixed
    {
        $notices = $notices->where('type', '!=', SiteTextReviewNotice::class);

        return $this->engagement->isOn() ? $notices : $notices->whereNotIn('type', self::ENGAGEMENT);
    }

    /**
     * The count as a page is told it, with the moment it was asked for, in microseconds: of two, the later one is right,
     * whichever arrives last. The moment comes before the count, so whatever happened by then is in it.
     *
     * @return array{unread: int, at: int}
     */
    public function unreadNow(User $member): array
    {
        $at = (int) now()->getPreciseTimestamp();

        return ['unread' => $this->shown($member->unreadNotifications())->count(), 'at' => $at];
    }

    /**
     * The newest notice the member has not read, or an empty string: the same number of them may stand for others than
     * an open list shows, one read elsewhere and another arrived.
     */
    public function newestUnread(User $member): string
    {
        return (string) $this->shown($member->unreadNotifications())->orderByDesc('id')->value('id');
    }
}
