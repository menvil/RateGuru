<?php

namespace App\Notifications;

use App\Filament\Resources\Games\GameResource;
use App\Support\Games\GameLosingPosts;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells an administrator that players cannot play a live game any more: a
 * post it shows left the site — hidden, or deleted by its author — and a
 * published version is never changed, only followed by another. In the
 * administration's English, as its screens are.
 */
final class GameStoppedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** Inside the Redis queue's retry window, like every class the application queues. */
    public int $timeout = 80;

    public function __construct(
        public readonly GameLosingPosts $game,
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
        $versions = implode(' and ', $this->game->versions);

        return (new MailMessage)
            ->subject("“{$this->game->title}” has stopped")
            ->greeting("“{$this->game->title}” can’t be played")
            ->line("A post it shows in {$this->game->place()} is no longer on the site, so {$versions} is not given to players any more, and no other version has traffic.")
            ->line('Choose another post for it in Content, then publish a new version that takes over the traffic. If the post is restored, the game goes on by itself.')
            ->action('Open the game’s content', GameResource::getUrl('content', ['record' => $this->game->gameId], panel: 'admin'))
            ->salutation(app(ProjectSettingsManager::class)->current()->siteName());
    }
}
