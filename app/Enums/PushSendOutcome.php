<?php

namespace App\Enums;

/** What a push service made of one push. */
enum PushSendOutcome: string
{
    // Accepted for delivery: 201, or any other 2xx.
    case Accepted = 'accepted';
    // 404 or 410: the subscription is no more.
    case Gone = 'gone';
    // 429, a 5xx, a timeout or a broken connection: worth another try while the push is in time.
    case TryAgain = 'try_again';
    // Any other answer — a 400, 401, 403 or 413 — refused for good.
    case Refused = 'refused';
    // The address is not one we send to: not a known push service, or not a public host.
    case BlockedUrl = 'blocked_url';
}
