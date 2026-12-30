<?php

namespace App\Enums;

/**
 * Why an upload was not made ready, by what to do about it: another file, a
 * look at the site it was to come from, or a look at this host.
 */
enum MediaFailureCause: string
{
    /** The file breaks the upload rules — too long, too large, erased for good: it would be refused again. */
    case Refused = 'refused';

    /** It was given by a link, and was not brought from there. */
    case Download = 'download';

    /** It is here, and could not be made into what pages show. */
    case Processing = 'processing';
}
