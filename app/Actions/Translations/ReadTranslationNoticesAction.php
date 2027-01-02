<?php

namespace App\Actions\Translations;

use App\Models\User;
use App\Notifications\SiteTextReviewNotice;

/**
 * Marks a translator's Translation notices read, as opening their list does:
 * theirs alone, only this panel's notices, never the site's, and only as many
 * as the list shows — the newest not read yet.
 */
final class ReadTranslationNoticesAction
{
    /** @return list<string> the notices it marked read, which the list then shows as new */
    public function handle(User $user, int $limit): array
    {
        // Only as many as the list shows, newest first: older ones stay unread, for the next opening.
        $unread = array_values($user->unreadNotifications()->where('type', SiteTextReviewNotice::class)->reorder()->latest()->orderByDesc('id')->limit($limit)->pluck('id')->map(fn (mixed $id): string => (string) $id)->all());

        $user->notifications()->whereKey($unread)->update(['read_at' => now()]);

        return $unread;
    }
}
