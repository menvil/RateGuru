<?php

namespace App\Notifications;

use App\Enums\NoticeKind;
use Illuminate\Notifications\Notification;

/**
 * A quest a member just completed, in the bell (docs/architecture/engagement.md,
 * "Quests"): which quest, and the way to their journey, where their quests are.
 */
final class QuestCompletedNotification extends Notification
{
    public const string TYPE = 'quest_completed';

    public function __construct(public readonly int $questId) {}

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
            'quest_id' => $this->questId,
            'message_key' => 'engagement.quest_completed',
            'message_params' => [],
            'url' => route('account.journey'),
        ];
    }
}
