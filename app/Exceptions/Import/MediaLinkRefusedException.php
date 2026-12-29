<?php

namespace App\Exceptions\Import;

use App\Support\Locale\LocalNumber;
use RuntimeException;

/**
 * A link the upload form will not post from, for a reason its author can
 * act on; the message is already in the author's language.
 */
final class MediaLinkRefusedException extends RuntimeException
{
    public static function tooLong(int $maxSeconds): self
    {
        return new self(__('ui.upload.error_video_too_long', ['seconds' => LocalNumber::format($maxSeconds)]));
    }

    /** yt-dlp could not answer — unavailable, too slow, cut short: to be tried again later. */
    public static function couldNotRead(): self
    {
        return new self(__('import.errors.fetch_failed'));
    }

    /** The site refuses this server for now: its file is to be uploaded from the author's device instead. */
    public static function siteRefusing(): self
    {
        return new self(__('import.errors.site_refusing'));
    }

    /** A carousel with a video among its photos: one of several is not taken. */
    public static function carouselWithVideo(): self
    {
        return new self(__('import.errors.unsupported'));
    }

    /** Nothing on the page to take: no video, no picture. */
    public static function nothingToTake(): self
    {
        return new self(__('import.errors.unsupported'));
    }
}
