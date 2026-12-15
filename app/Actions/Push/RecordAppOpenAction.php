<?php

namespace App\Actions\Push;

use App\Enums\InstallPlatform;
use App\Enums\UserStatus;
use App\Models\AppOpen;
use App\Models\User;
use App\Support\Privacy\MeasurementSwitchNote;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The installed app opened today (docs/architecture/push.md, "Installing the
 * app"): one row a person a day on each kind of device, the account's or
 * else the browser's — nothing for a browser that doesn't let the site
 * measure, the account's included — nor for one whose report left before it
 * turned measurement off — nor for an account being deleted.
 */
final class RecordAppOpenAction
{
    /** @return bool whether the site has today's open now */
    public function handle(?int $userId, ?string $browserHash, InstallPlatform $platform, CarbonImmutable $now): bool
    {
        if ($userId === null) {
            if ($browserHash === null) {
                return false;
            }

            $this->record('b:'.$browserHash, $platform, $now);

            // Told with the cookies from before the browser turned measurement off: forgotten again, as the switch did.
            if (app(ForgetPushBrowserAction::class)->ifTurnedOff($browserHash)) {
                return false;
            }

            // A switch turned off and on again meanwhile forgot it: the page tells it again.
            return AppOpen::query()->where('owner_key', 'b:'.$browserHash)->where('day', $now->toDateString())->where('platform', $platform->value)->exists();
        }

        if ($browserHash === null) {
            return $this->recordForAccount($userId, $platform, $now);
        }

        // Told with the cookies from before the browser turned measurement off: the switch leaves the account's
        // opens alone, so the account's is written only under the switch's lock, after a look at its note. An open
        // written before the switch took the lock was told while the browser measured.
        return MeasurementSwitchNote::holding($browserHash, fn (): bool => ! MeasurementSwitchNote::turnedOff($browserHash)
            && $this->recordForAccount($userId, $platform, $now));
    }

    private function recordForAccount(int $userId, InstallPlatform $platform, CarbonImmutable $now): bool
    {
        // The account's lock, which deleting it holds while its opens go: an open told meanwhile finds it gone.
        return DB::transaction(function () use ($userId, $platform, $now): bool {
            $account = User::query()->whereKey($userId)->lockForUpdate()->first();

            return $account !== null && $account->status !== UserStatus::Deleted && $account->anonymized_at === null
                && $this->record('u:'.$userId, $platform, $now);
        });
    }

    private function record(string $owner, InstallPlatform $platform, CarbonImmutable $now): bool
    {
        // Told again the same day, it is already there.
        AppOpen::query()->insertOrIgnore([
            'day' => $now->toDateString(),
            'owner_key' => $owner,
            'platform' => $platform->value,
            'created_at' => $now,
        ]);

        return true;
    }
}
