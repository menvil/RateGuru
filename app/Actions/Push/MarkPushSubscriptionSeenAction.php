<?php

namespace App\Actions\Push;

use App\Models\PushSubscription;
use App\Models\User;
use App\Support\Privacy\MeasurementSwitchNote;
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

    /** @return int|null the subscription found for what the browser said, or null — none, or one renewed or ended meanwhile */
    public function handle(#[SensitiveParameter] string $endpoint, #[SensitiveParameter] string $auth, ?User $user, string $locale, ?string $visitorHash, bool $standalone, mixed $timezone): ?int
    {
        $canonical = $this->hosts->canonical($endpoint);
        $found = $canonical === null ? null : PushSubscription::identified($canonical, $auth);

        if ($found === null) {
            return null;
        }

        $now = CarbonImmutable::now();

        // Found again under its lock, still at that address: a renewal that moved it meanwhile leaves the page to say seen again.
        $seen = DB::transaction(function () use ($found, $user, $locale, $visitorHash, $standalone, $timezone, $now): ?int {
            // The member's lock first, as subscribing and choosing take it, so they never deadlock — whether or not the
            // device turns out to need tying by the time it is locked.
            if ($user !== null) {
                User::query()->whereKey($user->getKey())->lockForUpdate()->first();
            }

            $subscription = PushSubscription::query()->active()->whereKey($found->id)->where('endpoint_hash', $found->endpoint_hash)->lockForUpdate()->first();

            if ($subscription === null) {
                return null;
            }

            $subscription->forceFill([
                'locale' => $locale,
                'visitor_hash' => $visitorHash,
                // An installed app and its browser share one subscription on Android: once seen in the app, it is the app's.
                'installed_app' => $subscription->installed_app || $standalone,
                'timezone' => PushSubscriptionInput::timezone($timezone, $subscription->timezone),
                'last_seen_at' => $now,
                // Back on the site: the pushes it left unopened stop counting against it.
                'unopened_in_row' => 0,
            ])->save();

            if ($user !== null && $subscription->user_id !== (int) $user->getKey()) {
                $this->tie->handle($subscription, $user, $now);
            }

            return (int) $subscription->id;
        });

        // Written down with the cookies from before the browser turned measurement off: forgotten again (MeasurementSwitchNote).
        if ($visitorHash !== null && MeasurementSwitchNote::turnedOff($visitorHash)) {
            app(ForgetPushBrowserAction::class)->handle($visitorHash);
        }

        return $seen;
    }
}
