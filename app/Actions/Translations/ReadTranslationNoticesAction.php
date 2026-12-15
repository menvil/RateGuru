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
    public function handle(User $user): int
    {
        return $user->unreadNotifications()->where('type', SiteTextReviewNotice::class)->update(['read_at' => now()]);
    }
}
