<?php

namespace App\Actions\Engagement;

use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;

/**
 * A member's notice claimed for a moment (docs/architecture/engagement.md,
 * "On the site"): read by this request alone — a second device or tab showing
 * the same notice at once finds it read already — so a moment is shown once.
 */
final class ClaimEngagementNoticeAction
{
    /** @return DatabaseNotification|null the notice, where this request read it */
    public function handle(User $member, string $noticeId): ?DatabaseNotification
    {
        // One write, of the member's own notice while it is unread: whoever writes it first has it.
        if ($member->notifications()->whereKey($noticeId)->whereNull('read_at')->update(['read_at' => now()]) !== 1) {
            return null;
        }

        return $member->notifications()->whereKey($noticeId)->first();
    }

    /**
     * The member's other notices said with it, read in one write.
     *
     * @param  list<string>  $noticeIds
     */
    public function readAlong(User $member, array $noticeIds): void
    {
        if ($noticeIds !== []) {
            $member->notifications()->whereKey($noticeIds)->whereNull('read_at')->update(['read_at' => now()]);
        }
    }
}
