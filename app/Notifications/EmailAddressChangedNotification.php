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
 * it, and names the new address so they can tell whether the change was
 * theirs. Routed on demand — the account no longer has this address — in
 * the account holder's language, set by the sender.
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
            ->line(__('mail.email_changed.line', ['site' => $siteName, 'email' => $this->newEmail]))
            ->line(__('mail.email_changed.not_you', ['contact' => route('pages.contact')]))
            ->action(__('mail.email_changed.action'), route('profile.edit'))
            ->salutation(__('mail.salutation', ['app' => $siteName]));
    }
}
