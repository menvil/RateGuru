<?php

namespace App\Actions\Push;

use App\Enums\PushGoneReason;
use App\Models\PushSubscription;
use App\Support\Push\PushServiceHosts;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * Turns notifications off on one device, at its person's word: the browser
 * that holds the subscription — its address and auth secret together — and
 * nobody else. The subscription is kept for the counts it took part in, and
 * sent nothing again unless the device subscribes anew.
 */
final class UnsubscribeFromPushAction
{
    public function __construct(private readonly PushServiceHosts $hosts) {}

    public function handle(#[SensitiveParameter] string $endpoint, #[SensitiveParameter] string $auth): bool
    {
        $canonical = $this->hosts->canonical($endpoint);
        $subscription = $canonical === null ? null : PushSubscription::identified($canonical, $auth);

        if ($subscription === null) {
            return false;
        }

        return PushSubscription::query()->whereKey($subscription->id)->whereNull('gone_at')
            ->update(['gone_at' => CarbonImmutable::now(), 'gone_reason' => PushGoneReason::Unsubscribed]) === 1;
    }
}
