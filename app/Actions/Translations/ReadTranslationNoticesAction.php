<?php

namespace App\Actions\Translations;

use App\Models\User;
use App\Notifications\SiteTextReviewNotice;

/**
 * Marks a translator's Translation notices read, as opening their list does:
 * theirs alone, and only this panel's notices, never the site's.
 */
final class ReadTranslationNoticesAction
{
    /** @return list<string> the notices it marked read, which the list then shows as new */
    public function handle(User $user): array
    {
        $unread = $user->unreadNotifications()->where('type', SiteTextReviewNotice::class)->pluck('id')->map(fn (mixed $id): string => (string) $id)->values()->all();

        $user->notifications()->whereKey($unread)->update(['read_at' => now()]);

        return $unread;
    }
}
