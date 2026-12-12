<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * A member's streak ends at their midnight unless they act today
 * (docs/architecture/engagement.md, "Streaks"): told once that evening, in the
 * bell, with how many days it is at and the way to their journey.
 */
final class StreakAtRiskNotification extends Notification
{
    public const string TYPE = 'streak_at_risk';

    public function __construct(public readonly int $days) {}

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
            'days' => $this->days,
            'message_key' => 'engagement.streak_at_risk',
            'message_params' => ['days' => $this->days],
            'url' => route('account.journey'),
        ];
    }
}
