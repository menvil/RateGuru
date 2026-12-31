<?php

namespace App\Enums;

enum ImportProvider: string
{
    case DirectImage = 'direct_image';
    case DirectVideo = 'direct_video';
    case OpenGraph = 'open_graph';
    case Facebook = 'facebook';
    case Instagram = 'instagram';
    case X = 'x';
    case Pinterest = 'pinterest';
    case Unsupported = 'unsupported';

    public static function isValid(string $value): bool
    {
        return self::tryFrom($value) !== null;
    }

    /** @return list<self> */
    public static function socialProviders(): array
    {
        return [
            self::Facebook,
            self::Instagram,
            self::X,
            self::Pinterest,
        ];
    }

    public function isBestEffort(): bool
    {
        return in_array($this, self::socialProviders(), true);
    }
}
