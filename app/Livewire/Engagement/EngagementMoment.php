<?php

namespace App\Livewire\Engagement;

use App\Actions\Engagement\TellMedalSummariesAction;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\User;
use App\Notifications\LevelReachedNotification;
use App\Notifications\MedalEarnedNotification;
use App\Notifications\MedalsSummaryNotification;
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
 * the medals told together. Read from the bell's own notices still unread;
 * closing it, or following its link, marks the notices it said read.
 */
final class EngagementMoment extends Component
{
    /** @var list<string> the notices this moment says */
    #[Locked]
    public array $notices = [];

    /** What it says: level, medal or medals. */
    #[Locked]
    public string $kind = '';

    /** @var array<string, int> the level; the medal and its tier; how many medals */
    #[Locked]
    public array $what = [];

    public function mount(): void
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return;
        }

        /** @var Collection<int, DatabaseNotification> $unread */
        $unread = $user->unreadNotifications()->whereIn('type', [LevelReachedNotification::class, MedalEarnedNotification::class, MedalsSummaryNotification::class])->latest()->orderByDesc('id')->get();
        $levels = $unread->where('type', LevelReachedNotification::class);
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

        // Two levels reached before a page was opened are one moment, of the highest — never a step back.
        if ($levels->isNotEmpty()) {
            $this->say('level', $levels, ['level' => (int) $levels->max(fn (DatabaseNotification $notice): int => (int) ($notice->data['level'] ?? 0))]);
        } elseif ($medal instanceof DatabaseNotification) {
            $this->say('medal', $sameMedal->values(), ['medal' => (int) ($medal->data['medal_id'] ?? 0), 'tier' => (int) ($medal->data['tier'] ?? 0)]);
        } elseif ($summaries->isNotEmpty()) {
            $this->say('medals', $summaries, ['count' => (int) $summaries->sum(fn (DatabaseNotification $notice): int => (int) ($notice->data['count'] ?? 0))]);
        }
    }

    /** Seen: the notices it said are read, here and in the bell. */
    public function seen(): void
    {
        $user = auth()->user();

        if ($user instanceof User && $this->notices !== []) {
            // As the bell marks one: each of the member's own notices, read.
            $user->unreadNotifications()->whereKey($this->notices)->get()->each(fn (DatabaseNotification $notice) => $notice->markAsRead());
        }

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
        $medal = $this->kind === 'medal' ? EngagementMedal::query()->with(['artAsset.variants', 'tiers.artAsset.variants'])->find($this->what['medal'] ?? 0) : null;

        return view('livewire.engagement.engagement-moment', [
            'levelName' => $this->kind === 'level' ? $levels->name($this->what['level']) : '',
            'medal' => $medal === null ? null : $medals->present($medal, (int) ($this->what['tier'] ?? 0)),
        ]);
    }

    /**
     * @param  Collection<int, DatabaseNotification>  $notices
     * @param  array<string, int>  $what
     */
    private function say(string $kind, Collection $notices, array $what): void
    {
        $this->kind = $kind;
        $this->what = $what;
        $this->notices = $notices->map(fn (DatabaseNotification $notice): string => (string) $notice->id)->values()->all();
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
