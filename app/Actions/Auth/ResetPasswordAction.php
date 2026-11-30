<?php

namespace App\Actions\Auth;

use App\Models\Concerns\LocksActorForWrite;
use App\Models\User;
use App\Support\Auth\SessionGeneration;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Sets a new password through the link mailed to the account's address.
 *
 * Following that link proves control of the mailbox, so it also does what
 * any proof of the mailbox does: every existing session ends, and an
 * account whose address was never confirmed has it confirmed now. Such an
 * account may have been registered by someone other than the mailbox's
 * owner, waiting for the owner to arrive — so, as when the owner arrives
 * through a provider that confirms the address, the sign-in identities its
 * creator could still use go with the old password: every Google or Facebook
 * link that cannot prove it owns this address.
 *
 * Except when the reset is finished in a session signed in to this very
 * account — how an account made through a provider sets its first password.
 * Whoever holds that session and reads the mailbox is one person, and the
 * identity they signed in with is theirs.
 */
final class ResetPasswordAction
{
    use LocksActorForWrite;

    public function __construct(
        private readonly RevokeUnprovenSignInIdentitiesAction $revokeUnprovenIdentities,
    ) {}

    /**
     * @param  array{token: string, email: string, password: string}  $validated
     * @param  User|null  $signedIn  the account this session is signed in to: kept as the reset left it when it is the one reset, so the caller can keep this session current
     */
    public function execute(#[SensitiveParameter] array $validated, ?User $signedIn = null): string
    {
        $terminalRejected = false;
        $confirmed = false;

        // On the broker, not the facade: the facade's call would hold the
        // password in its arguments for the whole reset.
        $status = Password::broker()->reset(
            $validated,
            function (User $user, #[SensitiveParameter] string $password) use ($signedIn, &$terminalRejected, &$confirmed): void {
                // The broker-provided instance may be stale: anonymization
                // can commit between token validation and this write. Lock
                // the row by immutable primary key and require an account
                // that may sign in — a tombstone or a Persona gets no
                // password, no fresh remember_token and no PasswordReset
                // event, whatever token was presented.
                $written = DB::transaction(function () use ($user, $password, $signedIn, &$confirmed): ?User {
                    $locked = $this->lockActor($user);

                    if ($locked === null || ! $locked->canSignIn()) {
                        return null;
                    }

                    // On the locked row: the address the link was mailed to is
                    // the one the broker found the account by, and nothing
                    // moves it while the row is held.
                    $confirmed = ! $locked->hasVerifiedEmail();

                    if ($confirmed && ! ($signedIn !== null && (int) $signedIn->getKey() === (int) $locked->getKey())) {
                        $this->revokeUnprovenIdentities->execute($locked, Str::lower(trim((string) $locked->email)));
                    }

                    $locked->forceFill([
                        'password' => app(Hasher::class)->make($password),
                        'remember_token' => Str::random(60),
                        // A reset proves control of the mailbox, not of
                        // whoever is signed in: every existing session ends.
                        'session_generation' => SessionGeneration::next(),
                    ]);

                    if ($confirmed) {
                        $locked->email_verified_at = now();
                    }

                    $locked->save();

                    return $locked;
                });

                if ($written === null) {
                    $terminalRejected = true;

                    return;
                }

                if ($signedIn !== null && (int) $signedIn->getKey() === (int) $written->getKey()) {
                    $signedIn->setRawAttributes($written->getAttributes(), true);
                }

                // The written row, not the broker's instance: $user still holds
                // the pre-reset password hash and remember_token, and a listener
                // that reads either of them off this event would be reading the
                // credentials the reset just replaced.
                event(new PasswordReset($written));

                if ($confirmed) {
                    event(new Verified($written));
                }
            },
        );

        if ($terminalRejected) {
            // The existing generic invalid-user outcome: never reveal that
            // the account was deleted, used to exist or is a Persona.
            throw ValidationException::withMessages([
                'email' => __(Password::INVALID_USER),
            ]);
        }

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'email' => __($status),
            ]);
        }

        return $status;
    }
}
