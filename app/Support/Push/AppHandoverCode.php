<?php

namespace App\Support\Push;

use App\Models\AppHandover;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;

/**
 * A hand-over code (docs/architecture/push.md, "Installing the app"): 128
 * random bits, base64url — 22 characters — kept only as their hash in the
 * database, and in the session of the browser it was made for while it is
 * fresh, so every page that browser draws names the manifest with it.
 */
final class AppHandoverCode
{
    private const string SESSION_KEY = 'app.handover';

    public static function remember(Session $session, string $code, CarbonImmutable $now): void
    {
        $session->put(self::SESSION_KEY, ['code' => $code, 'until' => $now->addMinutes(AppHandover::MINUTES)->getTimestamp()]);
    }

    /** The browser's own fresh code, for its pages' manifest link; none once it ran out. */
    public static function current(Session $session, CarbonImmutable $now): ?string
    {
        $kept = $session->get(self::SESSION_KEY);

        return is_array($kept) && is_string($kept['code'] ?? null) && is_int($kept['until'] ?? null) && $kept['until'] > $now->getTimestamp() && self::looksValid($kept['code'])
            ? $kept['code']
            : null;
    }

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
