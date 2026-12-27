<?php

namespace App\Notifications;

use App\Enums\NoticeKind;
use Illuminate\Notifications\Notification;

/**
 * A member's new site level, in the bell (docs/architecture/engagement.md, "On
 * the site"): its number, the sentence decided when it is read, and the way to
 * their journey. The site’s moment (EngagementMoment) shows it once over the page.
 */
final class LevelReachedNotification extends Notification
{
    public const string TYPE = 'level_reached';

    public function __construct(public readonly int $level) {}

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
            'level' => $this->level,
            'message_key' => 'engagement.level_reached',
            'message_params' => ['level' => $this->level],
            'url' => route('account.journey'),
        ];
    }
}
