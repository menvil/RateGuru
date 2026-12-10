<?php

namespace App\Actions\Push;

use App\Actions\Push\Concerns\LocksPushSettings;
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
 * while any subscription is active.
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

            if ($settings->hasKeys() && PushSubscription::query()->active()->exists()) {
                throw CannotManagePushException::because('Browsers have subscribed with these keys. New keys would cut every one of them off, so they stay.');
            }

            $pair = P256::generate();

            $settings->forceFill([
                'vapid_public_key' => Base64Url::encode($pair['public_raw']),
                'vapid_private_key' => $pair['private_pem'],
                'vapid_created_at' => CarbonImmutable::now(),
                'updated_by_user_id' => (int) $locked->id,
                'lock_version' => $settings->lock_version + 1,
            ])->save();

            return $settings;
        });
    }
}
