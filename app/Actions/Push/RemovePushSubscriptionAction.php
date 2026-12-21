<?php

namespace App\Actions\Push;

use App\Enums\PushGoneReason;
use App\Models\PushSubscription;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Stops sending to one of a person's own devices: the subscription is kept
 * for the counts it took part in, and sent nothing again unless the device
 * subscribes anew.
 */
final class RemovePushSubscriptionAction
{
    public function handle(User $user, int $subscriptionId): bool
    {
        return PushSubscription::query()->whereKey($subscriptionId)->where('user_id', $user->getKey())->active()
            ->update(['gone_at' => CarbonImmutable::now(), 'gone_reason' => PushGoneReason::Unsubscribed]) === 1;
    }
}
