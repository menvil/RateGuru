<?php

namespace App\Actions\Push;

use App\Models\PushDelivery;
use Carbon\CarbonImmutable;

/**
 * That a device showed a push, as its service worker said
 * (docs/architecture/push.md, "Receipts"): the first time only, so a
 * receipt said twice changes nothing.
 */
final class MarkPushShownAction
{
    public function handle(int $deliveryId): void
    {
        PushDelivery::query()->whereKey($deliveryId)->whereNull('shown_at')->update(['shown_at' => CarbonImmutable::now()]);
    }
}
