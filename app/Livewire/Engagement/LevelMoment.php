<?php

namespace App\Livewire\Engagement;

use App\Models\User;
use App\Notifications\LevelReachedNotification;
use App\Support\Engagement\SiteLevels;
use Illuminate\Contracts\View\View;
use Illuminate\Notifications\DatabaseNotification;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The moment a member reaches a new level (docs/architecture/engagement.md, "On
 * the site"): over the next page they open, once — the level, its name, and the
 * way to their journey. Read from the bell's own notice of it, still unread;
 * closing it, or going to the journey, marks that notice read.
 */
final class LevelMoment extends Component
{
    #[Locked]
    public ?string $notificationId = null;

    #[Locked]
    public int $level = 0;

    public function mount(): void
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return;
        }

        $notice = $user->unreadNotifications()->where('type', LevelReachedNotification::class)->latest()->first();

        if ($notice instanceof DatabaseNotification) {
            $this->notificationId = (string) $notice->id;
            $this->level = (int) ($notice->data['level'] ?? 0);
        }
    }

    /** Seen: the notice is read, here and in the bell. */
    public function seen(): void
    {
        $user = auth()->user();

        if ($user instanceof User && $this->notificationId !== null) {
            // As the bell marks one: the member's own notice, read.
            $user->notifications()->whereKey($this->notificationId)->first()?->markAsRead();
        }

        $this->notificationId = null;
    }

    public function journey(): void
    {
        $this->seen();
        $this->redirectRoute('account.journey', navigate: true);
    }

    public function render(SiteLevels $levels): View
    {
        return view('livewire.engagement.level-moment', [
            'name' => $this->notificationId === null ? '' : $levels->name($this->level),
        ]);
    }
}
