<?php

namespace App\Support\Privacy;

use Illuminate\Http\Request;

/**
 * What a visitor chose about measurement (docs/legal/data-inventory.md,
 * "Cookies"): on until they turn it off on the Cookies page, and whether they
 * have dismissed the notice that says so. Both are plain cookies the page's
 * own script writes — left unencrypted (bootstrap/app.php) — and both are
 * necessary ones: they only remember the choice. With measurement off the
 * browser gets its visitor cookie for the session alone, and its visits to
 * the site's own pages are not recorded; telling people from bots stays on.
 */
final class MeasurementChoice
{
    /** Set once the visitor dismissed the notice on the home page: it is not shown again. */
    public const string NOTICE_COOKIE = 'rg_cookie_notice';

    /** "off" once the visitor turned measurement off on the Cookies page. */
    public const string MEASUREMENT_COOKIE = 'rg_measurement';

    public static function isOff(Request $request): bool
    {
        return $request->cookie(self::MEASUREMENT_COOKIE) === 'off';
    }

    public static function noticeSeen(Request $request): bool
    {
        return $request->cookie(self::NOTICE_COOKIE) !== null;
    }
}
