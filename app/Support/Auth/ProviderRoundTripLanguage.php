<?php

namespace App\Support\Auth;

use App\Support\Locale\LanguagePrefix;
use Illuminate\Contracts\Session\Session;

/**
 * The language edition a visitor left from for Google or Facebook, and the
 * language they were reading it in, kept in the session for the provider's
 * way back: the callback is a plain address, so it knows neither
 * (docs/architecture/language-editions.md).
 *
 * The way back leads into the edition again, and an account the callback
 * creates takes the language its owner was reading. Nothing else reads it:
 * it is not the visitor's choice of language, SetLocale never consults it,
 * and a visitor who comes back without signing up has saved nothing.
 */
final class ProviderRoundTripLanguage
{
    private const string SESSION_KEY = 'auth.round_trip_language';

    private function __construct(
        private readonly ?string $edition,
        private readonly ?string $reading,
    ) {}

    /** Kept as the visitor leaves for the provider: the edition of the page they leave from, and its language as they read it. */
    public static function remember(Session $session): void
    {
        $session->put(self::SESSION_KEY, [
            'edition' => app(LanguagePrefix::class)->current(),
            'reading' => app()->getLocale(),
        ]);
    }

    /** One-time: what the round trip left with, or nothing for a callback no round trip of this session started. */
    public static function pull(Session $session): self
    {
        $stored = $session->pull(self::SESSION_KEY);
        $stored = is_array($stored) ? $stored : [];

        return new self(
            is_string($stored['edition'] ?? null) ? $stored['edition'] : null,
            is_string($stored['reading'] ?? null) ? $stored['reading'] : null,
        );
    }

    /** The rest of the callback's request is served as the edition it left from, so every way back leads into it. */
    public function resumeEdition(): void
    {
        app(LanguagePrefix::class)->use($this->edition);
    }

    /** The language the visitor was reading as they left: the one an account made on the way back takes. */
    public function reading(): ?string
    {
        return $this->reading;
    }
}
