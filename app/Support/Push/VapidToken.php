<?php

namespace App\Support\Push;

use Carbon\CarbonInterface;
use Firebase\JWT\JWT;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * What tells a push service the message comes from this site (RFC 8292,
 * Voluntary Application Server Identification): a JWT signed with the
 * site's private key — ES256 on P-256 — naming the push service's origin,
 * when the token stops being good, and whom to contact; sent with the
 * site's public key in the Authorization header. A browser subscribed with
 * that public key, so a push service takes messages for it only so signed.
 *
 * The signature comes out in the JOSE form, R‖S of 32 bytes each, which is
 * what firebase/php-jwt makes of openssl's DER.
 */
final class VapidToken
{
    /** RFC 8292 §2: a token may be good for 24 hours at most; ours are good for 12. */
    public const int HOURS = 12;

    /**
     * The Authorization header's value for one push service.
     *
     * @param  string  $endpoint  any subscription's address on that service; only its origin is signed
     * @param  string  $subject  a mailto: or https: address the service may write to
     * @param  string  $privatePem  the site's VAPID private key
     * @param  string  $publicRaw  the site's VAPID public key, as its raw point
     */
    public static function header(#[SensitiveParameter] string $endpoint, string $subject, #[SensitiveParameter] string $privatePem, string $publicRaw, CarbonInterface $now): string
    {
        return 'vapid t='.self::token($endpoint, $subject, $privatePem, $now).', k='.Base64Url::encode($publicRaw);
    }

    public static function token(#[SensitiveParameter] string $endpoint, string $subject, #[SensitiveParameter] string $privatePem, CarbonInterface $now): string
    {
        if (! str_starts_with($subject, 'mailto:') && ! str_starts_with($subject, 'https://')) {
            throw new InvalidArgumentException('A VAPID subject is a mailto: or https: address.');
        }

        return JWT::encode([
            'aud' => self::origin($endpoint),
            'exp' => $now->getTimestamp() + self::HOURS * 3600,
            'sub' => $subject,
        ], P256::privateKey($privatePem), 'ES256');
    }

    /** The scheme and host a token is signed for: the push service's origin. */
    public static function origin(#[SensitiveParameter] string $endpoint): string
    {
        $parts = parse_url($endpoint);

        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || ! is_string($parts['host'] ?? null) || $parts['host'] === '') {
            throw new InvalidArgumentException('A push endpoint is an https address.');
        }

        return 'https://'.strtolower($parts['host']).(isset($parts['port']) && $parts['port'] !== 443 ? ':'.$parts['port'] : '');
    }
}
