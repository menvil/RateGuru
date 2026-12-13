<?php

namespace App\Livewire\Engagement;

use App\Actions\Engagement\ClaimEngagementNoticeAction;
use App\Models\EngagementProfile;
use App\Models\User;
use App\Notifications\LevelReachedNotification;
use App\Support\Engagement\EngagementOnSite;
use App\Support\Engagement\SiteLevels;
use Illuminate\Contracts\View\View;
use Illuminate\Notifications\DatabaseNotification;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The moment a member reaches a new level (docs/architecture/engagement.md, "On
 * the site"): over the next page they open, once — the level, its name, and the
 * way to their journey. Read from the bell's own notices still unread, which
 * it claims as the page is shown — not as it is fetched ahead — so it is never
 * shown twice, nor on two devices at once, nor of a level below the member's
 * now: a notice read in the bell meanwhile, or one from before Engagement was
 * switched off and on, is let go without a word.
 */
final class LevelMoment extends Component
{
    /** The notice the page may show, once it is shown: claimed then, not as the page is read. */
    #[Locked]
    public ?string $pending = null;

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

        // A level below the member's now says nothing new: let go without a word, the bell drawn again.
        if ((int) ($notice->data['level'] ?? 0) < (int) EngagementProfile::query()->whereKey($user->id)->value('level')) {
            app(ClaimEngagementNoticeAction::class)->readAlong($user, $unread->map(fn (DatabaseNotification $each): string => (string) $each->id)->values()->all());
            $this->dispatch('engagement-notices-read');

            return;
        }

        // Claimed only once the page is shown (claim()): a page fetched ahead and never opened reads nothing.
        $this->pending = (string) $notice->id;
    }

    /**
     * The page is shown: its notice claimed — read by this request alone, so a second device or tab showing the same
     * notice at once does not — and the moment shown, the lower levels' notices read with it.
     */
    public function claim(): void
    {
        $user = auth()->user();

        // A member's, while members see Engagement: switched off since the page was read, nothing is shown.
        if (! $user instanceof User || $this->pending === null || ! app(EngagementOnSite::class)->isForMember($user)) {
            $this->pending = null;

            return;
        }

        $pending = $this->pending;
        $this->pending = null;
        $notice = app(ClaimEngagementNoticeAction::class)->handle($user, $pending);

        if ($notice === null) {
            return;
        }

        // The lower levels' notices said with it.
        app(ClaimEngagementNoticeAction::class)->readAlong($user, $user->unreadNotifications()->where('type', LevelReachedNotification::class)->get()
            ->filter(fn (DatabaseNotification $each): bool => (int) ($each->data['level'] ?? 0) <= (int) ($notice->data['level'] ?? 0))
            ->map(fn (DatabaseNotification $each): string => (string) $each->id)->values()->all());
        $this->dispatch('engagement-notices-read');
        $this->notificationId = $pending;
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
