<?php

namespace App\Actions\Users;

use App\Enums\FeedContentMode;
use App\Models\Concerns\LocksActorForWrite;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * A member's choice of which posts their feed shows, kept on their account so
 * every browser they sign in on follows it.
 */
final class UpdateContentModePreferenceAction
{
    use LocksActorForWrite;

    public function handle(User $user, FeedContentMode $mode): void
    {
        // Living accounts only: a stale request never writes to a deleted
        // account. Skipped silently — the browser's own choice already holds.
        DB::transaction(function () use ($user, $mode): void {
            $locked = $this->lockActor($user);

            if ($locked === null || ! $locked->canAuthenticate()) {
                return;
            }

            $locked->forceFill(['content_mode' => $mode->value])->save();
            $user->setRawAttributes($locked->getAttributes(), true);
        });
    }
}
