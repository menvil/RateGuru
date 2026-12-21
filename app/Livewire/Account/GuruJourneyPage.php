<?php

namespace App\Livewire\Account;

use App\Actions\Engagement\ChooseTitleAction;
use App\Actions\Engagement\JoinChallengeAction;
use App\Enums\EngagementSignal;
use App\Exceptions\Engagement\CannotJoinChallengeException;
use App\Models\EngagementChallenge;
use App\Models\EngagementFact;
use App\Models\EngagementStreak;
use App\Models\EngagementTitleHolder;
use App\Models\User;
use App\Support\Engagement\EngagementDay;
use App\Support\Engagement\EngagementOnSite;
use App\Support\Engagement\SiteChallenges;
use App\Support\Engagement\SiteLevels;
use App\Support\Engagement\SiteMedals;
use App\Support\Engagement\SiteQuests;
use App\Support\Engagement\StreakSettings;
use App\Support\Engagement\StreakTracker;
use App\Support\Translations\TranslatableField;
use App\Support\View\AppLayoutData;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use InvalidArgumentException;
use Livewire\Component;

/**
 * My Guru Journey (docs/architecture/engagement.md, "On the site"): the
 * member's own level and XP, how far they are towards the next level, their
 * active days and the games they have played, the medals they are closest
 * to, their quests and streak, the challenges they can join or are doing, and the titles they hold — one to show
 * by their name. Theirs alone; there only while
 * Engagement is on the site.
 */
final class GuruJourneyPage extends Component
{
    /** The title the member shows by their nickname: one they hold, or none (ChooseTitleAction). */
    public function chooseTitle(mixed $title = null): void
    {
        $user = auth()->user();
        // A member's, while members see Engagement: a tab left open after it was switched off changes nothing.
        abort_unless($user instanceof User && app(EngagementOnSite::class)->isForMember($user), 403);

        try {
            app(ChooseTitleAction::class)->handle($user, is_numeric($title) ? (int) $title : null);
        } catch (InvalidArgumentException) {
            return;
        }
    }

    /**
     * The member joins a challenge shown on their journey, its rules accepted and their age said (JoinChallengeAction):
     * told why not where it cannot be — in their language.
     */
    public function joinChallenge(mixed $key = null, mixed $accepted = false): void
    {
        $user = auth()->user();
        // A member's, while members see Engagement: a tab left open after it was switched off changes nothing.
        abort_unless($user instanceof User && app(EngagementOnSite::class)->isForMember($user), 403);

        $challenge = is_string($key) ? EngagementChallenge::query()->where('key', $key)->first() : null;

        // One deleted while the page was open: said so, as one that takes no new members.
        if ($challenge === null) {
            $this->dispatch('toast', message: __('engagement.challenges.cannot.'.CannotJoinChallengeException::CLOSED));

            return;
        }

        try {
            app(JoinChallengeAction::class)->handle($user, $challenge, $accepted === true, CarbonImmutable::now());
        } catch (CannotJoinChallengeException $exception) {
            $this->dispatch('toast', message: __('engagement.challenges.cannot.'.$exception->reason));

            return;
        }

        $this->dispatch('toast', message: __('engagement.challenges.joined'));
    }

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
            'challenges' => app(SiteChallenges::class)->for($user, CarbonImmutable::now()),
            // The titles they hold, to choose the one shown by their name.
            'titles' => EngagementTitleHolder::query()->held()->where('user_id', $user->id)->with('title')->orderBy('unlocked_at')->get()
                ->map(fn (EngagementTitleHolder $held): array => ['id' => (int) $held->title_id, 'name' => TranslatableField::resolve($held->title->name_translations, $held->title->name)])->all(),
            'shownTitle' => $user->shown_title_id,
            // Both read on one day of the member's: never a midnight between them.
            'streakDays' => StreakTracker::standing($streak, $today),
            'streakFreezes' => StreakTracker::freezesLeft($streak, $today),
            // What makes a day count, as the rules say now: what the evening reminder asks them to do.
            'streakActs' => array_map(fn (string $act): string => __('engagement.journey.streak_acts.'.$act), StreakSettings::current()->acts),
        ])->layout('layouts.app', app(AppLayoutData::class)->toArray())->title(__('engagement.journey.title'));
    }
}
