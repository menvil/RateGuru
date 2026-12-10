<?php

namespace App\Enums;

/** Why a subscription is no longer sent to. */
enum PushGoneReason: string
{
    // The push service answered that it no longer exists: the browser dropped it, or its person took the permission back.
    case Service = 'service';
    // Its person turned notifications off on that device.
    case Unsubscribed = 'unsubscribed';
    // A newer subscription of the same account took its place past the account's limit.
    case Replaced = 'replaced';

    public function label(): string
    {
        return match ($this) {
            self::Service => 'Ended by the push service',
            self::Unsubscribed => 'Turned off on the device',
            self::Replaced => 'Replaced by a newer one',
        };
    }
}
