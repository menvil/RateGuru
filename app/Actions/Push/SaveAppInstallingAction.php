<?php

namespace App\Actions\Push;

use App\Actions\Push\Concerns\LocksPushSettings;
use App\Enums\InstallPlatform;
use App\Enums\PushMode;
use App\Exceptions\Push\CannotManagePushException;
use App\Models\PushSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Whether, and on which devices, the site offers to be installed
 * (docs/architecture/push.md, "Installing the app"): off, to administrators
 * to try, or to everyone.
 */
final class SaveAppInstallingAction
{
    use LocksPushSettings;

    /**
     * @param  list<InstallPlatform>  $platforms
     *
     * @throws CannotManagePushException
     */
    public function handle(User $admin, PushMode $mode, array $platforms, int $expectedLockVersion): PushSetting
    {
        if ($mode !== PushMode::Off && $platforms === []) {
            throw CannotManagePushException::because('Choose at least one kind of device, or turn the offer Off.');
        }

        return DB::transaction(function () use ($admin, $mode, $platforms, $expectedLockVersion): PushSetting {
            $locked = $this->lockAdministrator($admin);
            $settings = $this->lockSettings($expectedLockVersion);

            $settings->forceFill([
                'install_mode' => $mode,
                'install_platforms' => array_map(fn (InstallPlatform $platform): string => $platform->value, $platforms),
                'updated_by_user_id' => (int) $locked->id,
                'lock_version' => $settings->lock_version + 1,
            ])->save();

            return $settings;
        });
    }
}
