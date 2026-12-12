<?php

namespace App\Livewire\Account;

use App\Enums\EngagementSignal;
use App\Models\EngagementFact;
use App\Models\User;
use App\Support\Engagement\EngagementOnSite;
use App\Support\Engagement\SiteLevels;
use App\Support\View\AppLayoutData;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * My Guru Journey (docs/architecture/engagement.md, "On the site"): the
 * member's own level and XP, how far they are towards the next level, their
 * active days and the games they have played. Theirs alone; there only while
 * Engagement is on the site.
 */
final class GuruJourneyPage extends Component
{
    public function mount(EngagementOnSite $onSite): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $onSite->isForMember($user), 404);
    }

    public function render(SiteLevels $levels): View
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        $user->loadMissing('engagementProfile');
        $count = fn (EngagementSignal $signal): int => EngagementFact::query()->where('user_id', $user->id)->where('signal', $signal->value)->count();

        return view('livewire.account.guru-journey-page', [
            'level' => $levels->of($user->engagementProfile),
            'activeDays' => $count(EngagementSignal::DayActive),
            'gamesPlayed' => $count(EngagementSignal::GameCompleted),
        ])->layout('layouts.app', app(AppLayoutData::class)->toArray())->title(__('engagement.journey.title'));
    }
}
