<?php

namespace App\Policies;

use App\Models\User;

/**
 * Who runs Growth → Notifications — the mode, the VAPID keys, the pushes'
 * texts and their test — an active administrator, and nobody else. The
 * push actions ask again on the locked, current row of the administrator.
 */
final class PushNotificationPolicy
{
    public function manage(User $user): bool
    {
        return $user->isAdmin()
            && $user->canAccessPrivilegedPanel();
    }
}
