<?php

namespace App\Enums;

/**
 * What a push is about. A growing set, kept as a string in the database:
 * the test an administrator sends to their own devices, and the kinds the
 * daily push chooses from, in the order of their priority.
 */
enum PushKind: string
{
    case Test = 'test';

    public function label(): string
    {
        return match ($this) {
            self::Test => 'Test',
        };
    }

    /** Sent whatever the mode: an administrator's test of their own devices. */
    public function ignoresMode(): bool
    {
        return match ($this) {
            self::Test => true,
        };
    }

    /** Whether leaving it unopened counts toward the run that stops pushes: a test proves the device gets them, and is no choice of its person's. */
    public function countsWhenUnopened(): bool
    {
        return match ($this) {
            self::Test => false,
        };
    }
}
