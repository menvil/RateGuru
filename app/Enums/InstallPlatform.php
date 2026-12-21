<?php

namespace App\Enums;

/** The devices the site offers to be installed on (docs/architecture/push.md, "Installing the app"). */
enum InstallPlatform: string
{
    case Android = 'android';
    case Iphone = 'ios';
    case Computer = 'desktop';

    public function label(): string
    {
        return match ($this) {
            self::Android => 'Android',
            self::Iphone => 'iPhone and iPad',
            self::Computer => 'Computers',
        };
    }

    public function help(): string
    {
        return match ($this) {
            self::Android => 'Chrome, Edge and Samsung Internet offer their own Install.',
            self::Iphone => 'Safari shows how to add the site to the Home Screen — the only way an iPhone gets notifications.',
            self::Computer => 'Chrome and Edge offer their own Install; Safari on a Mac shows how to add the site to the Dock.',
        };
    }
}
