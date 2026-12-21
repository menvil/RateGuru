<?php

namespace App\Actions\Push\Concerns;

use App\Enums\PushMode;
use App\Exceptions\Push\CannotManagePushException;
use App\Models\PushSetting;
use App\Models\User;

/**
 * What every Growth → Notifications action takes first, inside its
 * transaction: the administrator, locked and asked again, and the settings
 * row, locked — made with its defaults the first time anything is saved.
 */
trait LocksPushSettings
{
    /** @throws CannotManagePushException */
    private function lockAdministrator(User $admin): User
    {
        $locked = User::query()->whereKey($admin->getKey())->lockForUpdate()->first();

        if ($locked === null || ! $locked->can('manage-push-notifications')) {
            throw CannotManagePushException::becauseUserIsNotAllowed();
        }

        return $locked;
    }

    /** @throws CannotManagePushException */
    private function lockSettings(?int $expectedLockVersion = null): PushSetting
    {
        // The row, made with its defaults by whichever save comes first; one made meanwhile by another is kept.
        PushSetting::query()->insertOrIgnore(['id' => 1, 'mode' => PushMode::Off->value, 'lock_version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $settings = PushSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();

        if ($expectedLockVersion !== null && $settings->lock_version !== $expectedLockVersion) {
            throw CannotManagePushException::becauseItChanged();
        }

        return $settings;
    }
}
