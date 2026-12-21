<?php

namespace App\Support\Push;

use App\Models\AppHandover;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;

/**
 * A hand-over code (docs/architecture/push.md, "Installing the app"): 128
 * random bits, base64url — 22 characters — kept only as their hash in the
 * database, and in the session of the browser it was made for while it is
 * fresh, so every page that browser draws names the manifest with the latest,
 * and a change of its cookie choices finds every one it asked for.
 */
final class AppHandoverCode
{
    private const string SESSION_KEY = 'app.handover';

    public static function remember(Session $session, string $code, CarbonImmutable $now): void
    {
        $session->put(self::SESSION_KEY, [...self::entries($session, $now), ['code' => $code, 'until' => $now->addMinutes(AppHandover::MINUTES)->getTimestamp()]]);
    }

    public static function forget(Session $session): void
    {
        $session->forget(self::SESSION_KEY);
    }

    /** The browser's latest fresh code, for its pages' manifest link; none once they all ran out. */
    public static function current(Session $session, CarbonImmutable $now): ?string
    {
        $fresh = self::fresh($session, $now);

        return $fresh === [] ? null : $fresh[array_key_last($fresh)];
    }

    /**
     * Every code this session asked for that is still fresh, the latest last.
     *
     * @return list<string>
     */
    public static function fresh(Session $session, CarbonImmutable $now): array
    {
        return array_map(fn (array $entry): string => $entry['code'], self::entries($session, $now));
    }

    /**
     * The kind of Apple device a browser runs on, as far as its address
     * tells: a phone, or a tablet — an iPad in Safari says it is a Mac, and
     * its Home Screen app may say either. Null for anything else, which
     * neither gets a code nor takes one.
     */
    public static function deviceFamily(?string $userAgent): ?string
    {
        $agent = (string) $userAgent;

        return match (true) {
            preg_match('/\b(iPhone|iPod)\b/', $agent) === 1 => 'phone',
            preg_match('/\biPad\b/', $agent) === 1, str_contains($agent, 'Macintosh') && ! preg_match('/Windows|Android|Linux/', $agent) => 'tablet',
            default => null,
        };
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

    /** @return list<array{code: string, until: int}> */
    private static function entries(Session $session, CarbonImmutable $now): array
    {
        $kept = $session->get(self::SESSION_KEY);
        $entries = [];

        foreach (is_array($kept) ? $kept : [] as $entry) {
            if (is_array($entry) && is_string($entry['code'] ?? null) && is_int($entry['until'] ?? null) && $entry['until'] > $now->getTimestamp() && self::looksValid($entry['code'])) {
                $entries[] = ['code' => $entry['code'], 'until' => $entry['until']];
            }
        }

        // A code out of time leaves the session at the first look after it ran out: every page looks.
        if ($kept !== null && $entries !== $kept) {
            $entries === [] ? $session->forget(self::SESSION_KEY) : $session->put(self::SESSION_KEY, $entries);
        }

        return $entries;
    }
}
