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

    /**
     * @param  string|null  $country  a code of App\Support\Geo\Countries; null to follow the country they are in
     * @param  bool  $unlessChosen  only for an account that has chosen nothing yet: a browser's choice brought in at
     *                              sign-in never overwrites one the account saved meanwhile
     */
    public function handle(User $user, ?string $country, bool $unlessChosen = false): void
    {
        // Living accounts only: a stale request never writes to a deleted
        // account. Skipped silently — the browser's own choice already holds.
        DB::transaction(function () use ($user, $country, $unlessChosen): void {
            $locked = $this->lockActor($user);

            if ($locked === null || ! $locked->canAuthenticate() || ($unlessChosen && $locked->scale_country !== null)) {
                return;
            }

            // An explicit Automatically is kept too, apart from a choice never made.
            $locked->forceFill(['scale_country' => $country ?? ScaleCountryPreference::AUTOMATIC])->save();
            $user->setRawAttributes($locked->getAttributes(), true);
        });
    }
}
