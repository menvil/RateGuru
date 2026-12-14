<?php

namespace App\Actions\Push;

use App\Models\AppOpen;
use App\Models\PushSubscription;
use App\Support\Privacy\MeasurementSwitchNote;

/**
 * Drops a browser from the subscriptions made in it — when it stops letting
 * the site measure, or its account is deleted — so no subscription leads
 * back to what the browser did. The subscriptions keep their pushes; the
 * browser comes back only with its next "seen", while it lets the site
 * measure again. The installed app's opens in it are forgotten too.
 */
final class ForgetPushBrowserAction
{
    public function handle(?string $visitorHash): void
    {
        if ($visitorHash === null || $visitorHash === '') {
            return;
        }

        PushSubscription::query()->where('visitor_hash', $visitorHash)->update(['visitor_hash' => null]);
        AppOpen::query()->where('owner_key', 'b:'.$visitorHash)->delete();
    }

    /**
     * For a request that wrote the browser down with the cookies it was sent
     * with: forgets it again if its measurement switch was turned off since
     * (MeasurementSwitchNote) — looked at under the switch's lock, so a turn
     * back on in between keeps what was written after it.
     *
     * @return bool whether it was forgotten
     */
    public function ifTurnedOff(string $visitorHash): bool
    {
        // Not turned off as this looks: the browser was written down first, so a switch noted after this forgets it itself.
        if (! MeasurementSwitchNote::turnedOff($visitorHash)) {
            return false;
        }

        return MeasurementSwitchNote::holding($visitorHash, function () use ($visitorHash): bool {
            if (! MeasurementSwitchNote::turnedOff($visitorHash)) {
                return false;
            }

            $this->handle($visitorHash);

            return true;
        });
    }
}
