<?php

namespace App\Support\Auth;

use Illuminate\Contracts\Session\Session;
use Illuminate\Http\RedirectResponse;

/**
 * Whether the person holding this session proved, a moment ago, that they
 * hold the account too — with its password, or by signing in again with a
 * Google or Facebook account connected to it.
 *
 * A session alone is not that proof: one left open on a shared computer, or
 * stolen, carries the account without its holder. The changes that would
 * let such a session keep the account from its holder — moving it to
 * another mailbox, adding or removing a way to sign in — ask for the proof
 * first, and only accept one made in the last fifteen minutes. A provider
 * is asked to make its own holder prove themselves again where it can
 * (SocialProviderGateway::redirectToConfirm()); a browser still signed in
 * to the holder's Google account is as far as any site's proof can reach.
 *
 * The session key is the one Laravel's password confirmation writes, so a
 * password confirmed on the usual page counts the same as a provider
 * sign-in confirmed through SocialAuthController.
 */
final class RecentConfirmation
{
    public const string SESSION_KEY = 'auth.password_confirmed_at';

    public const int WINDOW_SECONDS = 900;

    public static function record(Session $session, int $now): void
    {
        $session->put(self::SESSION_KEY, $now);
    }

    public static function isFresh(Session $session, int $now): bool
    {
        $confirmedAt = $session->get(self::SESSION_KEY);

        return is_int($confirmedAt)
            && $confirmedAt <= $now
            && $now - $confirmedAt < self::WINDOW_SECONDS;
    }

    /**
     * Sends the person to confirm it is them, and back to $returnTo after:
     * they then make the change again, now with the proof.
     */
    public static function requireFirst(Session $session, string $returnTo): RedirectResponse
    {
        $session->put('url.intended', $returnTo);

        return redirect()->route('password.confirm');
    }
}
