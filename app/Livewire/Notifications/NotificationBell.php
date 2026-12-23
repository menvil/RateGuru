<?php

namespace App\Livewire\Notifications;

use App\Actions\Engagement\TellMedalSummariesAction;
use App\Actions\Notifications\TellUnreadNoticesAction;
use App\Models\User;
use App\Notifications\MedalsSummaryNotification;
use App\Notifications\SiteTextReviewNotice;
use App\Queries\Notifications\BellNoticesQuery;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * @property-read Collection<int, DatabaseNotification> $notifications
 */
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

    /**
     * How many notices are not read, as the badge shows it: counted at every render, and turned in the page by a live
     * update (resources/js/live-updates.js) between them, with no request.
     */
    public int $unread = 0;

    public function showList(): void
    {
        $this->listShown = true;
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
        $bell = app(BellNoticesQuery::class);
        $unread = $bell->shown($user->unreadNotifications())->latest()->orderByDesc('id')->limit(self::SHOWN)->get();
        $notices = $unread->count() >= self::SHOWN
            ? $unread
            : $unread->concat($bell->shown($user->readNotifications())->latest()->orderByDesc('id')->limit(self::SHOWN - $unread->count())->get());

        // A summary of medals leads to where the member's medals are now: their profile under the name they have today,
        // not the one they had when it was written.
        return $notices->each(function (DatabaseNotification $notice) use ($user): void {
            if ($notice->type === MedalsSummaryNotification::class) {
                $notice->data = [...$notice->data, 'url' => TellMedalSummariesAction::medalsUrl($user)];
            }
        });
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

        // The member's other pages follow.
        app(TellUnreadNoticesAction::class)->afterwards((int) auth()->id());
    }

    /** A notice read elsewhere — a moment showing it — draws the bell again, its count with it. */
    #[On('engagement-notices-read')]
    public function noticesRead(): void {}

    public function render(): View
    {
        $member = auth()->user();
        $counted = $member instanceof User ? app(BellNoticesQuery::class)->unreadNow($member) : ['unread' => 0, 'at' => 0];
        $this->unread = $counted['unread'];

        // The unread ones come first, the newest of them before the others.
        $newest = $this->notifications->first();

        return view('livewire.notifications.notification-bell', [
            'newest' => $newest?->read_at === null ? $newest?->id : null,
            'countedAt' => $counted['at'],
        ]);
    }
}
