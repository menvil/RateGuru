<?php

namespace App\Actions\Push;

use App\Models\PushSubscription;
use App\Models\User;
use App\Support\Push\PushServiceHosts;
use App\Support\Push\PushSubscriptionInput;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * That a subscribed browser was on the site (docs/architecture/push.md,
 * "Subscriptions"): its language, account, browser, time zone and whether
 * it runs as an installed app brought up to date, and when it was last
 * seen — what "come back" pushes are timed by. Only the browser that holds
 * the subscription can say so: its address and auth secret together.
 */
final class MarkPushSubscriptionSeenAction
{
    public function __construct(
        private readonly PushServiceHosts $hosts,
        private readonly TiePushDeviceToMemberAction $tie,
    ) {}

    /** @return int|null the subscription found for what the browser said, or null */
    public function handle(#[SensitiveParameter] string $endpoint, #[SensitiveParameter] string $auth, ?User $user, string $locale, ?string $visitorHash, bool $standalone, mixed $timezone): ?int
    {
        $canonical = $this->hosts->canonical($endpoint);
        $subscription = $canonical === null ? null : PushSubscription::identified($canonical, $auth);

        if ($subscription === null) {
            return null;
        }

        $newlyTied = $user !== null && $subscription->user_id !== (int) $user->getKey();
        $now = CarbonImmutable::now();

        // Seen and newly tied together, or neither: a retry finds it untied still and ties it then.
        DB::transaction(function () use ($subscription, $user, $locale, $visitorHash, $standalone, $timezone, $newlyTied, $now): void {
            $subscription->forceFill([
                'locale' => $locale,
                'visitor_hash' => $visitorHash,
                // An installed app and its browser share one subscription on Android: once seen in the app, it is the app's.
                'installed_app' => $subscription->installed_app || $standalone,
                'timezone' => PushSubscriptionInput::timezone($timezone, $subscription->timezone),
                'last_seen_at' => $now,
            ])->save();

            if ($newlyTied) {
                $this->tie->handle($subscription, $user, $now);
            }
        });

        return (int) $subscription->id;
    }
}
