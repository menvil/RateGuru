<?php

namespace App\Enums;

/**
 * What Cloudflare said about a form's challenge. Unavailable is kept apart
 * from Rejected because it is no fault of the person sending it.
 */
enum TurnstileOutcome
{
    case Passed;
    case Rejected;
    case Unavailable;
}
