<?php

namespace App\Enums;

/** The browser a subscription was made in, as its User-Agent says. */
enum PushBrowser: string
{
    case Chrome = 'chrome';
    case Edge = 'edge';
    case Firefox = 'firefox';
    case Safari = 'safari';
    case Samsung = 'samsung';
    case Opera = 'opera';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Chrome => 'Chrome',
            self::Edge => 'Edge',
            self::Firefox => 'Firefox',
            self::Safari => 'Safari',
            self::Samsung => 'Samsung Internet',
            self::Opera => 'Opera',
            self::Other => 'Other',
        };
    }
}
