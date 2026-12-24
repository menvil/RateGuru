<?php

namespace App\Notifications;

use App\Enums\NoticeKind;
use App\Models\EngagementChallengeEntry;
use Illuminate\Notifications\Notification;

/**
 * A challenge a member just did, in the bell (docs/architecture/engagement.md,
 * "Challenges"): its reward theirs, and their prize — waiting for a check, or
 * gone before they finished — with the way to their journey, where it is.
 */
final class ChallengeCompletedNotification extends Notification
{
    public const string TYPE = 'challenge_completed';

    public function __construct(public readonly int $challengeId, public readonly string $prize) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        // A prize that waits for a check is told whatever they chose.
        return $this->prize === EngagementChallengeEntry::IN_REVIEW ? ['database'] : NoticeKind::Engagement->channelsTo($notifiable);
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => self::TYPE,
            'challenge_id' => $this->challengeId,
            'message_key' => match ($this->prize) {
                EngagementChallengeEntry::IN_REVIEW => 'engagement.challenge_completed_review',
                EngagementChallengeEntry::MISSED => 'engagement.challenge_completed_missed',
                default => 'engagement.challenge_completed',
            },
            'message_params' => [],
            'url' => route('account.journey'),
        ];
    }
}
