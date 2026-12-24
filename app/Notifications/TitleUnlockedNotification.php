<?php

namespace App\Notifications;

use App\Enums\NoticeKind;
use Illuminate\Notifications\Notification;

/**
 * A title a member just unlocked, in the bell (docs/architecture/engagement.md,
 * "Titles"): the way to their journey, where they choose the title to show.
 */
final class TitleUnlockedNotification extends Notification
{
    public const string TYPE = 'title_unlocked';

    public function __construct(public readonly int $titleId) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return NoticeKind::Engagement->channelsTo($notifiable);
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => self::TYPE,
            'title_id' => $this->titleId,
            'message_key' => 'engagement.title_unlocked',
            'message_params' => [],
            'url' => route('account.journey'),
        ];
    }
}
