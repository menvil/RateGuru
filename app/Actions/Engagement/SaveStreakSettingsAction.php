<?php

namespace App\Actions\Engagement;

use App\Actions\Engagement\Concerns\LocksEngagementAdministrator;
use App\Models\User;
use App\Support\Engagement\StreakSettings;
use Illuminate\Support\Facades\DB;

/**
 * Saves the streaks' rules from Engagement → Streaks (docs/admin/engagement.md,
 * "Streaks"), the administrator read again under lock. They apply from now on:
 * the days already counted, and the freezes members hold, stay as they are.
 */
final class SaveStreakSettingsAction
{
    use LocksEngagementAdministrator;

    public function handle(User $admin, StreakSettings $settings): void
    {
        DB::transaction(function () use ($admin, $settings): void {
            $this->lockAdministrator($admin);
            $settings->save();
        });
    }
}
