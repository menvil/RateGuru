<?php

namespace App\Notifications;

use Carbon\CarbonImmutable;
use Illuminate\Notifications\Notification;

/**
 * What a day brought a member that is not worth a notice each (TellActivitySummariesAction): "12 upvotes and 3 new
 * followers". Leads to their profile (BellNoticesQuery::address()).
 */
final class ActivitySummaryNotification extends Notification
{
    /**
     * @param  bool  $overDays  whether an earlier evening's, never read, is in it
     * @param  CarbonImmutable  $until  what came by then is told
     * @param  string  $day  the member's own day it is told on, Y-m-d
     */
    public function __construct(
        public readonly int $votes,
        public readonly int $followers,
        public readonly bool $overDays,
        public readonly CarbonImmutable $until,
        public readonly string $day,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $votes = ['key' => 'ui.notifications.messages.summary_votes', 'count' => $this->votes];
        $followers = ['key' => 'ui.notifications.messages.summary_followers', 'count' => $this->followers];
        $news = match (true) {
            $this->followers === 0 => $votes,
            $this->votes === 0 => $followers,
            default => ['key' => 'ui.notifications.messages.summary_both', 'params' => ['votes' => $votes, 'followers' => $followers]],
        };
        $line = $this->overDays ? ['key' => 'ui.notifications.messages.summary_away', 'params' => ['news' => $news]] : $news;

        return [
            'type' => 'activity_summary',
            'votes' => $this->votes,
            'followers' => $this->followers,
            'until' => $this->until->utc()->toIso8601String(),
            'day' => $this->day,
            'message_key' => $line['key'],
            'message_params' => $line['params'] ?? [],
            ...(isset($line['count']) ? ['message_count' => $line['count']] : []),
            'url' => '#',
        ];
    }
}
