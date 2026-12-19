<?php

namespace App\Services\Media;

use GdImage;
use Throwable;

/**
 * Whether this PHP's GD can write AVIF. The function exists only in a GD
 * built with libavif, and gd_info() says whether that build can use it —
 * but a libavif built without an AV1 encoder passes both and then fails
 * every encode, so a 1x1 picture is encoded once per process as well. Where
 * any of it fails no AVIF copy is made and pages offer WebP alone. Asked of
 * the running PHP, never configured: a host whose PHP gains AVIF makes the
 * copies from its next process on.
 *
 * Constructed with an answer, it gives that one instead — how a test turns
 * AVIF off, or on for a processor that encodes nothing.
 */
final class AvifEncoding
{
    /** What this process's encode of a 1x1 picture showed; null until asked. */
    private static ?bool $encodes = null;

    public function __construct(private readonly ?bool $available = null) {}

    public function available(): bool
    {
        if ($this->available !== null) {
            return $this->available;
        }

        if (! function_exists('imageavif') || ! (bool) (gd_info()['AVIF Support'] ?? false)) {
            return false;
        }

        return self::$encodes ??= self::encodes(static fn (GdImage $image): bool => imageavif($image, null, 52, 6));
    }

    /**
     * Whether $encode writes a 1x1 picture: not when it returns false, warns
     * — GD reports a libavif failure as a warning — throws, or writes nothing.
     *
     * @param  callable(GdImage): bool  $encode  writes the picture to the output
     */
    public static function encodes(callable $encode): bool
    {
        $image = imagecreatetruecolor(1, 1);

        if (! $image instanceof GdImage) {
            return false;
        }

        $warned = false;
        set_error_handler(static function () use (&$warned): bool {
            $warned = true;

            return true;
        });
        ob_start();

        try {
            $written = $encode($image) === true;
        } catch (Throwable) {
            $written = false;
        } finally {
            $bytes = (string) ob_get_clean();
            restore_error_handler();
        }

        return $written && ! $warned && $bytes !== '';
    }
}
