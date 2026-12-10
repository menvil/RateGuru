<?php

namespace App\Support\Push;

use App\Enums\PushBrowser;
use App\Enums\PushPlatform;

/**
 * The system and browser a subscription was made in, read from the
 * User-Agent the subscribing request carried: enough for the subscribers'
 * split in Growth → Notifications, nothing more. Edge, Opera and Samsung
 * Internet name Chrome too, and every iPhone browser is Safari underneath,
 * so the more particular names are looked for first.
 */
final class PushDevice
{
    /** @return array{platform: PushPlatform, browser: PushBrowser} */
    public static function of(string $userAgent): array
    {
        return ['platform' => self::platform($userAgent), 'browser' => self::browser($userAgent)];
    }

    private static function platform(string $ua): PushPlatform
    {
        return match (true) {
            str_contains($ua, 'Android') => PushPlatform::Android,
            preg_match('/iPhone|iPad|iPod/', $ua) === 1 => PushPlatform::Ios,
            str_contains($ua, 'CrOS') => PushPlatform::ChromeOs,
            str_contains($ua, 'Macintosh') || str_contains($ua, 'Mac OS X') => PushPlatform::Mac,
            str_contains($ua, 'Windows') => PushPlatform::Windows,
            str_contains($ua, 'Linux') || str_contains($ua, 'X11') => PushPlatform::Linux,
            default => PushPlatform::Other,
        };
    }

    private static function browser(string $ua): PushBrowser
    {
        return match (true) {
            str_contains($ua, 'Edg/') || str_contains($ua, 'EdgA/') || str_contains($ua, 'EdgiOS/') => PushBrowser::Edge,
            str_contains($ua, 'OPR/') || str_contains($ua, 'OPiOS/') => PushBrowser::Opera,
            str_contains($ua, 'SamsungBrowser/') => PushBrowser::Samsung,
            str_contains($ua, 'Firefox/') || str_contains($ua, 'FxiOS/') => PushBrowser::Firefox,
            str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS/') => PushBrowser::Chrome,
            str_contains($ua, 'Safari/') => PushBrowser::Safari,
            default => PushBrowser::Other,
        };
    }
}
