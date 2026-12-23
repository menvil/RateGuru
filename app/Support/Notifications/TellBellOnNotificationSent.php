<?php

namespace App\Support\Notifications;

use App\Actions\Notifications\TellUnreadNoticesAction;
use App\Models\User;
use App\Notifications\SiteTextReviewNotice;
use Illuminate\Notifications\Events\NotificationSent;
use Throwable;

/**
 * A notice written to a member's list reaches the bell of the pages they have open (TellUnreadNoticesAction), whatever
 * sent it. It runs inside what sent the notice: whatever goes wrong here is reported, never in its way.
 */
final readonly class TellBellOnNotificationSent
{
    public function __construct(private TellUnreadNoticesAction $bell) {}

    public function handle(NotificationSent $event): void
    {
        if ($event->channel !== 'database' || ! $event->notifiable instanceof User || $event->notification instanceof SiteTextReviewNotice) {
            return;
        }

        try {
            $this->bell->afterwards($event->notifiable->id);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
