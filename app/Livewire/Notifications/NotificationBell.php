<?php

namespace App\Livewire\Notifications;

use App\Actions\Engagement\TellMedalSummariesAction;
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
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use Livewire\Attributes\On;
use Livewire\Component;

final class NotificationBell extends Component
{
    private const SHOWN = 10;

    /**
     * Whether the list is drawn. The header's bell, on every member's page,
     * starts with it not yet loaded (`:list-shown="false"`): the badge counts,
     * and the list is asked for the first time the bell is opened (showList),
     * not on every page (docs/architecture/performance.md, "The upload form and the
     * bell on demand").
     */
    public bool $listShown = true;

    public function showList(): void
    {
        $this->listShown = true;
    }

    public function getUnreadCountProperty(): int
    {
        if (! auth()->check()) {
            return 0;
        }

        return $this->shown(auth()->user()->unreadNotifications())->count();
    }

    /**
     * @return Collection<int, DatabaseNotification>
     */
    public function getNotificationsProperty(): Collection
    {
        if (! auth()->check() || ! $this->listShown) {
            return new Collection;
        }

        // Unread ones first, so every one the badge counts can be reached
        // and marked read; read ones fill whatever room is left. The id breaks
        // a tie in time, so the same ones are shown on every render.
        $user = auth()->user();
        $unread = $this->shown($user->unreadNotifications())->latest()->orderByDesc('id')->limit(self::SHOWN)->get();
        $notices = $unread->count() >= self::SHOWN
            ? $unread
            : $unread->concat($this->shown($user->readNotifications())->latest()->orderByDesc('id')->limit(self::SHOWN - $unread->count())->get());

        // A summary of medals leads to where the member's medals are now: their profile under the name they have today,
        // not the one they had when it was written.
        return $notices->each(function (DatabaseNotification $notice) use ($user): void {
            if ($notice->type === MedalsSummaryNotification::class) {
                $notice->data = [...$notice->data, 'url' => TellMedalSummariesAction::medalsUrl($user)];
            }
        });
    }

    /**
     * The notices the bell shows: a new level's or a medal's only while members see Engagement (EngagementOnSite) —
     * switched off, it says nothing of them, and their links would lead nowhere.
     *
     * @template TRelation of \Illuminate\Database\Eloquent\Relations\Relation
     *
     * @param  TRelation  $notices
     * @return TRelation
     */
    private function shown(mixed $notices): mixed
    {
        // A notice about the administration's own work is the admin panel's, never the site's.
        $notices = $notices->where('type', '!=', SiteTextReviewNotice::class);

        return app(EngagementOnSite::class)->isOn() ? $notices : $notices->whereNotIn('type', [LevelReachedNotification::class, MedalEarnedNotification::class, MedalsSummaryNotification::class, StreakAtRiskNotification::class, QuestCompletedNotification::class, ChallengeCompletedNotification::class, ChallengePrizeGivenNotification::class, ChallengePrizeRefusedNotification::class, TitleUnlockedNotification::class]);
    }

    public function markAsRead(string $notificationId): void
    {
        if (! auth()->check() || ! Str::isUuid($notificationId)) {
            return;
        }

        // Only what this bell shows: a Translation notice is read in the admin panel, never here.
        $notification = auth()->user()
            ->notifications()
            ->whereKey($notificationId)
            ->where('type', '!=', SiteTextReviewNotice::class)
            ->first();

        if ($notification === null) {
            return;
        }

        $notification->markAsRead();
    }

    /** A notice read elsewhere — a moment showing it — draws the bell again, its count with it. */
    #[On('engagement-notices-read')]
    public function noticesRead(): void {}

    public function render(): View
    {
        return view('livewire.notifications.notification-bell');
    }
}
