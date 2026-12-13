<?php

namespace App\Livewire\Engagement;

use App\Models\EngagementProfile;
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
 * way to their journey. Read from the bell's own notices still unread, which
 * it marks read as it shows them: it is never shown twice, nor of a level
 * below the member's now — a notice read in the bell meanwhile, or one from
 * before Engagement was switched off and on, is let go without a word.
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

        // The highest level not yet seen: two reached before a page was opened are one moment, never a step back.
        $unread = $user->unreadNotifications()->where('type', LevelReachedNotification::class)->get();
        $notice = $unread->sortByDesc(fn (DatabaseNotification $notice): int => (int) ($notice->data['level'] ?? 0))->first();

        if (! $notice instanceof DatabaseNotification) {
            return;
        }

        // Shown once: read as it is shown, here and in the bell, which draws its count again.
        $unread->each(fn (DatabaseNotification $each) => $each->markAsRead());
        $this->dispatch('engagement-notices-read');

        // A level below the member's now says nothing new.
        if ((int) ($notice->data['level'] ?? 0) < (int) EngagementProfile::query()->whereKey($user->id)->value('level')) {
            return;
        }

        $this->notificationId = (string) $notice->id;
        $this->level = (int) ($notice->data['level'] ?? 0);
    }

    /** Closed: its notices were read as it was shown. */
    public function seen(): void
    {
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
