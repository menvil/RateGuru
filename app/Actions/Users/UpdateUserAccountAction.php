<?php

namespace App\Actions\Users;

use App\Actions\Auth\SendEmailVerificationNotificationAction;
use App\Actions\Moderation\Concerns\LocksAndAuthorizesModerationPair;
use App\Actions\Moderation\MarkUserTrustedAction;
use App\Enums\UserRole;
use App\Exceptions\Moderation\CannotModerateUserException;
use App\Exceptions\Users\CannotUpdateUserAccountException;
use App\Models\User;
use App\Support\Auth\SessionGeneration;
use App\Support\Database\UniqueColumnViolation;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * An administrator's edit of someone's account: their name, username and
 * email address, their role, whether they are trusted, and a new password,
 * which signs the account out everywhere.
 * Never their lifecycle status — that moves only through the moderation
 * actions, which log it.
 *
 * Both accounts are locked and the administrator re-authorized on the fresh
 * rows (UserPolicy::manage), so a just-demoted administrator, or an account
 * deleted meanwhile, is never written. A new email address has to be
 * confirmed again, as when people change their own. Trust is read on the
 * locked row too: the level moves only across the trusted threshold, and
 * only when asked to, so a level set meanwhile is never put back.
 *
 * Never a Persona, in either direction: a Persona is created and edited only
 * through Content Studio, so this edit neither makes one nor turns one back
 * into a person, and leaves everything of one alone — its synthetic address,
 * a password it must never have, its trust and its profile.
 */
final class UpdateUserAccountAction
{
    use LocksAndAuthorizesModerationPair;

    public function __construct(
        private readonly SendEmailVerificationNotificationAction $sendConfirmation,
    ) {}

    /**
     * @param  array{name: string, username: string, email: string, role: UserRole, trusted: bool|null, password?: string|null}  $changes  `trusted` null leaves trust as it is
     * @param  array{name: string, username: string, email: string, role: string}  $drawnFrom  the account as the editor read it
     */
    public function handle(User $admin, User $target, #[SensitiveParameter] array $changes, array $drawnFrom): void
    {
        if (! $admin->can('manage', $target)) {
            throw CannotUpdateUserAccountException::becauseUserIsNotAllowed();
        }

        try {
            $emailChanged = $this->write($admin, $target, $changes, $drawnFrom);
        } catch (QueryException $exception) {
            // The editor checked both before the save, but only a write can
            // claim them: one that lost the race to another account is a
            // field error, not a failure.
            $taken = UniqueColumnViolation::among($exception, 'users', ['username', 'email']);

            throw $taken !== null ? CannotUpdateUserAccountException::becauseValueIsTaken($taken) : $exception;
        }

        // After the commit: the link is for the address now on the account.
        if ($emailChanged) {
            $this->sendConfirmation->attempt($target);
        }
    }

    /**
     * @param  array{name: string, username: string, email: string, role: UserRole, trusted: bool|null, password?: string|null}  $changes
     * @param  array{name: string, username: string, email: string, role: string}  $drawnFrom
     * @return bool whether the address changed
     */
    private function write(User $admin, User $target, #[SensitiveParameter] array $changes, array $drawnFrom): bool
    {
        return DB::transaction(function () use ($admin, $target, $changes, $drawnFrom): bool {
            try {
                [, $locked] = $this->lockAndAuthorizePair($admin, $target, 'manage');
            } catch (CannotModerateUserException) {
                throw CannotUpdateUserAccountException::becauseUserIsNotAllowed();
            }

            // On the locked row, not the caller's: the role that counts is the
            // one the account has now, whatever the page was drawn from.
            if ($locked->isPersona() || $changes['role'] === UserRole::Persona) {
                throw CannotUpdateUserAccountException::becauseAccountIsPersona();
            }

            // The editor sends every field it shows, so it may only save over
            // the account it read: a name, address or role changed meanwhile
            // — by the person themselves or another administrator — is never
            // silently put back.
            if (! self::isAsDrawn($locked, $drawnFrom)) {
                throw CannotUpdateUserAccountException::becauseAccountChangedMeanwhile();
            }

            $locked->forceFill([
                'name' => $changes['name'],
                'username' => $changes['username'],
                'email' => $changes['email'],
                'role' => $changes['role'],
                'trust_level' => self::trustLevel((int) $locked->trust_level, $changes['trusted']),
            ]);

            $emailChanged = $locked->isDirty('email');

            if ($emailChanged) {
                $locked->email_verified_at = null;
            }

            // A new password is how an administrator puts a stolen account
            // back in its owner's hands, so like a reset it ends everything
            // the old one opened: every session and "remember me".
            if (filled($changes['password'] ?? null)) {
                $locked->forceFill([
                    'password' => app(Hasher::class)->make((string) $changes['password']),
                    'remember_token' => Str::random(60),
                    'session_generation' => SessionGeneration::next(),
                ]);
            }

            $locked->save();

            $target->setRawAttributes($locked->getAttributes(), true);

            return $emailChanged;
        });
    }

    /**
     * The level a trust choice leaves: the one the account has when nothing
     * is asked, or when it already reads as asked; the trusted level, or
     * none, otherwise.
     */
    private static function trustLevel(int $current, ?bool $trusted): int
    {
        return match (true) {
            $trusted === null, ($current >= MarkUserTrustedAction::TRUSTED_LEVEL) === $trusted => $current,
            $trusted => MarkUserTrustedAction::TRUSTED_LEVEL,
            default => 0,
        };
    }

    /** @param  array{name: string, username: string, email: string, role: string}  $drawnFrom */
    private static function isAsDrawn(User $locked, array $drawnFrom): bool
    {
        return (string) $locked->name === $drawnFrom['name']
            && (string) $locked->username === $drawnFrom['username']
            && (string) $locked->email === $drawnFrom['email']
            && $locked->role->value === $drawnFrom['role'];
    }
}
