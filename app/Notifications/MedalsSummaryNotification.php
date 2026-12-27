<?php

namespace App\Notifications;

use App\Enums\NoticeKind;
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

    /** @param  list<int>  $medalIds  the medals told, each once */
    public function __construct(public readonly array $medalIds, public readonly string $url) {}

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
            // Which medals, not only how many: one told twice — a tier, then another — is one, and one taken back since
            // is left out of the moment and the bell (ManageMedalsAction::revoke()).
            'medals' => $this->medalIds,
            'count' => count($this->medalIds),
            'message_key' => 'engagement.medals_earned',
            'message_params' => ['count' => count($this->medalIds)],
            'url' => $this->url,
        ];
    }
}
