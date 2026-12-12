<?php

namespace App\Actions\Push;

use App\Actions\Push\Concerns\LocksPushSettings;
use App\Enums\PushAskMoment;
use App\Exceptions\Push\CannotManagePushException;
use App\Models\PushSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * When the site asks people to turn notifications on (docs/architecture/
 * push.md, "Asking"): the moments it asks at and how many days it stays
 * quiet after "Not now".
 */
final class SavePushAskingAction
{
    use LocksPushSettings;

    /**
     * @param  list<PushAskMoment>  $moments
     *
     * @throws CannotManagePushException
     */
    public function handle(User $admin, array $moments, int $againDays, int $expectedLockVersion): PushSetting
    {
        return DB::transaction(function () use ($admin, $moments, $againDays, $expectedLockVersion): PushSetting {
            $locked = $this->lockAdministrator($admin);
            $settings = $this->lockSettings($expectedLockVersion);

            $settings->forceFill([
                'ask_moments' => array_map(fn (PushAskMoment $moment): string => $moment->value, $moments),
                'ask_again_days' => max(1, min(90, $againDays)),
                'updated_by_user_id' => (int) $locked->id,
                'lock_version' => $settings->lock_version + 1,
            ])->save();

            return $settings;
        });
    }
}
