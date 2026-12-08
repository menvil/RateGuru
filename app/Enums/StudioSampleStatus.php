<?php

namespace App\Enums;

/**
 * Whether a writing sample is in the library: Pending while its import waits
 * for the administrator's review — never picked, counted or shown in the
 * library — and Kept once the import is saved with it ticked. A sample not
 * kept is deleted, never left behind.
 */
enum StudioSampleStatus: string
{
    case Pending = 'pending';
    case Kept = 'kept';
}
