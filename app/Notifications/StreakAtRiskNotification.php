<?php

namespace App\Notifications;

use App\Enums\NoticeKind;
use App\Support\Engagement\StreakSettings;
use Illuminate\Notifications\Notification;

/**
 * A member's streak ends at their midnight unless they act today
 * (docs/architecture/engagement.md, "Streaks"): told once that evening, in the
 * bell, with what a day counts for, how many days it is at and the way to
 * their journey — and gone from it once that day is over (RunStreaksAction).
 */
final class StreakAtRiskNotification extends Notification
{
    public const string TYPE = 'streak_at_risk';

    /** @param  string  $day  the member's day it is told on: once it is over, the reminder leaves the bell */
    public function __construct(public readonly int $days, public readonly string $day) {}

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
            'days' => $this->days,
            'day' => $this->day,
            'message_key' => 'engagement.streak_at_risk',
            'message_params' => [
                'days' => $this->days,
                // Each by its key: named in the language the bell is read in.
                'acts' => array_map(fn (string $act): array => ['key' => 'engagement.journey.streak_acts.'.$act], StreakSettings::current()->acts),
            ],
            'url' => route('account.journey'),
        ];
    }
}
