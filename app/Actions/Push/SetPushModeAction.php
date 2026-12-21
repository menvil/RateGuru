<?php

namespace App\Actions\Push;

use App\Actions\Push\Concerns\LocksPushSettings;
use App\Enums\PushMode;
use App\Exceptions\Push\CannotManagePushException;
use App\Models\PushSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Sets whom web push reaches: nobody, the administrators' own devices, or
 * everyone who subscribed (docs/architecture/push.md). Nothing reaches
 * anyone without the site's keys.
 */
final class SetPushModeAction
{
    use LocksPushSettings;

    /** @throws CannotManagePushException */
    public function handle(User $admin, PushMode $mode, int $expectedLockVersion): PushSetting
    {
        return DB::transaction(function () use ($admin, $mode, $expectedLockVersion): PushSetting {
            $locked = $this->lockAdministrator($admin);
            $settings = $this->lockSettings($expectedLockVersion);

            if ($mode !== PushMode::Off && ! $settings->hasKeys()) {
                throw CannotManagePushException::because('Create the keys first: without them no browser can subscribe.');
            }

            if ($settings->mode === $mode) {
                return $settings;
            }

            $settings->forceFill([
                'mode' => $mode,
                'updated_by_user_id' => (int) $locked->id,
                'lock_version' => $settings->lock_version + 1,
            ])->save();

            return $settings;
        });
    }
}
