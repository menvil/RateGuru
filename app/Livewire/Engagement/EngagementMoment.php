<?php

namespace App\Livewire\Engagement;

use App\Actions\Engagement\ClaimEngagementNoticeAction;
use App\Actions\Engagement\TellMedalSummariesAction;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\EngagementProfile;
use App\Models\User;
use App\Notifications\LevelReachedNotification;
use App\Notifications\MedalEarnedNotification;
use App\Notifications\MedalsSummaryNotification;
use App\Support\Engagement\EngagementOnSite;
use App\Support\Engagement\SiteLevels;
use App\Support\Engagement\SiteMedals;
use Illuminate\Contracts\View\View;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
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
    /** The notices it may say. */
    private const array TYPES = [LevelReachedNotification::class, MedalEarnedNotification::class, MedalsSummaryNotification::class];

    /** Whether the page may say something: what it says is chosen and claimed once it is shown (claim()). */
    #[Locked]
    public bool $due = false;

    /** @var list<string> the notices this moment says, once claimed */
    #[Locked]
    public array $notices = [];

    /** What it says: level, medal or medals. */
    #[Locked]
    public string $kind = '';

    /** @var array<string, int> the level; the medal and its tier; how many medals */
    #[Locked]
    public array $what = [];

    /** Nothing read nor chosen here: a page fetched ahead of a click and never opened changes nothing. */
    public function mount(): void
    {
        $user = auth()->user();
        $this->due = $user instanceof User && $user->unreadNotifications()->whereIn('type', self::TYPES)->exists();
    }

    /**
     * The page is shown: what the moment says chosen now — a level or medal come since the page was read counts — the
     * notice it is of claimed (read by this request alone, so a second device or tab showing it at once does not) and
     * the notices said with it read along.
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

        $chosen = $this->choose($user);

        if ($chosen === null || $claim->handle($user, $chosen['notices'][0]) === null) {
            return;
        }

        $claim->readAlong($user, array_slice($chosen['notices'], 1));
        $this->kind = $chosen['kind'];
        $this->what = $chosen['what'];
        $this->notices = $chosen['notices'];
        $this->dispatch('engagement-notices-read');
    }

    /**
     * A new level first, the highest; else the newest medal; else the medals told together — with its notices, the
     * one it is of first.
     *
     * @return array{kind: string, what: array<string, int>, notices: non-empty-list<string>}|null
     */
    private function choose(User $user): ?array
    {
        /** @var Collection<int, DatabaseNotification> $unread */
        $unread = $user->unreadNotifications()->whereIn('type', self::TYPES)->latest()->orderByDesc('id')->get();
        $levels = $unread->where('type', LevelReachedNotification::class);

        // A level below the member's now — its notice left unread while a higher one was read in the bell, or one from
        // before Engagement was switched off and on — says nothing new: let go without a word.
        if ($levels->isNotEmpty() && (int) $levels->max(fn (DatabaseNotification $notice): int => (int) ($notice->data['level'] ?? 0)) < (int) EngagementProfile::query()->whereKey($user->id)->value('level')) {
            $this->read($user, $levels);
            $levels = collect();
        }

        // The newest medal still had — one taken back since is never said — at the highest tier one count gave: its
        // tiers earned together are one moment.
        $held = EngagementMedalAward::query()->where('user_id', $user->id)->whereNull('revoked_at')->get(['medal_id', 'tier'])
            ->map(fn (EngagementMedalAward $award): string => $award->medal_id.'|'.$award->tier)->flip();
        $medalNotices = $unread->where('type', MedalEarnedNotification::class)
            ->filter(fn (DatabaseNotification $notice): bool => $held->has(($notice->data['medal_id'] ?? 0).'|'.($notice->data['tier'] ?? 0)));
        $newest = $medalNotices->first();
        $sameMedal = $newest === null ? collect() : $medalNotices->filter(fn (DatabaseNotification $notice): bool => ($notice->data['medal_id'] ?? null) === ($newest->data['medal_id'] ?? null));
        $medal = $sameMedal->sortByDesc(fn (DatabaseNotification $notice): int => (int) ($notice->data['tier'] ?? 0))->first();
        // The summaries not read yet are one moment, of all their medals.
        $summaries = $unread->where('type', MedalsSummaryNotification::class)->values();

        // Two levels reached before a page was shown are one moment, of the highest — never a step back.
        if ($levels->isNotEmpty()) {
            return $this->chosen('level', $levels, ['level' => (int) $levels->max(fn (DatabaseNotification $notice): int => (int) ($notice->data['level'] ?? 0))]);
        }

        if ($medal instanceof DatabaseNotification) {
            return $this->chosen('medal', $sameMedal, ['medal' => (int) ($medal->data['medal_id'] ?? 0), 'tier' => (int) ($medal->data['tier'] ?? 0)]);
        }

        return $summaries->isEmpty() ? null : $this->chosen('medals', $summaries, ['count' => (int) $summaries->sum(fn (DatabaseNotification $notice): int => (int) ($notice->data['count'] ?? 0))]);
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

    /**
     * @param  Collection<int, DatabaseNotification>  $notices  never empty
     * @param  array<string, int>  $what
     * @return array{kind: string, what: array<string, int>, notices: non-empty-list<string>}
     */
    private function chosen(string $kind, Collection $notices, array $what): array
    {
        /** @var non-empty-list<string> $ids */
        $ids = $notices->map(fn (DatabaseNotification $notice): string => (string) $notice->id)->values()->all();

        return ['kind' => $kind, 'what' => $what, 'notices' => $ids];
    }

    /**
     * Notices read, the bell drawn again with its count.
     *
     * @param  Collection<int, DatabaseNotification>  $notices
     */
    private function read(User $user, Collection $notices): void
    {
        app(ClaimEngagementNoticeAction::class)->readAlong($user, $notices->map(fn (DatabaseNotification $notice): string => (string) $notice->id)->values()->all());
        $this->dispatch('engagement-notices-read');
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
