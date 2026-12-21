<?php

namespace App\Support\Push;

use DateTimeZone;
use SensitiveParameter;

/**
 * A subscription as a browser hands it over — PushSubscription.toJSON():
 * the push service's address and the two keys — and the browser's time
 * zone, checked before anything is stored: the address at a known push
 * service, in its one spelling, the public key a point on P-256, the auth
 * secret 16 bytes. The
 * time zone is any name PHP knows, old ones included — Chrome still says
 * Asia/Calcutta and Europe/Kiev — and the default when it is none.
 */
final class PushSubscriptionInput
{
    /**
     * @param  mixed  $subscription  what the browser sent
     * @return array{endpoint: string, p256dh: string, auth: string, timezone: string}|null null when it is no usable subscription
     */
    public static function read(#[SensitiveParameter] mixed $subscription, mixed $timezone, PushServiceHosts $hosts, string $defaultTimezone): ?array
    {
        if (! is_array($subscription) || ! is_array($subscription['keys'] ?? null)) {
            return null;
        }

        $endpoint = $subscription['endpoint'] ?? null;
        $p256dh = $subscription['keys']['p256dh'] ?? null;
        $auth = $subscription['keys']['auth'] ?? null;

        $endpoint = is_string($endpoint) ? $hosts->canonical($endpoint) : null;

        if ($endpoint === null || ! is_string($p256dh) || ! is_string($auth)) {
            return null;
        }

        $point = Base64Url::decode($p256dh);
        $secret = Base64Url::decode($auth);

        if ($point === null || $secret === null || strlen($secret) !== WebPushEncryption::AUTH_SECRET_BYTES || ! P256::isPublicKey($point)) {
            return null;
        }

        return [
            'endpoint' => $endpoint,
            'p256dh' => Base64Url::encode($point),
            'auth' => Base64Url::encode($secret),
            'timezone' => self::timezone($timezone, $defaultTimezone),
        ];
    }

    public static function timezone(mixed $timezone, string $default): string
    {
        return is_string($timezone) && in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
            ? $timezone
            : $default;
    }
}
