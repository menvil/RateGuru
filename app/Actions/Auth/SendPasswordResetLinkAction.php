<?php

namespace App\Actions\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;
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
        $status = Password::sendResetLink(['email' => $email], $this->mail(...));

        return match ($status) {
            Password::RESET_LINK_SENT => null,
            Password::RESET_THROTTLED => $this->minutesBetweenLinks(),
            default => throw ValidationException::withMessages(['email' => __($status)]),
        };
    }

    /**
     * The link is recorded before it is mailed. One whose mail failed must not
     * count as sent for the next minute: the person who tries again would read
     * that it is in their mailbox. A mail server can take longer than that
     * minute to fail, though, and by then the address may have a newer link,
     * mailed all right: that one stays.
     */
    private function mail(User $user, #[SensitiveParameter] string $token): void
    {
        try {
            $user->sendPasswordResetNotification($token);
        } catch (Throwable $exception) {
            // Whatever becomes of this, the failure to send is the one to tell of.
            rescue(function () use ($user, $token): void {
                if (Password::tokenExists($user, $token)) {
                    Password::deleteToken($user);
                }
            });

            throw $exception;
        }
    }

    private function minutesBetweenLinks(): int
    {
        $seconds = config()->integer('auth.passwords.'.config()->string('auth.defaults.passwords').'.throttle');

        return max(1, (int) ceil($seconds / 60));
    }
}
