<?php

namespace App\Actions\Push;

use App\Models\PushSubscription;
use App\Models\User;

/**
 * Ties a browser's subscriptions to the account it signs in to, and back
 * off it when it signs out (docs/architecture/push.md, "Subscriptions"): the
 * account's pushes reach the devices it is signed in on, and a shared
 * computer stops getting them once its person has left.
 */
final class LinkPushSubscriptionsToAccountAction
{
    public function link(string $visitorHash, User $user): void
    {
        PushSubscription::query()->active()->where('visitor_hash', $visitorHash)->update(['user_id' => $user->getKey()]);
    }

    public function unlink(string $visitorHash, User $user): void
    {
        PushSubscription::query()->active()->where('visitor_hash', $visitorHash)->where('user_id', $user->getKey())->update(['user_id' => null]);
    }
}
