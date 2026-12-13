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
    /** Whether the page may say a new level: which one is chosen and claimed once it is shown (claim()). */
    #[Locked]
    public bool $due = false;

    #[Locked]
    public ?string $notificationId = null;

    #[Locked]
    public int $level = 0;

    /** Nothing read nor chosen here: a page fetched ahead of a click and never opened changes nothing. */
    public function mount(): void
    {
        $user = auth()->user();
        $this->due = $user instanceof User && $user->unreadNotifications()->where('type', LevelReachedNotification::class)->exists();
    }

    /**
     * The page is shown: the highest level not yet seen chosen now — two reached before, or one reached since the page
     * was read, are one moment of the highest, never a step back — its notice claimed (read by this request alone, so
     * a second device or tab showing it at once does not) and the lower levels' read along.
     */
    public function claim(ClaimEngagementNoticeAction $claim, EngagementOnSite $onSite): void
    {
        $user = auth()->user();
        $due = $this->due;
        $this->due = false;

        // A member's, while members see Engagement: switched off since the page was read, nothing is shown.
        if (! $due || ! $user instanceof User || ! $onSite->isForMember($user)) {
            return;
        }

        $unread = $user->unreadNotifications()->where('type', LevelReachedNotification::class)->get()
            ->sortByDesc(fn (DatabaseNotification $notice): int => (int) ($notice->data['level'] ?? 0))->values();
        $notice = $unread->first();

        if (! $notice instanceof DatabaseNotification) {
            return;
        }

        $ids = $unread->map(fn (DatabaseNotification $each): string => (string) $each->id)->all();

        // A level below the member's now says nothing new: let go without a word, the bell drawn again.
        if ((int) ($notice->data['level'] ?? 0) < (int) EngagementProfile::query()->whereKey($user->id)->value('level')) {
            $claim->readAlong($user, $ids);
            $this->dispatch('engagement-notices-read');

            return;
        }

        if ($claim->handle($user, (string) $notice->id) === null) {
            return;
        }

        $claim->readAlong($user, array_slice($ids, 1));
        $this->dispatch('engagement-notices-read');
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
