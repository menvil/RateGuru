<?php

namespace App\Support\Push;

/**
 * A hand-over code (docs/architecture/push.md, "Installing the app"): 128
 * random bits, base64url — 22 characters — kept only as their hash.
 */
final class AppHandoverCode
{
    public static function make(): string
    {
        return Base64Url::encode(random_bytes(16));
    }

    public static function looksValid(string $code): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]{22}\z/', $code) === 1;
    }

    public static function hash(string $code): string
    {
        return hash('sha256', $code);
    }
}
