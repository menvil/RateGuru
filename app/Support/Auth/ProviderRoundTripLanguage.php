<?php

namespace App\Support\Auth;

use App\Support\Locale\LanguagePrefix;
use App\Support\Locale\LocaleManager;
use App\Support\Locale\SavedLanguageChoice;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;

/**
 * The language edition a visitor left from for Google or Facebook, and the
 * language they were reading it in, kept in the session for the provider's
 * way back: the callback is a plain address, so it knows neither
 * (docs/architecture/language-editions.md).
 *
 * Kept by the round trip it belongs to — the OAuth `state` Socialite keeps in
 * the session as it sends the person on, and the provider hands back — so a
 * callback takes its own trip's and no other's: an older round trip coming
 * back late, or cancelled, leaves a newer one's as it was. A session keeps a
 * few, each for an hour. Google's own sign-in button makes no round trip: its
 * request comes from the edition's page itself.
 *
 * The way back leads into the edition again; its messages, for a visitor who
 * never chose a language, are in the one they were reading, and so is an
 * account the callback creates. Neither is the visitor's choice of language:
 * nothing here is saved as one, and SetLocale never consults it.
 */
final class ProviderRoundTripLanguage
{
    private const string SESSION_KEY = 'auth.round_trips';

    /** The OAuth state Socialite keeps in the session for the round trip it starts. */
    private const string STATE_KEY = 'state';

    /** How many round trips of a session are kept: the newest. */
    private const int KEPT = 5;

    /** How long a round trip's language is kept for its way back. */
    private const int SECONDS = 3600;

    private function __construct(
        private readonly ?string $edition,
        private readonly ?string $reading,
    ) {}

    /**
     * Kept as the visitor leaves for the provider, once the redirect is built
     * and its state is in the session: the edition of the page they leave
     * from, and its language as they read it. A round trip with no state has
     * nothing to be told by, and keeps nothing.
     */
    public static function remember(Session $session): void
    {
        $state = $session->get(self::STATE_KEY);

        if (! is_string($state) || $state === '') {
            return;
        }

        $trips = self::kept($session);
        unset($trips[$state]);
        $trips[$state] = [
            'edition' => app(LanguagePrefix::class)->current(),
            'reading' => app()->getLocale(),
            'at' => now()->getTimestamp(),
        ];

        $session->put(self::SESSION_KEY, array_slice($trips, -self::KEPT, preserve_keys: true));
    }

    /** One-time: what the round trip the callback's state names left with, or nothing for one this session did not start. */
    public static function pull(Session $session, ?string $state): self
    {
        $trips = self::kept($session);
        $trip = $state !== null && is_array($trips[$state] ?? null) ? $trips[$state] : [];

        if ($state !== null) {
            unset($trips[$state]);
        }

        $trips === [] ? $session->forget(self::SESSION_KEY) : $session->put(self::SESSION_KEY, $trips);

        return new self(
            is_string($trip['edition'] ?? null) ? $trip['edition'] : null,
            is_string($trip['reading'] ?? null) ? $trip['reading'] : null,
        );
    }

    /**
     * The rest of the callback's request is served as the round trip left: in
     * its edition, so every way back leads into it, and — for a visitor who
     * never chose a language — in the one they were reading, so every message
     * it tells them is. Only for this request: nothing is saved.
     */
    public function resume(Request $request): void
    {
        app(LanguagePrefix::class)->use($this->edition);

        if ($this->reading !== null && SavedLanguageChoice::of($request) === null && app(LocaleManager::class)->isEnabled($this->reading)) {
            app()->setLocale($this->reading);
        }
    }

    /** The language the visitor was reading as they left: the one an account made on the way back takes. */
    public function reading(): ?string
    {
        return $this->reading;
    }

    /** @return array<array-key, array{edition: ?string, reading: ?string, at: int}> the round trips kept, none past its hour */
    private static function kept(Session $session): array
    {
        $trips = $session->get(self::SESSION_KEY);
        $since = now()->getTimestamp() - self::SECONDS;
        $kept = [];

        foreach (is_array($trips) ? $trips : [] as $state => $trip) {
            if (is_array($trip) && is_int($trip['at'] ?? null) && $trip['at'] > $since) {
                $kept[$state] = [
                    'edition' => is_string($trip['edition'] ?? null) ? $trip['edition'] : null,
                    'reading' => is_string($trip['reading'] ?? null) ? $trip['reading'] : null,
                    'at' => $trip['at'],
                ];
            }
        }

        return $kept;
    }
}
