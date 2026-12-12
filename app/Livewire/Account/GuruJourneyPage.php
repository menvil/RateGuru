<?php

namespace App\Livewire\Account;

use App\Enums\EngagementSignal;
use App\Models\EngagementFact;
use App\Models\EngagementStreak;
use App\Models\User;
use App\Support\Engagement\EngagementDay;
use App\Support\Engagement\EngagementOnSite;
use App\Support\Engagement\SiteLevels;
use App\Support\Engagement\SiteMedals;
use App\Support\Engagement\SiteQuests;
use App\Support\Engagement\StreakSettings;
use App\Support\Engagement\StreakTracker;
use App\Support\View\AppLayoutData;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * My Guru Journey (docs/architecture/engagement.md, "On the site"): the
 * member's own level and XP, how far they are towards the next level, their
 * active days and the games they have played, and the medals they are
 * closest to. Theirs alone; there only while
 * Engagement is on the site.
 */
final class GuruJourneyPage extends Component
{
    public function render(SiteLevels $levels, EngagementOnSite $onSite): View
    {
        // Every request, not only the first: an open page stops once Engagement is switched off.
        $user = auth()->user();
        abort_unless($user instanceof User && $onSite->isForMember($user), 404);
        $user->loadMissing('engagementProfile');
        $streak = EngagementStreak::query()->find($user->id);
        $today = EngagementDay::forUser($user, CarbonImmutable::now());
        $count = fn (EngagementSignal $signal): int => EngagementFact::query()->where('user_id', $user->id)->where('signal', $signal->value)->count();

        return view('livewire.account.guru-journey-page', [
            'level' => $levels->of($user->engagementProfile),
            'activeDays' => $count(EngagementSignal::DayActive),
            'gamesPlayed' => $count(EngagementSignal::GameCompleted),
            'next' => app(SiteMedals::class)->nextFor($user, CarbonImmutable::now()),
            'streak' => $streak,
            'quests' => app(SiteQuests::class)->for($user, CarbonImmutable::now()),
            // Both read on one day of the member's: never a midnight between them.
            'streakDays' => StreakTracker::standing($streak, $today),
            'streakFreezes' => StreakTracker::freezesLeft($streak, $today),
            // What makes a day count, as the rules say now: what the evening reminder asks them to do.
            'streakActs' => array_map(fn (string $act): string => __('engagement.journey.streak_acts.'.$act), StreakSettings::current()->acts),
        ])->layout('layouts.app', app(AppLayoutData::class)->toArray())->title(__('engagement.journey.title'));
    }
}
