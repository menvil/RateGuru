<?php

namespace App\Enums;

/** Where a push stands in the outbox. */
enum PushDeliveryStatus: string
{
    case Pending = 'pending';
    case Sending = 'sending';
    case Sent = 'sent';
    case Failed = 'failed';
    case Expired = 'expired';
    // The push service said the subscription is no more: the browser unsubscribed, or its user took the permission back.
    case Gone = 'gone';
    // Queued for someone the mode no longer reaches: in Test, anyone but an administrator.
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Queued',
            self::Sending => 'Sending',
            self::Sent => 'Sent',
            self::Failed => 'Failed',
            self::Expired => 'Out of time',
            self::Gone => 'Subscription gone',
            self::Cancelled => 'Cancelled',
        };
    }

    public function isFinal(): bool
    {
        return $this !== self::Pending && $this !== self::Sending;
    }
}
