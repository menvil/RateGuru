<?php

namespace App\Actions\Users;

use App\Models\Concerns\LocksActorForWrite;
use App\Models\User;
use App\Support\Rating\ScaleCountryPreference;
use Illuminate\Support\Facades\DB;

/**
 * A member's Sizes and units: the country whose regional rating scales they
 * see, or none to follow the country they are in — kept on their account so
 * every browser they sign in on follows it.
 */
final class UpdateScaleCountryPreferenceAction
{
    use LocksActorForWrite;

    /** @param  string|null  $country  a code of App\Support\Geo\Countries; null to follow the country they are in */
    public function handle(User $user, ?string $country): void
    {
        // Living accounts only: a stale request never writes to a deleted
        // account. Skipped silently — the browser's own choice already holds.
        DB::transaction(function () use ($user, $country): void {
            $locked = $this->lockActor($user);

            if ($locked === null || ! $locked->canAuthenticate()) {
                return;
            }

            // An explicit Automatically is kept too, apart from a choice never made.
            $locked->forceFill(['scale_country' => $country ?? ScaleCountryPreference::AUTOMATIC])->save();
            $user->setRawAttributes($locked->getAttributes(), true);
        });
    }
}
