<?php

namespace App\Livewire\Engagement;

use App\Actions\Engagement\SaveEngagementMedalAction;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\User;
use App\Support\Engagement\EngagementOnSite;
use App\Support\Engagement\SiteMedals;
use App\Support\View\AppLayoutData;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * A medal's page (docs/architecture/engagement.md, "On the site"): what it is,
 * how it is earned — each tier's threshold for a medal in tiers — how rare it
 * is, when the viewer earned it, and who earned it recently. There while
 * Engagement is on the site, for a medal members can see; a hidden one only
 * for who has it.
 */
final class MedalPage extends Component
{
    /** How many of the members who earned it recently are shown. */
    public const int RECENT = 8;

    #[Locked]
    public int $medalId = 0;

    public function mount(string $key, EngagementOnSite $onSite): void
    {
        abort_unless($onSite->isOn(), 404);
        $medal = EngagementMedal::query()->where('key', $key)->first();
        $viewer = auth()->user();
        abort_unless($medal !== null && SiteMedals::visibleTo($medal, $viewer instanceof User ? $viewer : null), 404);
        $this->medalId = (int) $medal->id;
    }

    public function render(SiteMedals $medals): View
    {
        $medal = EngagementMedal::query()->with(['artAsset.variants', 'tiers.artAsset.variants'])->findOrFail($this->medalId);
        $viewer = auth()->user();
        $mine = $viewer instanceof User
            // The highest tier, and the latest of a medal given again each week or month.
            ? EngagementMedalAward::query()->where('user_id', $viewer->id)->where('medal_id', $medal->id)->whereNull('revoked_at')->orderByDesc('tier')->orderByDesc('awarded_at')->orderByDesc('id')->first()
            : null;
        $presented = $medals->present($medal, $mine->tier ?? 0);

        return view('livewire.engagement.medal-page', [
            'medal' => $presented,
            'mine' => $mine,
            'tiers' => $medal->tiers->map(fn ($tier): array => $medals->present($medal, (int) $tier->position, 48))->values()->all(),
            // Members, each once — a member climbing tiers is one of them — newest first.
            'recent' => EngagementMedalAward::query()->where('medal_id', $medal->id)->whereNull('revoked_at')
                ->whereHas('user', fn ($user) => $user->where('role', UserRole::User->value)->where('status', UserStatus::Active->value)->whereNull('anonymized_at')->whereNotNull('username'))
                ->with('user.avatarAsset.variants')
                ->latest('awarded_at')->orderByDesc('id')
                ->limit(self::RECENT * SaveEngagementMedalAction::TIER_COUNT)->get()
                ->unique('user_id')->take(self::RECENT)->values(),
        ])->layout('layouts.app', app(AppLayoutData::class)->toArray())->title($presented['name']);
    }
}
