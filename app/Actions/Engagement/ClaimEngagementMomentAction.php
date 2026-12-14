<?php

namespace App\Actions\Engagement;

use App\Models\EngagementProfile;
use App\Models\User;
use App\Notifications\LevelReachedNotification;
use App\Support\Engagement\EngagementMomentClaim;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;

/**
 * A member's moment claimed as their page is shown (docs/architecture/engagement.md,
 * "On the site"): the highest new level not yet seen — two reached before, or
 * one reached since the page was read, are one moment of the highest, never a
 * step back. Its notices are held in the order of their ids — so two claims at
 * once, on two devices or tabs, wait for each other rather than deadlock, and
 * the second finds them read — and read in one write: a moment is never lost
 * half claimed. One below the member's level now says nothing new and is let
 * go.
 */
final class ClaimEngagementMomentAction
{
    /** How often a claim that met another's lock is tried again. */
    private const int ATTEMPTS = 3;

    public function handle(User $member): EngagementMomentClaim
    {
        return DB::transaction(function () use ($member): EngagementMomentClaim {
            $unread = $member->unreadNotifications()->where('type', LevelReachedNotification::class)
                ->reorder()->orderBy('id')->lockForUpdate()->get()
                ->sortByDesc(fn (DatabaseNotification $notice): int => (int) ($notice->data['level'] ?? 0))->values();
            $notice = $unread->first();

            if (! $notice instanceof DatabaseNotification) {
                return new EngagementMomentClaim;
            }

            $level = (int) ($notice->data['level'] ?? 0);
            $member->notifications()->whereKey($unread->modelKeys())->update(['read_at' => now()]);

            return $level < (int) EngagementProfile::query()->whereKey($member->id)->value('level')
                ? new EngagementMomentClaim
                : new EngagementMomentClaim((string) $notice->id, 'level', ['level' => $level]);
        }, self::ATTEMPTS);
    }
}
