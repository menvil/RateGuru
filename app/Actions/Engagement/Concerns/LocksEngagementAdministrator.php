<?php

namespace App\Actions\Engagement\Concerns;

use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Models\Concerns\LocksActorForWrite;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * The administrator behind a change to Engagement, read again under lock
 * inside the change's transaction: one who may no longer manage Engagement —
 * demoted, suspended, deleted meanwhile — is refused before anything is
 * written.
 */
trait LocksEngagementAdministrator
{
    use LocksActorForWrite;

    /** @throws CannotManageEngagementException */
    private function lockAdministrator(User $admin): User
    {
        $locked = $this->lockActor($admin);

        if ($locked === null || ! Gate::forUser($locked)->allows('manage-engagement')) {
            throw CannotManageEngagementException::becauseUserIsNotAllowed();
        }

        return $locked;
    }
}
