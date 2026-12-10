<?php

namespace App\Policies;

use App\Models\User;

/**
 * Who opens and runs Engagement in the admin (docs/admin/engagement.md): an
 * active administrator, and nobody else.
 */
final class EngagementPolicy
{
    public function manage(User $user): bool
    {
        return $user->isAdmin()
            && $user->canAccessPrivilegedPanel();
    }
}
