<?php

namespace App\Support\Auth;

use App\Enums\SocialProvider;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;

/**
 * Google's own sign-in button in place of the site's "Continue with Google",
 * so a person signs in on the page they are on — Google's window over it,
 * never a trip to Google's site and back — and, where a step asks for it,
 * Google's sign-in card offered by itself. Only while Project settings has it
 * on (google_one_tap) and Google can be used at all
 * (SocialProviderAvailability): otherwise the plain link stays, and it is
 * also what is left whenever Google's script cannot load.
 *
 * The page gives Google a nonce this session keeps, and the ID token that
 * comes back must carry it (GoogleIdTokenVerifier): a token minted for
 * another browser or page is refused. One nonce a session, until a token
 * that carries it signs someone in; a refused token leaves it, so the page
 * can try again.
 */
final class GoogleSignInButton
{
    public const string FLAG = 'google_one_tap';

    private const string NONCE_KEY = 'auth.google_sign_in_nonce';

    public function __construct(
        private readonly ProjectSettingsManager $settings,
        private readonly SocialProviderAvailability $availability,
    ) {}

    public function enabled(): bool
    {
        return $this->settings->featureEnabled(self::FLAG) && $this->availability->isAvailable(SocialProvider::Google);
    }

    public function clientId(): string
    {
        return (string) config('services.google.client_id');
    }

    /** Where Google's sign-in script is loaded from. */
    public function scriptUrl(): string
    {
        return (string) config('services.google.sign_in_script');
    }

    /** The nonce the page hands Google: this session's, made the first time it is asked for. */
    public function nonce(Session $session): string
    {
        $nonce = $session->get(self::NONCE_KEY);

        if (! is_string($nonce) || strlen($nonce) !== 40) {
            $nonce = Str::random(40);
            $session->put(self::NONCE_KEY, $nonce);
        }

        return $nonce;
    }

    /** The nonce a token must carry: the one this session gave its pages; empty when it gave none. */
    public function heldNonce(Session $session): string
    {
        $nonce = $session->get(self::NONCE_KEY);

        return is_string($nonce) ? $nonce : '';
    }

    /** A token that carried the nonce signed someone in: the nonce goes, so the same token never signs in twice. */
    public function spendNonce(Session $session): void
    {
        $session->forget(self::NONCE_KEY);
    }
}
