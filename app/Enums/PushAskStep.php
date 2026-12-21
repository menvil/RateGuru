<?php

namespace App\Enums;

/**
 * What became of one time the site asked (docs/architecture/push.md,
 * "Asking") — to turn notifications on, or to install the site, whose steps
 * are the same: shown, accepted or dismissed, the how-to where the browser
 * has no question of its own, and the browser's own answer.
 */
enum PushAskStep: string
{
    // The window was shown.
    case Shown = 'shown';
    // Notify me, or Install.
    case Accepted = 'accepted';
    // Not now.
    case Dismissed = 'dismissed';
    // Show me how: on an iPhone or iPad outside the Home Screen app, or Safari on a Mac.
    case HowTo = 'how_to';
    // The browser asked and its person allowed notifications, or installed.
    case Allowed = 'allowed';
    // The browser asked and its person blocked notifications, or cancelled the install.
    case Blocked = 'blocked';
    // Notify me, and the browser answered nothing: its question closed or never shown (Chrome's quiet mode, say).
    case NoAnswer = 'no_answer';
}
