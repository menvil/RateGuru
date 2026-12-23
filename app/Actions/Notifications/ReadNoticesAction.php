<?php

namespace App\Actions\Notifications;

use App\Models\User;
use App\Notifications\SiteTextReviewNotice;
use App\Queries\Notifications\BellNoticesQuery;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** What a member has read of their bell. The bell of their other open pages follows. */
final readonly class ReadNoticesAction
{
    public function __construct(
        private BellNoticesQuery $notices,
        private TellUnreadNoticesAction $bell,
    ) {}

    /**
     * The notice, read by now, or null when the member has none such. Given how it stood on the page
     * (BellNoticesQuery::stamp()), one that says more by now is left unread: the member has not seen that yet.
     */
    public function one(User $member, string $noticeId, ?string $asShown = null): ?DatabaseNotification
    {
        if (! Str::isUuid($noticeId)) {
            return null;
        }

        return DB::transaction(function () use ($member, $noticeId, $asShown): ?DatabaseNotification {
            // A notice gives way to one that says more under its reader's lock and its own id
            // (LifecycleSafeDatabaseNotifier): held here too, so what is marked read is what was looked at.
            User::query()->whereKey($member->id)->lockForUpdate()->first(['id']);

            // Only what the site's bell shows: a Translation notice is read in the admin panel, never here.
            $notice = $member->notifications()
                ->whereKey($noticeId)
                ->where('type', '!=', SiteTextReviewNotice::class)
                ->first();

            if ($notice instanceof DatabaseNotification && $notice->read_at === null && in_array($asShown, [null, BellNoticesQuery::stamp($notice)], true)) {
                $notice->markAsRead();
                $this->bell->afterwards((int) $member->id);
            }

            return $notice;
        });
    }

    /** Every notice the bell counts, those past the ones it lists among them. */
    public function all(User $member): void
    {
        $this->notices->shown($member->unreadNotifications())->update(['read_at' => now()]);
        $this->bell->afterwards((int) $member->id);
    }
}
