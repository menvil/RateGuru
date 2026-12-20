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
 * a mail or an in-app notification leads its reader into the edition of their
 * own language, whichever edition the person whose action sent it was
 * reading. English, a language without an edition, a recipient with no
 * language, and language editions switched off, all lead to the plain
 * addresses. Sending is the wrapped channel's own.
 */
final class ChannelInRecipientsEdition
{
    public function __construct(private readonly MailChannel|DatabaseChannel $channel) {}

    public function send(object $notifiable, Notification $notification): mixed
    {
        $language = $notifiable instanceof HasLocalePreference ? $notifiable->preferredLocale() : null;

        return app(LanguagePrefix::class)->within(is_string($language) ? $language : null, fn (): mixed => $this->channel->send($notifiable, $notification));
    }
}
