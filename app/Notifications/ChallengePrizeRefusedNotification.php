<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * A member's challenge prize refused after its check (docs/architecture/engagement.md,
 * "Challenges"), in the bell: the reward of the challenge stays theirs.
 */
final class ChallengePrizeRefusedNotification extends Notification
{
    public const string TYPE = 'challenge_prize_refused';

    public function __construct(public readonly int $challengeId) {}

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
            'challenge_id' => $this->challengeId,
            'message_key' => 'engagement.challenge_prize_refused',
            'message_params' => [],
            'url' => route('account.journey'),
        ];
    }
}
