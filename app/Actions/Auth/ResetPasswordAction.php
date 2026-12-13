<?php

namespace App\Actions\Auth;

use App\Enums\EngagementSignal;
use App\Models\Concerns\LocksActorForWrite;
use App\Models\EngagementFact;
use App\Models\User;
use App\Models\WaitingVote;
use App\Support\Auth\SessionGeneration;
use App\Support\Engagement\SiteFacts;
use Carbon\CarbonImmutable;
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
 * address not yet confirmed is confirmed now.
 *
 * An account registered with a password that never confirmed any address
 * may have been registered by someone other than the mailbox's owner,
 * waiting for the owner to arrive — so, as when the owner arrives through a
 * provider that confirms the address, the sign-in identities its registrant
 * could still use go with the old password: every Google or Facebook link
 * that cannot prove it owns this address. Not an account made through a
 * provider, which that provider's identity created, nor one that confirmed
 * an address before and has since moved to another: its links are its
 * holder's own. Nor when the reset is finished in a session signed in to
 * this very account: whoever holds that session and reads the mailbox is
 * one person.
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
        // The address the link was mailed to, alone: the closures below never hold the password beside it.
        $resetEmail = Str::lower(trim((string) $validated['email']));

        // On the broker, not the facade: the facade's call would hold the
        // password in its arguments for the whole reset.
        $status = Password::broker()->reset(
            $validated,
            function (User $user, #[SensitiveParameter] string $password) use ($signedIn, $resetEmail, &$terminalRejected, &$confirmed): void {
                // The broker-provided instance may be stale: anonymization
                // can commit between token validation and this write. Lock
                // the row by immutable primary key and require an account
                // that may sign in — a tombstone or a Persona gets no
                // password, no fresh remember_token and no PasswordReset
                // event, whatever token was presented.
                $written = DB::transaction(function () use ($user, $password, $signedIn, $resetEmail, &$confirmed): ?User {
                    $locked = $this->lockActor($user);

                    if ($locked === null || ! $locked->canSignIn()) {
                        return null;
                    }

                    // The broker found the account by the address the link was
                    // mailed to, before this lock: one whose address moved since
                    // is no longer the account that link proves anything about,
                    // and is refused like any account the link no longer fits.
                    if (Str::lower(trim((string) $locked->email)) !== $resetEmail) {
                        return null;
                    }

                    $confirmed = ! $locked->hasVerifiedEmail();
                    $neverProved = $locked->email_first_verified_at === null && $locked->hasPassword();
                    $resetByHolder = $signedIn !== null && (int) $signedIn->getKey() === (int) $locked->getKey();

                    if ($confirmed && $neverProved && ! $resetByHolder) {
                        $this->revokeUnprovenIdentities->execute($locked, Str::lower(trim((string) $locked->email)));
                        // Nor are the votes its creator left waiting: the confirmation that follows would count them.
                        WaitingVote::query()->where('user_id', $locked->id)->delete();
                        // Nor what its creator's browser gathered for Engagement, nor the time zone that browser named.
                        EngagementFact::query()->where('user_id', $locked->id)->where('signal', '!=', EngagementSignal::LevelReached->value)->delete();
                        $locked->forceFill(['timezone' => null])->save();
                        // The account is the owner's from now on, signed up as far as Engagement counts.
                        app(SiteFacts::class)->accountTakenBack($locked, CarbonImmutable::now());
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
