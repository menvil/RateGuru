<?php

namespace App\Enums;

/** The system a subscribed browser runs on, as its User-Agent says. */
enum PushPlatform: string
{
    case Android = 'android';
    case Ios = 'ios';
    case Mac = 'mac';
    case Windows = 'windows';
    case Linux = 'linux';
    case ChromeOs = 'chromeos';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Android => 'Android',
            self::Ios => 'iPhone and iPad',
            self::Mac => 'Mac',
            self::Windows => 'Windows',
            self::Linux => 'Linux',
            self::ChromeOs => 'ChromeOS',
            self::Other => 'Other',
        };
    }

    public function isPhone(): bool
    {
        return $this === self::Android || $this === self::Ios;
    }
}
