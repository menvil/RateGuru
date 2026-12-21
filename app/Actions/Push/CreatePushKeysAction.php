<?php

namespace App\Actions\Push;

use App\Actions\Push\Concerns\LocksPushSettings;
use App\Enums\PushGoneReason;
use App\Exceptions\Push\CannotManagePushException;
use App\Models\PushSetting;
use App\Models\PushSubscription;
use App\Models\User;
use App\Support\Push\Base64Url;
use App\Support\Push\P256;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Makes the site's VAPID key pair (docs/architecture/push.md, "Keys"): the
 * public key every browser subscribes with, the private key every push is
 * signed with, stored encrypted. Once a browser has subscribed, its
 * subscription belongs to that public key, so the keys are never made again
 * while any subscription is active — unless the private key can no longer
 * be read (the database came back without its application key): then
 * nothing can be sent with them anyway, and every subscription ends with
 * them.
 */
final class CreatePushKeysAction
{
    use LocksPushSettings;

    /** @throws CannotManagePushException */
    public function handle(User $admin, int $expectedLockVersion): PushSetting
    {
        return DB::transaction(function () use ($admin, $expectedLockVersion): PushSetting {
            $locked = $this->lockAdministrator($admin);
            $settings = $this->lockSettings($expectedLockVersion);

            $now = CarbonImmutable::now();

            if ($settings->readablePrivateKey() !== null && PushSubscription::query()->active()->exists()) {
                throw CannotManagePushException::because('Browsers have subscribed with these keys. New keys would cut every one of them off, so they stay.');
            }

            if ($settings->hasKeys()) {
                // Every one a renewal could still bring back too: made with these keys, no push service takes a push for it.
                PushSubscription::query()->renewable()->update(['gone_at' => $now, 'gone_reason' => PushGoneReason::KeysReplaced]);
                // Forgotten as it was read: the save compares the old value with the new, and an unreadable one can't be compared.
                $settings->setRawAttributes(['vapid_private_key' => null] + $settings->getAttributes(), true);
            }

            $pair = P256::generate();

            $settings->forceFill([
                'vapid_public_key' => Base64Url::encode($pair['public_raw']),
                'vapid_private_key' => $pair['private_pem'],
                'vapid_created_at' => $now,
                'updated_by_user_id' => (int) $locked->id,
                'lock_version' => $settings->lock_version + 1,
            ])->save();

            return $settings;
        });
    }
}
