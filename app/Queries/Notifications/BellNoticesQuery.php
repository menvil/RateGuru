<?php

namespace App\Queries\Notifications;

use App\Actions\Engagement\TellMedalSummariesAction;
use App\Models\User;
use App\Notifications\ActivitySummaryNotification;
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
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Notifications\DatabaseNotification;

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

    /** How many notices the bell lists. */
    public const int LISTED = 10;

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
     * The notices a member has not read, as many as the bell lists, the newest first. The id breaks a tie in time, so
     * the same ones are listed each time.
     *
     * @return Collection<int, DatabaseNotification>
     */
    public function newestUnread(User $member): Collection
    {
        return $this->shown($member->unreadNotifications())->latest()->orderByDesc('id')->limit(self::LISTED)->get();
    }

    /**
     * How those stand, or an empty string without any: the same number of them may stand for others than an open list
     * shows, one read elsewhere and another arrived, or one that says more by now.
     *
     * @param  Collection<int, DatabaseNotification>  $unread
     */
    public static function stampOfAll(Collection $unread): string
    {
        return $unread->isEmpty() ? '' : hash('xxh32', $unread->map(self::stamp(...))->implode(' '));
    }

    /** A notice as it stands: another value once it says something else, and never what it says. */
    public static function stamp(DatabaseNotification $notice): string
    {
        return $notice->id.'.'.hash('xxh32', (string) $notice->getRawOriginal('data'));
    }

    /** Where a notice leads, or null for one that leads nowhere. */
    public static function address(DatabaseNotification $notice, User $member): ?string
    {
        // A summary leads to the member's profile under the name they have today, not the one they had when it was
        // written.
        $address = match ($notice->type) {
            MedalsSummaryNotification::class => TellMedalSummariesAction::medalsUrl($member),
            ActivitySummaryNotification::class => filled($member->username) ? route('profile.show', $member->username) : null,
            default => $notice->data['url'] ?? null,
        };

        return is_string($address) && ! in_array($address, ['', '#'], true) ? $address : null;
    }
}
