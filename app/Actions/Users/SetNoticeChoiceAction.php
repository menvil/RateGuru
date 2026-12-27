<?php

namespace App\Actions\Users;

use App\Enums\NoticeKind;
use App\Models\Concerns\LocksActorForWrite;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Switches one kind of notice in a member's bell on or off, the others as they are. */
final class SetNoticeChoiceAction
{
    use LocksActorForWrite;

    /** @return bool whether it was written: never for an account that can no longer sign in */
    public function handle(User $user, NoticeKind $kind, bool $wanted): bool
    {
        // Private-preference write: living accounts only; a stale request
        // must never persist into a Deleted tombstone.
        return DB::transaction(function () use ($user, $kind, $wanted): bool {
            $locked = $this->lockActor($user);

            if ($locked === null || ! $locked->canAuthenticate()) {
                return false;
            }

            $locked->chooseNotice($kind, $wanted)->save();
            $user->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
    }
}
