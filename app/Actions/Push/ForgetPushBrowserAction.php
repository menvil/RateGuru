<?php

namespace App\Actions\Push;

use App\Models\AppOpen;
use App\Models\PushSubscription;

/**
 * Drops a browser from the subscriptions made in it — when it stops letting
 * the site measure, or its account is deleted — so no subscription leads
 * back to what the browser did. The subscriptions keep their pushes; the
 * browser comes back only with its next "seen", while it lets the site
 * measure again. The installed app's opens in it are forgotten too.
 */
final class ForgetPushBrowserAction
{
    public function handle(?string $visitorHash): void
    {
        if ($visitorHash === null || $visitorHash === '') {
            return;
        }

        PushSubscription::query()->where('visitor_hash', $visitorHash)->update(['visitor_hash' => null]);
        AppOpen::query()->where('owner_key', 'b:'.$visitorHash)->delete();
    }
}
