<?php

namespace App\Enums;

/** What became of one time the site asked (docs/architecture/push.md, "Asking"). */
enum PushAskStep: string
{
    // The window was shown.
    case Shown = 'shown';
    // Notify me.
    case Accepted = 'accepted';
    // Not now.
    case Dismissed = 'dismissed';
    // On an iPhone or iPad outside the Home Screen app: Show me how.
    case HowTo = 'how_to';
    // The browser asked and its person allowed.
    case Allowed = 'allowed';
    // The browser asked and its person blocked.
    case Blocked = 'blocked';
    // Notify me, and the browser answered nothing: its question closed, or never shown — Chrome's quiet mode.
    case NoAnswer = 'no_answer';
}
