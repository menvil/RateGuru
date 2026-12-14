<?php

namespace App\Actions\Users;

use App\Models\Concerns\LocksActorForWrite;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Whether a member shows their level by their name (docs/architecture/engagement.md,
 * "On the site"): theirs to hide. Living accounts only, read again under lock.
 */
final class UpdateLevelVisibilityAction
{
    use LocksActorForWrite;

    /** @return bool whether it was written: never for an account that can no longer sign in */
    public function handle(User $user, bool $showLevel): bool
    {
        return DB::transaction(function () use ($user, $showLevel): bool {
            $locked = $this->lockActor($user);

            if ($locked === null || ! $locked->canAuthenticate()) {
                return false;
            }

            $locked->forceFill(['show_level' => $showLevel])->save();
            $user->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
    }
}
