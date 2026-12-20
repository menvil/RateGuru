<?php

namespace App\Support\Notifications;

use App\Support\Locale\LanguagePrefix;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\Notification;

/**
 * A notification channel whose messages are written as a page of the
 * recipient's language edition would write them (LanguagePrefix::within()):
 * a mail or an in-app notification leads its reader into the edition of the
 * language it is written in — the notification's own, as one sent to an
 * address with no account names it, or else the recipient's — whichever
 * edition the person whose action sent it was reading. English, a language without an edition, a recipient with no
 * language, and language editions switched off, all lead to the plain
 * addresses. Sending is the wrapped channel's own.
 */
final class ChannelInRecipientsEdition
{
    public function __construct(private readonly MailChannel|DatabaseChannel $channel) {}

    public function send(object $notifiable, Notification $notification): mixed
    {
        // The language its text is written in, as Laravel chooses it: the notification's own, then the recipient's.
        $language = $notification->locale ?? ($notifiable instanceof HasLocalePreference ? $notifiable->preferredLocale() : null);

        return app(LanguagePrefix::class)->within(is_string($language) ? $language : null, fn (): mixed => $this->channel->send($notifiable, $notification));
    }
}
