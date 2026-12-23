<?php

namespace App\Notifications;

use App\Filament\Pages\ProjectSettingsPage;
use App\Models\MediaMirror;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells an administrator that a copy of the site's media has not been whole
 * for days: the site goes on, but one of the places it could be raised from is
 * behind. In the administration's English, as its screens are.
 */
final class MediaCopyIncompleteNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** Inside the Redis queue's retry window, like every class the application queues. */
    public int $timeout = 80;

    public function __construct(
        public readonly MediaMirror $mirror,
    ) {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $where = $this->mirror->provider->label();
        $since = $this->mirror->complete_at;
        $site = app(ProjectSettingsManager::class)->current()->siteName();

        $message = (new MailMessage)
            ->subject("The copy of {$site}’s pictures at {$where} is behind")
            ->greeting("The copy at {$where} is not whole")
            ->line($since === null ? 'It has never had every picture and video of the site.' : "It last had every picture and video of the site on {$since->format('j M Y H:i')} UTC.")
            ->line('The site works as before. This is one of the places it could be raised from, or move to, and until the copy is whole it can’t be.');

        if ($this->mirror->missing > 0) {
            $message->line(number_format($this->mirror->missing).' of '.number_format($this->mirror->files).' files were missing there at the last check.');
        }

        if ($this->mirror->problem !== null) {
            $message->line("What stopped it: {$this->mirror->problem}");
        }

        return $message
            ->action('Open Settings → Media', ProjectSettingsPage::getUrl(['tab' => 'media'], panel: 'admin'))
            ->salutation($site);
    }
}
