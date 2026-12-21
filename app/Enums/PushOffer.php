<?php

namespace App\Enums;

/** What the site offered at a good moment (docs/architecture/push.md, "Asking" and "Installing the app"). */
enum PushOffer: string
{
    // To turn notifications on.
    case Push = 'push';
    // To install the site as an app.
    case Install = 'install';
}
