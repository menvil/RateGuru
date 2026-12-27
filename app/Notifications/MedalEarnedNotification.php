<?php

namespace App\Notifications;

use App\Enums\NoticeKind;
use Illuminate\Notifications\Notification;

/**
 * A medal a member just earned, in the bell (docs/architecture/engagement.md,
 * "On the site"): which medal and tier — its name is the reader's language's,
 * read when it is shown — and the way to the medal's page.
 */
final class MedalEarnedNotification extends Notification
{
    public const string TYPE = 'medal_earned';

    /** @param  string  $period  the week or month of a medal given again each one, '' for any other */
    public function __construct(public readonly int $medalId, public readonly string $medalKey, public readonly int $tier, public readonly string $period = '') {}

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
            'medal_id' => $this->medalId,
            'tier' => $this->tier,
            // Which of a medal given again each week or month: taking back one week's takes only its notice.
            'period' => $this->period,
            'message_key' => 'engagement.medal_earned',
            'message_params' => [],
            'url' => route('medals.show', $this->medalKey),
        ];
    }
}
