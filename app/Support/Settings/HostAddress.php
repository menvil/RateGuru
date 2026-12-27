<?php

namespace App\Support\Settings;

/**
 * A host the site's files are served from, as an administrator types it: https
 * and a host, nothing after it. A file is at `{address}/{its path}`, the same
 * path whichever service answers at the host, so the address holds no folder,
 * port or query of one service.
 */
final class HostAddress
{
    /** The longest address `project_settings` holds. */
    private const LONGEST = 255;

    /** The address as it is kept, lower-case and without a slash at its end; null for anything else. */
    public static function normalise(string $typed): ?string
    {
        $address = strtolower(rtrim(trim($typed), '/'));
        $host = str_starts_with($address, 'https://') ? substr($address, strlen('https://')) : '';
        $label = '[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?';

        return strlen($address) <= self::LONGEST && preg_match("/\A({$label}\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]\z/", $host) === 1 ? $address : null;
    }
}
