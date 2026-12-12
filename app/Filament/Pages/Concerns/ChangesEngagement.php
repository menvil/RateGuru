<?php

namespace App\Filament\Pages\Concerns;

use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Models\User;

/**
 * An Engagement screen's way with the administrator behind a change: the one
 * signed in, and a refusal said in a toast — that they can no longer manage
 * Engagement, or why the change cannot be made.
 */
trait ChangesEngagement
{
    private function engagementAdmin(): User
    {
        $admin = auth()->user();

        if (! $admin instanceof User) {
            abort(403);
        }

        return $admin;
    }

    private function refused(CannotManageEngagementException $exception): void
    {
        $this->dispatch('rg-admin-toast', message: $exception->isNotAllowed() ? 'You can no longer manage Engagement.' : $exception->getMessage(), tone: 'danger');
    }
}
