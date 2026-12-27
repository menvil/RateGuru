<?php

namespace App\Support\LiveUpdates;

/** Why the live-updates service did not say how it is (LiveUpdatesReading). */
enum LiveUpdatesTrouble: string
{
    /** Nobody listens at its address: it is not installed, or it is down. */
    case Refused = 'refused';

    /** It did not answer in time. */
    case Timeout = 'timeout';

    /** It does not know this site or its signature: installed before the site's APP_KEY changed. Prepare Host mends it. */
    case Keys = 'keys';

    /** It answered something else, or something else answered. */
    case Unexpected = 'unexpected';
}
