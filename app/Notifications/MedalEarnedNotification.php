<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * A medal a member just earned, in the bell (docs/architecture/engagement.md,
 * "On the site"): which medal and tier — its name is the reader's language's,
 * read when it is shown — and the way to the medal's page.
 */
final class MedalEarnedNotification extends Notification
{
    public const string TYPE = 'medal_earned';

    public function __construct(public readonly int $medalId, public readonly string $medalKey, public readonly int $tier) {}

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
            'medal_id' => $this->medalId,
            'tier' => $this->tier,
            'message_key' => 'engagement.medal_earned',
            'message_params' => [],
            'url' => route('medals.show', $this->medalKey),
        ];
    }
}
