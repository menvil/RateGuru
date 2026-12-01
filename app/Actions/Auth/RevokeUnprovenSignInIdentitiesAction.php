<?php

namespace App\Actions\Auth;

use App\Data\Auth\SocialIdentity;
use App\Models\User;

/**
 * Removes every sign-in identity on an account that cannot prove it owns the
 * address someone has just proved they own.
 *
 * Called inside the caller's transaction, on the account row the caller has
 * locked, at the moment the owner of the account's mailbox takes the account
 * over from whoever created it: by signing in with a provider that confirms
 * the address (ClaimAccountWithVerifiedEmailAction), or by following the
 * password-reset link mailed to it (ResetPasswordAction).
 *
 * A link survives only on evidence: its own provider confirmed the SAME
 * address. One the provider did not confirm, one pointing at a different
 * mailbox, one with no address at all, and one written before that proof was
 * recorded are all revoked — the last because an absent record is not a record
 * of consent. The cost is one re-link for a person whose link was genuinely
 * theirs; the cost of the other choice is a stranger keeping access to an
 * account its owner has just confirmed.
 *
 * When the owner arrives through a provider, its identities need saying
 * separately:
 *
 *  - the same subject is the arriving identity itself, arriving again. Left
 *    alone: linking it refreshes its recorded proof.
 *  - a different subject that CANNOT prove the address is revoked, which is
 *    what makes the claim possible at all — otherwise linking refuses and the
 *    unproven link outlives the owner's attempt to take the account back.
 *  - a different subject that CAN prove it is left in place, and the link then
 *    refuses. Two providers' confirmations of one address pointing at two
 *    subjects is a contradiction between authorities, not something to resolve
 *    by preferring whoever happened to sign in second.
 */
final class RevokeUnprovenSignInIdentitiesAction
{
    /**
     * @param  User  $locked  the account, locked by the caller's transaction
     * @param  string  $provedEmail  the address just proved, normalized
     * @param  SocialIdentity|null  $arriving  the identity the owner proved it with, when they came through a provider
     */
    public function execute(User $locked, string $provedEmail, ?SocialIdentity $arriving = null): void
    {
        foreach ($locked->socialAccounts()->get() as $identity) {
            $isArriving = $arriving !== null
                && $identity->provider === $arriving->provider
                && $identity->provider_user_id === $arriving->providerUserId;

            if ($isArriving || $identity->provesOwnershipOf($provedEmail)) {
                continue;
            }

            $identity->delete();
        }
    }
}
