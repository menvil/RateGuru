<?php

namespace App\Support\Privacy;

use Illuminate\Http\Request;

/**
 * What a visitor chose about measurement (docs/legal/data-inventory.md,
 * "Cookies"): on until they turn it off on the Cookies page, and whether they
 * have dismissed the notice that says so. Both are necessary cookies: they
 * only remember the choice. The notice's is written by the page's own script
 * and left unencrypted (bootstrap/app.php); the switch's is written by
 * MeasurementChoiceController. With measurement off the browser keeps its
 * visitor cookie for the session alone, and its visits to the site's own
 * pages are not recorded; telling people from bots stays on.
 */
final class MeasurementChoice
{
    /** Set once the visitor dismissed the notice on the home page: it is not shown again. */
    public const string NOTICE_COOKIE = 'rg_cookie_notice';

    /** "off" once the visitor turned measurement off on the Cookies page. */
    public const string MEASUREMENT_COOKIE = 'rg_measurement';

    /** How long either choice is remembered: a year. */
    public const int LIFETIME_MINUTES = 525_600;

    public static function isOff(Request $request): bool
    {
        return $request->cookie(self::MEASUREMENT_COOKIE) === 'off';
    }

    public static function noticeSeen(Request $request): bool
    {
        return $request->cookie(self::NOTICE_COOKIE) !== null;
    }
}
