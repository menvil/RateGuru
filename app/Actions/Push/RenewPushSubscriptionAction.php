<?php

namespace App\Actions\Push;

use App\Enums\PushDeliveryStatus;
use App\Enums\PushGoneReason;
use App\Models\PushDelivery;
use App\Models\PushSubscription;
use App\Support\Push\PushServiceHosts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * A subscription the browser replaced on its own — its push service renewed
 * it — told by the service worker (docs/architecture/push.md, "Service
 * worker"): the new one takes everything the old carried — account,
 * browser, language, time zone, choices — and the old one ends. Only the
 * worker that held the old one can say so: its address and auth secret
 * together.
 */
final class RenewPushSubscriptionAction
{
    public function __construct(private readonly PushServiceHosts $hosts) {}

    /**
     * @param  array{endpoint: string, p256dh: string, auth: string, timezone: string}  $fresh  as PushSubscriptionInput read it
     */
    public function handle(#[SensitiveParameter] string $oldEndpoint, #[SensitiveParameter] string $oldAuth, #[SensitiveParameter] array $fresh): bool
    {
        $canonical = $this->hosts->canonical($oldEndpoint);
        $old = $canonical === null ? null : PushSubscription::identified($canonical, $oldAuth);

        if ($old === null || PushSubscription::hashOf($fresh['endpoint']) === $old->endpoint_hash) {
            return false;
        }

        return DB::transaction(function () use ($old, $fresh): bool {
            $now = CarbonImmutable::now();
            $hash = PushSubscription::hashOf($fresh['endpoint']);
            // Two renewals at once — or a renewal and the page's own subscribing — take turns on the old row.
            $old = PushSubscription::query()->active()->whereKey($old->id)->lockForUpdate()->first();

            // An address already kept is someone's: it is never taken over this way.
            if ($old === null || PushSubscription::query()->where('endpoint_hash', $hash)->exists()) {
                return false;
            }

            $renewed = PushSubscription::query()->create([
                'endpoint' => $fresh['endpoint'],
                'endpoint_hash' => $hash,
                'p256dh' => $fresh['p256dh'],
                'auth' => $fresh['auth'],
                'user_id' => $old->user_id,
                'visitor_hash' => $old->visitor_hash,
                'locale' => $old->locale,
                'timezone' => $old->timezone,
                'platform' => $old->platform,
                'browser' => $old->browser,
                'installed_app' => $old->installed_app,
                'kinds_off' => $old->kinds_off,
                'paused_until' => $old->paused_until,
                'unopened_in_row' => $old->unopened_in_row,
                'last_seen_at' => $old->last_seen_at,
                'last_sent_at' => $old->last_sent_at,
            ]);
            PushSubscription::query()->whereKey($old->id)->update(['gone_at' => $now, 'gone_reason' => PushGoneReason::Replaced]);
            // What was queued for the old one goes to the new one.
            PushDelivery::query()->where('subscription_id', $old->id)->where('status', PushDeliveryStatus::Pending)->update(['subscription_id' => $renewed->id]);

            return true;
        });
    }
}
