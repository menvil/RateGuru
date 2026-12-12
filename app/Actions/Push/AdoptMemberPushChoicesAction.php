<?php

namespace App\Actions\Push;

use App\Models\PushSubscription;
use App\Models\User;

/**
 * A device newly tied to a member takes the member's choices — the kinds
 * they turned off and their rest — from the device of theirs seen last, so
 * one member's choices stay one set across their devices
 * (docs/architecture/push.md, "The Notifications page").
 */
final class AdoptMemberPushChoicesAction
{
    public function handle(PushSubscription $device, User $member): void
    {
        $model = PushSubscription::query()->active()->where('user_id', $member->getKey())->whereKeyNot($device->id)
            ->orderByDesc('last_seen_at')->orderByDesc('id')->first();

        if ($model === null) {
            return;
        }

        PushSubscription::query()->whereKey($device->id)->update([
            'kinds_off' => $model->kinds_off === null || $model->kinds_off === [] ? null : json_encode($model->kinds_off, JSON_THROW_ON_ERROR),
            'paused_until' => $model->paused_until,
        ]);
    }
}
