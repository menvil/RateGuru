<?php

namespace App\Actions\Profile;

use App\Actions\Auth\SendEmailVerificationNotificationAction;
use App\Exceptions\Profile\CannotUpdateProfileException;
use App\Exceptions\Profile\ProfileEmailChangedMeanwhileException;
use App\Models\User;
use App\Notifications\EmailAddressChangedNotification;
use App\Support\Database\UniqueColumnViolation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * A person's edit of their own name, username and email address.
 *
 * A new address has to be confirmed again, and the address it replaces is
 * told — when it was a confirmed one, so the notice reaches the person who
 * proved they read it: a change they did not make, from a session left open
 * or stolen, does not go unnoticed by the account's holder.
 */
final class UpdateUserIdentityAction
{
    public function __construct(
        private readonly SendEmailVerificationNotificationAction $sendConfirmation,
    ) {}

    /**
     * @param  array{name: string, username: string, email: string}  $validated
     * @param  string|null  $drawnFromEmail  the address the form was drawn with, when the caller checked its change against it
     *
     * @throws ValidationException when another account claimed the username or address after the form checked it
     * @throws CannotUpdateProfileException when the account may not change its profile
     * @throws ProfileEmailChangedMeanwhileException when the address moved after the form was drawn
     */
    public function execute(User $user, array $validated, ?string $drawnFromEmail = null): void
    {
        try {
            $replaced = $this->write($user, $validated, $drawnFromEmail);
        } catch (QueryException $exception) {
            $taken = UniqueColumnViolation::among($exception, 'users', ['username', 'email']);

            if ($taken === null) {
                throw $exception;
            }

            throw ValidationException::withMessages([
                $taken => __('validation.unique', ['attribute' => __("validation.attributes.{$taken}")]),
            ]);
        }

        // After the commit. The replaced address hears of it first, so a
        // confirmation link that fails to go never keeps the notice from it.
        if ($replaced !== null && $replaced['confirmed']) {
            $this->tellReplacedAddress($replaced['email'], $user);
        }

        // The link is for the address now on the account.
        if ($replaced !== null) {
            $this->sendConfirmation->attempt($user);
        }
    }

    /**
     * Best effort, like the confirmation link: the change is already
     * committed, and a mail queue that is down never undoes it. Reported,
     * never thrown.
     */
    private function tellReplacedAddress(string $replacedEmail, User $user): void
    {
        try {
            Notification::route('mail', $replacedEmail)->notify(
                (new EmailAddressChangedNotification((string) $user->email))->locale($user->preferredLocale()),
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @param  array{name: string, username: string, email: string}  $validated
     * @return array{email: string, confirmed: bool}|null the address the change replaced, and whether it was confirmed; null when the address did not change
     */
    private function write(User $user, array $validated, ?string $drawnFromEmail): ?array
    {
        // Re-read under lock and check the *current* lifecycle state: a
        // stale session's in-flight update racing account anonymization
        // must never write identity back into a committed tombstone.
        return DB::transaction(function () use ($user, $validated, $drawnFromEmail): ?array {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->canUpdateProfile()) {
                throw CannotUpdateProfileException::becauseAccountIsNotEditable();
            }

            // What the caller asked of a change of address — the password, a
            // recent confirmation — it asked against the address the form was
            // drawn with. One moved since, in another tab or session, would be
            // put back by a form still showing the old one, unasked.
            if ($drawnFromEmail !== null && (string) $locked->email !== $drawnFromEmail) {
                throw ProfileEmailChangedMeanwhileException::sinceTheFormWasDrawn();
            }

            $replaced = ['email' => (string) $locked->email, 'confirmed' => $locked->hasVerifiedEmail()];

            $locked->fill($validated);

            $emailChanged = $locked->isDirty('email');

            if ($emailChanged) {
                $locked->email_verified_at = null;
            }

            $locked->save();

            $user->setRawAttributes($locked->getAttributes(), true);

            return $emailChanged ? $replaced : null;
        });
    }
}
