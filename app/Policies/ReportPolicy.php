<?php

namespace App\Policies;

use App\Models\Report;
use App\Models\User;

class ReportPolicy
{
    /**
     * The panel's list of reports: staff's. The panel lets a translator in to
     * translate and nothing else, so it is not shown this list; without this
     * the panel would open it to whoever it lets in.
     */
    public function viewAny(User $user): bool
    {
        return $user->isStaff() && $user->canAccessPrivilegedPanel();
    }

    public function resolve(User $user, Report $report): bool
    {
        return $this->canProcess($user);
    }

    public function ignore(User $user, Report $report): bool
    {
        return $this->canProcess($user);
    }

    public function reopen(User $user, Report $report): bool
    {
        return $this->canProcess($user);
    }

    private function canProcess(User $user): bool
    {
        // Role AND lifecycle: a sanctioned moderator/admin loses
        // report processing until restored to Active.
        return ($user->isModerator() || $user->isAdmin())
            && $user->canAccessPrivilegedPanel();
    }
}
