<?php

namespace App\Enums;

/**
 * Who web push reaches (docs/architecture/push.md): nobody, the
 * administrators' own devices only — to try it on the real site before
 * anyone else gets a thing — or everyone who subscribed.
 */
enum PushMode: string
{
    case Off = 'off';
    case Test = 'test';
    case On = 'on';

    public function label(): string
    {
        return match ($this) {
            self::Off => 'Off',
            self::Test => 'Test',
            self::On => 'On',
        };
    }
}
