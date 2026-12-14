<?php

namespace App\Livewire\Engagement;

use App\Actions\Engagement\ClaimEngagementMomentAction;
use App\Actions\Engagement\TellMedalSummariesAction;
use App\Models\EngagementMedal;
use App\Models\User;
use App\Support\Engagement\EngagementOnSite;
use App\Support\Engagement\SiteLevels;
use App\Support\Engagement\SiteMedals;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The moment a member reaches a new level or earns a medal
 * (docs/architecture/engagement.md, "On the site"): over the next page they
 * open, once — a new level first, the highest; else the newest medal; else
 * the medals told together. Read from the bell's own notices still unread,
 * which it claims as the page is shown — not as it is fetched ahead — so it is
 * never shown twice, nor on two devices at once; never a level below the
 * member's now.
 */
final class EngagementMoment extends Component
{
    /** Whether the page may say something: what it says is chosen and claimed once it is shown (claim()). */
    #[Locked]
    public bool $due = false;

    /** @var list<string> the notice this moment is of, once claimed */
    #[Locked]
    public array $notices = [];

    /** What it says: level, medal or medals. */
    #[Locked]
    public string $kind = '';

    /** @var array<string, int> the level; the medal and its tier; how many medals */
    #[Locked]
    public array $what = [];

    /** How long after one of its notices was read elsewhere a page shown still draws its bell again. */
    public const int READ_LATELY_MINUTES = 5;

    /**
     * Nothing read nor chosen here: a page fetched ahead of a click and never opened changes nothing. Due where one of
     * its notices is unread — or was read in the last minutes, maybe on another device as this page was drawn, so its
     * bell, drawn before it, still counts it: the claim draws it again.
     */
    public function mount(): void
    {
        $user = auth()->user();
        $this->due = $user instanceof User && $user->notifications()->whereIn('type', ClaimEngagementMomentAction::TYPES)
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
            $this->kind = $claimed->kind;
            $this->what = $claimed->what;
            $this->notices = [(string) $claimed->notice];
        }
    }

    /** Closed: its notices were read as it was shown. */
    public function seen(): void
    {
        $this->notices = [];
    }

    public function follow(): void
    {
        $url = $this->url();
        $this->seen();

        if ($url !== null) {
            $this->redirect($url, navigate: true);
        }
    }

    public function render(SiteLevels $levels, SiteMedals $medals): View
    {
        // Drawn once it is claimed: a page that may show it reads nothing more.
        $shown = $this->notices !== [];
        $medal = $shown && $this->kind === 'medal' ? EngagementMedal::query()->with(['artAsset.variants', 'tiers.artAsset.variants'])->find($this->what['medal'] ?? 0) : null;

        return view('livewire.engagement.engagement-moment', [
            'levelName' => $shown && $this->kind === 'level' ? $levels->name($this->what['level']) : '',
            'medal' => $medal === null ? null : $medals->present($medal, (int) ($this->what['tier'] ?? 0)),
        ]);
    }

    private function url(): ?string
    {
        $user = auth()->user();

        return match ($this->kind) {
            'level' => route('account.journey'),
            'medal' => ($key = EngagementMedal::query()->whereKey($this->what['medal'] ?? 0)->value('key')) === null ? null : route('medals.show', $key),
            'medals' => $user instanceof User ? TellMedalSummariesAction::medalsUrl($user) : null,
            default => null,
        };
    }
}
