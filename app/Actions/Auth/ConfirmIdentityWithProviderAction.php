<?php

namespace App\Actions\Auth;

use App\Data\Auth\SocialIdentity;
use App\Exceptions\Auth\SocialAuthenticationException;
use App\Models\SocialAccount;
use App\Models\User;

/**
 * Decides whether a provider sign-in, made from a signed-in session, proves
 * that its holder holds the account too: it does when the provider signed
 * in the very identity connected to the account — the same provider and the
 * same subject. Any other account of that provider proves nothing about this
 * one, and the account must still be one that may sign in.
 *
 * Records nothing about the session (RecentConfirmation does, in the
 * controller); refreshes only the provider email the connection shows, as
 * every sign-in through an identity does.
 */
final class ConfirmIdentityWithProviderAction
{
    /** @throws SocialAuthenticationException when the sign-in proves nothing about this account */
    public function execute(User $user, SocialIdentity $identity): void
    {
        if (! $user->canSignIn()) {
            throw SocialAuthenticationException::accountUnavailable($identity->provider);
        }

        $connected = SocialAccount::query()
            ->where('user_id', $user->getKey())
            ->where('provider', $identity->provider->value)
            ->where('provider_user_id', $identity->providerUserId)
            ->first();

        if ($connected === null) {
            throw SocialAuthenticationException::notTheConnectedAccount($identity->provider);
        }

        $connected->recordProviderEmail($identity->email, $identity->emailVerifiedByProvider);
    }
}
