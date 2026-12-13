<?php

namespace App\Actions\Push;

use App\Models\AppHandover;
use App\Support\Push\AppHandoverCode;
use Carbon\CarbonImmutable;

/**
 * Takes a hand-over code once (docs/architecture/push.md, "Installing the
 * app"): what it carries, while it is fresh and unused; nothing otherwise. A
 * second start of the app with the same code gets nothing.
 */
final class RedeemAppHandoverAction
{
    /** @return array{visitor: string|null, measurement: string|null, notice: string|null, locale: string|null}|null */
    public function handle(string $code, ?string $device, CarbonImmutable $now): ?array
    {
        if (! AppHandoverCode::looksValid($code) || $device === null) {
            return null;
        }

        // Taken only on the kind of device it was made on: a code passed on to another phone kind, or a computer, plants nothing.
        $handover = AppHandover::query()->where('code_hash', AppHandoverCode::hash($code))->where('device', $device)->first();

        if ($handover === null) {
            return null;
        }

        // Only the first start takes it: an update that finds it already used, or out of time, changes nothing.
        $taken = AppHandover::query()->whereKey($handover->id)->whereNull('used_at')->where('expires_at', '>', $now)->update(['used_at' => $now]);

        return $taken === 1 ? $handover->payload : null;
    }
}
