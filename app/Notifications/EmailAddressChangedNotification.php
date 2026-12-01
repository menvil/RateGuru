<?php

namespace App\Notifications;

use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Security notice to the address an account just moved away from: the
 * account's email is now another one. Sent only to a confirmed address
 * (UpdateUserIdentityAction), so it reaches the person who proved they read
 * it, and hints at the new address so they can tell whether the change was
 * theirs — masked, as a mailbox can change hands and its next holder has no
 * claim to the account's address. Routed on demand — the account no longer
 * has this address — in the account holder's language, set by the sender.
 */
final class EmailAddressChangedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** Inside the Redis queue's retry window, like every class the application queues. */
    public int $timeout = 80;

    public function __construct(
        public readonly string $newEmail,
    ) {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $siteName = app(ProjectSettingsManager::class)->current()->siteName();

        return (new MailMessage)
            ->subject(__('mail.email_changed.subject', ['site' => $siteName]))
            ->greeting(__('mail.fallback_greeting'))
            ->line(__('mail.email_changed.line', ['site' => $siteName, 'email' => self::masked($this->newEmail)]))
            ->line(__('mail.email_changed.not_you', ['contact' => route('pages.contact')]))
            ->action(__('mail.email_changed.action'), route('profile.edit'))
            ->salutation(__('mail.salutation', ['app' => $siteName]));
    }

    /** The address with all but the first two characters of its mailbox name hidden: iv•••@example.com. */
    public static function masked(string $email): string
    {
        $at = strrpos($email, '@');

        if ($at === false) {
            return '•••';
        }

        $name = substr($email, 0, $at);

        return mb_substr($name, 0, min(2, max(1, mb_strlen($name) - 1))).'•••'.substr($email, $at);
    }
}
