<?php

namespace App\Actions\Push;

use App\Enums\PushGoneReason;
use App\Enums\PushMode;
use App\Exceptions\Push\PushSubscriptionRefusedException;
use App\Models\PushSetting;
use App\Models\PushSubscription;
use App\Models\User;
use App\Support\Privacy\MeasurementSwitchNote;
use App\Support\Push\PushDevice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * Keeps a browser's subscription (docs/architecture/push.md,
 * "Subscriptions"): new, or the same one again — its language, time zone
 * and account brought up to date. The address alone does not find it: the
 * keys the browser sends must be the ones kept, so someone who learnt an
 * address can neither swap in their own key nor tie it to their account.
 *
 * An account keeps a bounded number of active subscriptions; a new one past
 * the bound retires the one seen longest ago. In the Test mode only an
 * administrator subscribes; while it is off, nobody does.
 */
final class SavePushSubscriptionAction
{
    public function __construct(private readonly TiePushDeviceToMemberAction $tie) {}

    /**
     * @param  array{endpoint: string, p256dh: string, auth: string, timezone: string}  $subscription  as PushSubscriptionInput read it
     * @param  string  $subscribedWith  the public key the browser subscribed with, as the page that asked had it
     * @param  string|null  $visitorHash  the browser's, while it lets the site measure; null otherwise, and then none is kept
     *
     * @throws PushSubscriptionRefusedException
     */
    public function handle(?User $user, #[SensitiveParameter] array $subscription, string $locale, string $userAgent, bool $installedApp, string $subscribedWith, ?string $visitorHash = null): PushSubscription
    {
        $kept = DB::transaction(function () use ($user, $subscription, $locale, $userAgent, $installedApp, $subscribedWith, $visitorHash): PushSubscription {
            // The account, then the settings, as the key and mode actions take them. The settings are only shared: two
            // browsers subscribe side by side, and new keys still can't come between this check and the save.
            // The member the kept row may already be tied to takes their lock too, before any subscription's, so a device
            // of theirs brought back here counts against their devices as every tie does.
            $tiedTo = PushSubscription::query()->where('endpoint_hash', PushSubscription::hashOf($subscription['endpoint']))->value('user_id');
            $members = array_values(array_unique(array_filter([$user?->getKey(), $tiedTo])));
            sort($members);
            $locked = [];

            foreach ($members as $member) {
                $locked[(int) $member] = User::query()->whereKey($member)->lockForUpdate()->first();
            }

            $owner = $user === null ? null : ($locked[(int) $user->getKey()] ?? null);
            $settings = PushSetting::query()->whereKey(1)->sharedLock()->first() ?? PushSetting::current();

            if ($settings->readablePrivateKey() === null || $settings->mode === PushMode::Off) {
                throw new PushSubscriptionRefusedException('Notifications are off.');
            }

            // A page opened before new keys were made subscribes with the old ones, which no push service takes a push for.
            if (! hash_equals((string) $settings->vapid_public_key, $subscribedWith)) {
                throw new PushSubscriptionRefusedException('The keys changed after this page was opened. Reload it and subscribe again.');
            }

            if ($settings->mode === PushMode::Test && ($owner === null || ! $owner->can('manage-push-notifications'))) {
                throw new PushSubscriptionRefusedException('Notifications are being tried out by administrators.');
            }

            $now = CarbonImmutable::now();
            $device = PushDevice::of($userAgent);
            $hash = PushSubscription::hashOf($subscription['endpoint']);
            $kept = PushSubscription::query()->where('endpoint_hash', $hash)->lockForUpdate()->first();

            if ($kept !== null && (! hash_equals($kept->auth, $subscription['auth']) || ! hash_equals($kept->p256dh, $subscription['p256dh']))) {
                throw new PushSubscriptionRefusedException('This subscription is known by other keys.');
            }

            // Made with the site's keys before they were replaced: no push service takes a push for it any more.
            if ($kept?->gone_reason === PushGoneReason::KeysReplaced) {
                throw new PushSubscriptionRefusedException('This browser subscribed with keys that have since been replaced. Subscribe it again.');
            }

            $tiedBefore = $kept?->user_id;
            $kept ??= new PushSubscription([
                'endpoint' => $subscription['endpoint'],
                'endpoint_hash' => $hash,
                'p256dh' => $subscription['p256dh'],
                'auth' => $subscription['auth'],
            ]);

            // The account is the tie's to set (below), with the choices that come with it. A device brought back with
            // nobody signed in comes back untied: whoever was signed in on it last has signed out since.
            if ($owner === null && $kept->exists && $kept->gone_at !== null) {
                $kept->user_id = null;
            }

            $kept->forceFill([
                'visitor_hash' => $visitorHash,
                'locale' => $locale,
                'timezone' => $subscription['timezone'],
                'platform' => $device['platform'],
                'browser' => $device['browser'],
                'installed_app' => $installedApp,
                'last_seen_at' => $now,
                'gone_at' => null,
                'gone_reason' => null,
                // Back in use, it is the device's row again, leading nowhere else.
                'replaced_by_id' => null,
            ])->save();

            // A device newly tied to a member takes the member's choices; either way the account keeps within its devices.
            if ($owner !== null && $tiedBefore !== (int) $owner->id) {
                $this->tie->handle($kept, $owner, $now);
            } elseif ($kept->user_id !== null && isset($locked[(int) $kept->user_id])) {
                // A member's device subscribed again — by them, or by a guest in their browser: the account keeps within
                // its devices, under the lock taken above.
                $this->tie->keepWithinLimit((int) $kept->user_id, (int) $kept->id, $now);
            }

            return $kept;
        });

        // Written down with the cookies from before the browser turned measurement off: forgotten again (MeasurementSwitchNote).
        if ($visitorHash !== null && MeasurementSwitchNote::turnedOff($visitorHash)) {
            app(ForgetPushBrowserAction::class)->handle($visitorHash);
        }

        return $kept;
    }
}
