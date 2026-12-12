<?php

namespace App\Actions\Auth;

use App\Actions\Traffic\ConfirmAccountAttributionAction;
use App\Actions\Votes\CountWaitingVotesAction;
use App\Data\Auth\SocialIdentity;
use App\Exceptions\Auth\SocialAuthenticationException;
use App\Models\Concerns\LocksActorForWrite;
use App\Models\SocialAccount;
use App\Models\User;
use App\Notifications\SocialAccountConnectedNotification;
use App\Support\Engagement\SiteFacts;
use App\Support\Games\Play\GameVisitorResolver;
use App\Support\Votes\CountWaitingVotesOnSignIn;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Attaches a provider identity to an existing account.
 *
 * Every invariant of account linking is enforced here and nowhere else, on
 * the locked account row:
 *
 *  - only an account that may sign in for itself (canSignIn) may gain an
 *    identity — never a tombstone, never a Persona;
 *  - an account whose address nobody has proved — registered with a
 *    password, its email never confirmed — gains none but an identity that
 *    proves that address, whatever identities it carries already
 *    (User::mayConnectSignIns()). Whoever registered it may not be the
 *    mailbox's owner, and a link of theirs would count the account as
 *    confirmed, keep it from the purge of unconfirmed accounts, and outlive
 *    the owner taking it back. An account a provider made connects the
 *    other provider as any confirmed one does;
 *  - one identity per provider per account — an existing Google identity is
 *    never silently replaced by another;
 *  - an identity already owned by someone else is never reassigned;
 *  - an identity whose email is another account's address is never attached
 *    here — that address belongs with the other account.
 *
 * The identity's email need not be the account's own: a person signed in
 * to their account may connect a Google or Facebook account that uses
 * another address of theirs. Proof of ownership is the provider sign-in
 * performed while signed in, not the email.
 *
 * The two unique indexes on social_accounts are the last line of defence
 * against callbacks racing each other; a violation surfaces as the same
 * controlled conflict the checks above would have reported.
 *
 * A newly attached identity sends the account a security email once the
 * surrounding transaction commits, whichever path attached it.
 */
final class LinkSocialAccountAction
{
    use LocksActorForWrite;

    /**
     * @throws SocialAuthenticationException when the link would break one of the invariants above
     */
    public function execute(User $user, SocialIdentity $identity): SocialAccount
    {
        $account = DB::transaction(function () use ($user, $identity): SocialAccount {
            $locked = $this->lockActor($user);

            if ($locked === null || ! $locked->canSignIn()) {
                throw SocialAuthenticationException::accountUnavailable($identity->provider);
            }

            if (! $locked->mayConnectSignIns() && ! self::provesAddressOf($identity, $locked)) {
                throw SocialAuthenticationException::addressUnconfirmed($identity->provider);
            }

            $current = SocialAccount::query()
                ->where('user_id', $locked->id)
                ->where('provider', $identity->provider->value)
                ->first();

            if ($current !== null) {
                if ($current->provider_user_id === $identity->providerUserId) {
                    // Already connected: a repeat is a no-op, not a conflict.
                    $current->recordProviderEmail($identity->email, $identity->emailVerifiedByProvider);

                    return $current;
                }

                throw SocialAuthenticationException::providerAlreadyLinked($identity->provider);
            }

            $ownedElsewhere = SocialAccount::query()
                ->where('provider', $identity->provider->value)
                ->where('provider_user_id', $identity->providerUserId)
                ->exists();

            if ($ownedElsewhere) {
                throw SocialAuthenticationException::identityAlreadyLinked($identity->provider);
            }

            $emailOwnedElsewhere = $identity->email !== null && User::query()
                ->where('email', $identity->email)
                ->whereKeyNot($locked->id)
                ->exists();

            if ($emailOwnedElsewhere) {
                throw SocialAuthenticationException::emailBelongsToAnotherAccount($identity->provider);
            }

            try {
                return SocialAccount::create([
                    'user_id' => $locked->id,
                    'provider' => $identity->provider,
                    'provider_user_id' => $identity->providerUserId,
                    'provider_email' => $identity->email,
                    'provider_email_verified' => $identity->email === null
                        ? null
                        : $identity->emailVerifiedByProvider,
                ]);
            } catch (UniqueConstraintViolationException) {
                // The account row is locked, so its (user_id, provider) slot
                // cannot race; only the identity itself can have been claimed
                // by another account since the check above.
                throw SocialAuthenticationException::identityAlreadyLinked($identity->provider);
            }
        });

        if ($account->wasRecentlyCreated) {
            // Confirmed first: a repeat finds the link already there and would never confirm it.
            $this->confirmNewAccount($user);
            // Recorded before the notice: a notice that cannot be sent leaves the link without its fact otherwise, and
            // a repeat finds the link there and records nothing.
            app(SiteFacts::class)->socialLinked($user, $identity->provider, CarbonImmutable::now());
            $user->notify(new SocialAccountConnectedNotification($identity->provider, $identity->email));
        }

        return $account;
    }

    /** Whether the identity's provider confirms the account's own address — the proof a claim of the account rests on. */
    private static function provesAddressOf(SocialIdentity $identity, User $account): bool
    {
        return $identity->emailVerifiedByProvider
            && $identity->email !== null
            && $identity->email === Str::lower(trim((string) $account->email));
    }

    /**
     * A provider linked confirms a new account, as signing up through it does: its attribution, and the votes
     * that waited for it count now (docs/architecture/guest-votes.md). Reported, never thrown.
     */
    private function confirmNewAccount(User $user): void
    {
        try {
            app(ConfirmAccountAttributionAction::class)->handle((int) $user->id, CarbonImmutable::now());
        } catch (Throwable $exception) {
            report($exception);
        }

        try {
            // Read again: whether it signs in with a provider is asked once per instance, before this link.
            $confirmed = User::query()->find($user->id);

            if ($confirmed instanceof User) {
                // Its own votes, and this browser's when the account is the one signed in here — linking from its
                // settings. A sign-in through the provider links before it signs in: its Login counts the browser's
                // votes then, and tells them.
                $signedIn = auth()->id();
                $browser = $signedIn !== null && (string) $signedIn === (string) $confirmed->getAuthIdentifier()
                    ? app(GameVisitorResolver::class)->browserHash()
                    : null;
                $counted = app(CountWaitingVotesAction::class)->handle($confirmed, $browser);
                app(CountWaitingVotesOnSignIn::class)->tell($confirmed, $counted);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
