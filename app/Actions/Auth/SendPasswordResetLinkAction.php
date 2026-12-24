<?php

namespace App\Actions\Auth;

use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Throwable;

final class SendPasswordResetLinkAction
{
    /**
     * Emails a link to choose a password to the account with this address.
     *
     * An address is sent one link a minute. Asking again within it is no
     * mistake of the person's, most often a second click on the same button:
     * the link is in their mailbox already, and they are told so, with when
     * another can be asked for.
     *
     * @return int|null null when a link was sent now; when one went out within the last minute, the minutes until another can be asked for
     *
     * @throws ValidationException when no link can be sent to the address
     */
    public function execute(string $email): ?int
    {
        try {
            $status = Password::sendResetLink(['email' => $email]);
        } catch (Throwable $exception) {
            // Whatever becomes of this, the failure to send is the one to tell of.
            rescue(fn () => $this->forgetUnsentLink($email));

            throw $exception;
        }

        return match ($status) {
            Password::RESET_LINK_SENT => null,
            Password::RESET_THROTTLED => $this->minutesBetweenLinks(),
            default => throw ValidationException::withMessages(['email' => __($status)]),
        };
    }

    /**
     * The link is recorded before it is mailed. One whose mail failed must not
     * count as sent for the next minute: the person who tries again would read
     * that it is in their mailbox.
     */
    private function forgetUnsentLink(string $email): void
    {
        $user = Password::getUser(['email' => $email]);

        if ($user !== null) {
            Password::deleteToken($user);
        }
    }

    private function minutesBetweenLinks(): int
    {
        $seconds = config()->integer('auth.passwords.'.config()->string('auth.defaults.passwords').'.throttle');

        return max(1, (int) ceil($seconds / 60));
    }
}
