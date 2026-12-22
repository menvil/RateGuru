<?php

namespace App\Support\Media;

/**
 * The media address as an administrator types it: https and a host, nothing
 * after it. Files are at `{address}/{path on the public disk}`, the same path
 * whichever service answers at the host, so the address holds no folder, port
 * or query of one service.
 */
final class MediaAddress
{
    /** The longest a host name may be, and what `project_settings.media_url` holds with room to spare. */
    private const LONGEST_HOST = 253;

    /** The address as it is kept, lower-case and without a slash at its end; null for anything else. */
    public static function normalise(string $typed): ?string
    {
        $address = strtolower(rtrim(trim($typed), '/'));
        $host = str_starts_with($address, 'https://') ? substr($address, strlen('https://')) : '';
        $label = '[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?';

        return strlen($host) <= self::LONGEST_HOST && preg_match("/\A({$label}\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]\z/", $host) === 1 ? $address : null;
    }
}
