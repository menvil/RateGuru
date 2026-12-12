<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * The medals a member was given without a word each — for what they had
 * already done when a medal was switched on, or while members did not see
 * Engagement — told once, together (docs/architecture/engagement.md, "On the
 * site"), with the way to their medals.
 */
final class MedalsSummaryNotification extends Notification
{
    public const string TYPE = 'medals_earned';

    public function __construct(public readonly int $count, public readonly string $url) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => self::TYPE,
            'count' => $this->count,
            'message_key' => 'engagement.medals_earned',
            'message_params' => ['count' => $this->count],
            'url' => $this->url,
        ];
    }
}
