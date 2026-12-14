<?php

namespace App\Livewire\Engagement;

use App\Actions\Engagement\ClaimEngagementMomentAction;
use App\Models\User;
use App\Notifications\LevelReachedNotification;
use App\Support\Engagement\EngagementOnSite;
use App\Support\Engagement\SiteLevels;
use Illuminate\Contracts\View\View;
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

    /** How long after a level's notice was read elsewhere a page shown still draws its bell again. */
    public const int READ_LATELY_MINUTES = 5;

    /**
     * Nothing read nor chosen here: a page fetched ahead of a click and never opened changes nothing. Due where a
     * level's notice is unread — or was read in the last minutes, maybe on another device as this page was drawn, so
     * its bell, drawn before it, still counts it: the claim draws it again.
     */
    public function mount(): void
    {
        $user = auth()->user();
        $this->due = $user instanceof User && $user->notifications()->where('type', LevelReachedNotification::class)
            ->where(fn ($recent) => $recent->whereNull('read_at')->orWhere('read_at', '>=', now()->subMinutes(self::READ_LATELY_MINUTES)))->exists();
    }

    /**
     * The page is shown: its moment claimed now (ClaimEngagementMomentAction), and the bell drawn again — what was
     * unread as the page was read is read now, here or on another device that claimed it first.
     */
    public function claim(ClaimEngagementMomentAction $claim, EngagementOnSite $onSite): void
    {
        $user = auth()->user();
        $due = $this->due;
        $this->due = false;

        // A member's, while members see Engagement: switched off since the page was read, nothing is shown.
        if (! $due || ! $user instanceof User || ! $onSite->isForMember($user)) {
            return;
        }

        $claimed = $claim->handle($user);
        $this->dispatch('engagement-notices-read');

        if ($claimed->shows()) {
            $this->notificationId = $claimed->notice;
            $this->level = $claimed->level();
        }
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
