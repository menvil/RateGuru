<?php

namespace App\Support\Notifications;

use App\Support\Locale\LanguagePrefix;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\Notification;

/**
 * A notification channel whose messages are written as a plain page would
 * write them (LanguagePrefix::plain()): a mail or an in-app notification is
 * read by someone else, so its links never carry the edition the sender was
 * reading. Sending is the wrapped channel's own.
 */
final class ChannelWithPlainLinks
{
    public function __construct(private readonly MailChannel|DatabaseChannel $channel) {}

    public function send(object $notifiable, Notification $notification): mixed
    {
        return app(LanguagePrefix::class)->plain(fn (): mixed => $this->channel->send($notifiable, $notification));
    }
}
