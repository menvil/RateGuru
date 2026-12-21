<?php

namespace App\Support\Push;

/**
 * The URL-safe Base64 of RFC 4648 §5 without padding, as browsers hand over
 * a subscription's keys and as VAPID wants the server's public key. Decoding
 * is strict: a character outside the alphabet is no key at all.
 */
final class Base64Url
{
    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** The bytes, or null when the text is not URL-safe Base64. */
    public static function decode(string $text): ?string
    {
        $text = rtrim($text, '=');

        if ($text === '' || preg_match('/\A[A-Za-z0-9_-]+\z/', $text) !== 1 || strlen($text) % 4 === 1) {
            return null;
        }

        $bytes = base64_decode(strtr($text, '-_', '+/'), true);

        return $bytes === false ? null : $bytes;
    }
}
